<?php

namespace App\Services\Figma;

/**
 * Turns a Figma frame into a short outline of its layers (sizes, colours, fonts, spacing and text), for the agent to build
 * from alongside the picture. The same outline, uncut, is how Pilot tells whether a frame looks different from last time:
 * names of files, positions on the canvas and Figma's own ids don't count.
 */
final class FigmaSpec
{
    // Enough for a full page. A longer outline costs more on every plan than it adds beside the picture.
    private const MAX_LENGTH = 24_000;

    private const SHAPES = ['VECTOR', 'BOOLEAN_OPERATION', 'STAR', 'LINE', 'ELLIPSE', 'REGULAR_POLYGON'];

    /** @var list<string> */
    private array $lines = [];

    /** @param  array<string, mixed>  $frame */
    private function __construct(array $frame)
    {
        $box = $frame['absoluteBoundingBox'] ?? null;
        $this->walk($frame, 0, (float) ($box['x'] ?? 0), (float) ($box['y'] ?? 0));
    }

    /** @param  array<string, mixed>  $frame  a node from Figma's API */
    public static function of(array $frame): self
    {
        return new self($frame);
    }

    public function text(): string
    {
        $text = '';

        foreach ($this->lines as $line) {
            if (strlen($text) + strlen($line) > self::MAX_LENGTH) {
                return $text.'(The rest of the layers are left out. Use the picture for them.)';
            }

            $text .= $line."\n";
        }

        return rtrim($text);
    }

    public function fingerprint(): string
    {
        return hash('sha256', implode("\n", $this->lines));
    }

    /** What is different for a person to read, worked out from the words on each version and never guessed. */
    public static function describeChange(?string $before, ?string $after): string
    {
        $words = function (?string $spec): array {
            preg_match_all('/^\s*TEXT .*: "(.*)"$/m', (string) $spec, $matches);

            return array_values(array_unique($matches[1]));
        };
        $added = array_diff($words($after), $words($before));
        $removed = array_diff($words($before), $words($after));
        $list = function (array $texts): string {
            $shown = array_map(fn (string $text) => '"'.(mb_strlen($text) > 60 ? mb_substr($text, 0, 57).'…' : $text).'"', array_slice($texts, 0, 3));

            return implode(', ', $shown).(count($texts) > 3 ? ' and '.(count($texts) - 3).' more' : '');
        };

        return match (true) {
            $added !== [] && $removed !== [] => 'New text: '.$list($added).'. Gone: '.$list($removed).'.',
            $added !== [] => 'New text: '.$list($added).'.',
            $removed !== [] => 'Text no longer there: '.$list($removed).'.',
            default => 'Its layout or styling is different.',
        };
    }

    /** @param  array<string, mixed>  $node */
    private function walk(array $node, int $depth, float $x, float $y): void
    {
        if (($node['visible'] ?? true) === false) {
            return;
        }

        $type = (string) ($node['type'] ?? 'LAYER');
        $icon = $type !== 'TEXT' && $this->isDrawing($node);
        $box = $node['absoluteBoundingBox'] ?? null;
        $parts = [];

        if ($box !== null) {
            $parts[] = $this->number($box['width']).'×'.$this->number($box['height']);
            if ($depth > 0) {
                $parts[] = 'at '.$this->number($box['x'] - $x).','.$this->number($box['y'] - $y);
            }
        }

        if (($node['layoutMode'] ?? 'NONE') !== 'NONE') {
            $parts[] = match ($node['layoutMode']) {
                'HORIZONTAL' => 'row',
                'VERTICAL' => 'column',
                default => strtolower((string) $node['layoutMode']),
            };
            $parts[] = $this->labelled('gap', $node['itemSpacing'] ?? 0);
            $padding = array_map(fn (string $side) => $this->number($node["padding{$side}"] ?? 0), ['Top', 'Right', 'Bottom', 'Left']);
            $parts[] = array_filter($padding, fn ($value) => $value !== '0') === [] ? null : 'padding '.implode(' ', $padding);
            $parts[] = $this->alignment($node);
        }

        $parts[] = $this->paint('fill', $node['fills'] ?? []);
        $parts[] = ($stroke = $this->paint('border', $node['strokes'] ?? [])) ? $stroke.' '.$this->number($node['strokeWeight'] ?? 1).'px' : null;
        $parts[] = isset($node['rectangleCornerRadii']) ? 'radius '.implode(' ', array_map($this->number(...), $node['rectangleCornerRadii'])) : $this->labelled('radius', $node['cornerRadius'] ?? 0);
        $parts[] = isset($node['opacity']) && $node['opacity'] < 1 ? 'opacity '.round($node['opacity'] * 100).'%' : null;

        foreach ($node['effects'] ?? [] as $effect) {
            if ($effect['visible'] ?? true) {
                $parts[] = strtolower(str_replace('_', ' ', (string) $effect['type'])).' '.$this->number($effect['radius'] ?? 0)
                    .(isset($effect['offset']) ? ' offset '.$this->number($effect['offset']['x']).','.$this->number($effect['offset']['y']) : '')
                    .(isset($effect['color']) ? ' '.$this->colour($effect['color']) : '');
            }
        }

        if ($type === 'TEXT') {
            $style = $node['style'] ?? [];
            $parts[] = trim(($style['fontFamily'] ?? '').' '.$this->number($style['fontSize'] ?? 0).'/'.$this->number($style['lineHeightPx'] ?? 0).' '.($style['fontWeight'] ?? ''));
            $parts[] = ($style['textAlignHorizontal'] ?? 'LEFT') === 'LEFT' ? null : 'align '.strtolower($style['textAlignHorizontal']);
            $parts[] = $this->labelled('letter spacing', $style['letterSpacing'] ?? 0);
        }

        $line = str_repeat('  ', min($depth, 12)).($icon ? 'ICON' : $type).' "'.$this->words((string) ($node['name'] ?? ''), 80).'" '.implode(', ', array_filter($parts, 'filled'));
        $this->lines[] = $type === 'TEXT' ? $line.': "'.$this->words((string) ($node['characters'] ?? ''), 2000).'"' : $line;

        // The shapes that make up an icon say nothing the picture doesn't.
        if (! $icon) {
            foreach ($node['children'] ?? [] as $child) {
                $this->walk($child, $depth + 1, $x, $y);
            }
        }
    }

    /** @param  array<string, mixed>  $node */
    private function isDrawing(array $node): bool
    {
        if (in_array($node['type'] ?? '', self::SHAPES, true)) {
            return true;
        }

        $children = $node['children'] ?? [];

        return $children !== [] && collect($children)->every(fn (array $child) => $this->isDrawing($child));
    }

    /** @param  array<string, mixed>  $node */
    private function alignment(array $node): ?string
    {
        $names = ['MIN' => 'start', 'CENTER' => 'centre', 'MAX' => 'end', 'SPACE_BETWEEN' => 'space between', 'BASELINE' => 'baseline'];
        $main = $names[$node['primaryAxisAlignItems'] ?? 'MIN'] ?? 'start';
        $cross = $names[$node['counterAxisAlignItems'] ?? 'MIN'] ?? 'start';

        return $main === 'start' && $cross === 'start' ? null : "align {$main} / {$cross}";
    }

    /** @param  list<array<string, mixed>>  $paints */
    private function paint(string $label, array $paints): ?string
    {
        $shown = [];

        foreach ($paints as $paint) {
            if (($paint['visible'] ?? true) === false) {
                continue;
            }
            $shown[] = match (true) {
                isset($paint['color']) => $this->colour($paint['color'], (float) ($paint['opacity'] ?? 1)),
                isset($paint['gradientStops']) => 'gradient '.implode(' to ', array_map(fn (array $stop) => $this->colour($stop['color']), $paint['gradientStops'])),
                // The picture's own reference, so swapping one image for another counts as a change.
                isset($paint['imageRef']) => 'image '.substr((string) $paint['imageRef'], 0, 8),
                default => strtolower((string) ($paint['type'] ?? 'paint')),
            };
        }

        return $shown === [] ? null : $label.' '.implode(' + ', $shown);
    }

    /** @param  array{r: float, g: float, b: float, a?: float}  $colour */
    private function colour(array $colour, float $opacity = 1): string
    {
        $alpha = $opacity * (float) ($colour['a'] ?? 1);

        return sprintf('#%02X%02X%02X', ...array_map(fn (string $channel) => (int) round(255 * min(1, max(0, (float) $colour[$channel]))), ['r', 'g', 'b']))
            .($alpha < 0.995 ? ' at '.round($alpha * 100).'%' : '');
    }

    private function labelled(string $label, float|int $value): ?string
    {
        return abs($value) < 0.01 ? null : $label.' '.$this->number($value);
    }

    private function number(float|int|null $value): string
    {
        return (string) round((float) $value, 1);
    }

    /** Text people wrote in the file, kept to one line so each layer stays one line of the outline. */
    private function words(string $text, int $limit): string
    {
        return str_replace(['"', '<', '>'], ['\'', '‹', '›'], mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, $limit));
    }
}
