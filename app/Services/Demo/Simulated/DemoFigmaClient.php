<?php

namespace App\Services\Demo\Simulated;

use App\Models\FigmaConnection;
use App\Models\TaskDesignSnapshot;
use App\Services\Demo\DemoClock;
use App\Services\Demo\DemoWorld;
use App\Services\Figma\FigmaClient;
use Illuminate\Support\Facades\File;

/**
 * Figma, simulated for demonstration environments (decision A56). Signing in comes straight back, and every file holds
 * the same two frames. The desktop one is edited after the demo data is made, so the seeded plan's design has changed.
 */
class DemoFigmaClient extends FigmaClient
{
    public function isConfigured(): bool
    {
        return true;
    }

    public function authorizeUrl(string $state, string $verifier): string
    {
        return route('figma.callback', ['code' => 'demo', 'state' => $state]);
    }

    public function exchangeCode(string $code, string $verifier): array
    {
        return ['user_id' => 'demo', 'access_token' => 'demo-simulated-token', 'refresh_token' => 'demo-simulated-token', 'expires_in' => 90 * 86400];
    }

    public function accountName(string $accessToken): string
    {
        return auth()->user()?->name ?? 'Demo account';
    }

    public function nodes(FigmaConnection $connection, string $fileKey, array $ids, ?int $depth = null): ?array
    {
        DemoClock::step(0.5);

        return ['name' => 'Pilot UAT results', 'version' => $this->version(), 'nodes' => collect($ids)->mapWithKeys(fn (string $id) => [$id => $this->frame($id)])->all()];
    }

    public function images(FigmaConnection $connection, string $fileKey, array $ids, float $scale): array
    {
        return collect($ids)->mapWithKeys(fn (string $id) => [$id => match (true) {
            $id === DemoWorld::FIGMA_PHONE => 'phone',
            $this->edited() => 'desktop-v2',
            default => 'desktop',
        }])->all();
    }

    public function meta(FigmaConnection $connection, string $fileKey): array
    {
        return ['version' => $this->version(), 'edited_at' => $this->edited() ? now()->subMinutes(12) : now()->subDay(), 'edited_by' => DemoWorld::people()['sam']['name']];
    }

    public function download(string $url): ?string
    {
        return File::get(resource_path('demo/figma/'.basename($url).'.webp'));
    }

    /** The bundled picture of the version a saved copy was made from, found by its frame and size. Null for any other. */
    public function pictureOf(TaskDesignSnapshot $snapshot): ?string
    {
        $name = match ([$snapshot->design->node_id === DemoWorld::FIGMA_PHONE, $snapshot->width, $snapshot->height]) {
            [true, 390, 740] => 'phone',
            [false, 1280, 720] => 'desktop',
            [false, 1280, 820] => 'desktop-v2',
            default => null,
        };

        return $name ? $this->download($name) : null;
    }

    /** While the demo data is made the design is as it was; anyone looking afterwards sees the later one. */
    private function edited(): bool
    {
        return ! DemoClock::isTravelling();
    }

    private function version(): string
    {
        return $this->edited() ? 'demo-2' : 'demo-1';
    }

    /** @return array<string, mixed> */
    private function frame(string $id): array
    {
        $phone = $id === DemoWorld::FIGMA_PHONE;
        [$width, $height] = $phone ? [390, 740] : [1280, $this->edited() ? 820 : 720];
        $left = $phone ? 16 : 320;
        $wide = $phone ? 358 : 640;
        $text = fn (string $name, string $characters, int $y, int $size = 14, int $weight = 400) => [
            'id' => "{$id}-{$name}", 'name' => $name, 'type' => 'TEXT', 'characters' => $characters,
            'style' => ['fontFamily' => 'Inter', 'fontSize' => $size, 'fontWeight' => $weight, 'lineHeightPx' => (int) round($size * 1.5)],
            'absoluteBoundingBox' => ['x' => $left, 'y' => $y, 'width' => $wide, 'height' => (int) round($size * 1.5)],
        ];

        return [
            'id' => $id, 'name' => $phone ? 'Record result, phone' : 'Record result, desktop', 'type' => 'FRAME',
            'absoluteBoundingBox' => ['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height],
            'children' => array_values(array_filter([
                $text('Title', 'Record your result', 92, $phone ? 21 : 24, 600),
                $text('Question', 'Did it work?', 330, 14, 600),
                $text('Pass', 'Pass', 370, 14, 600),
                $text('Fail', 'Fail', 370, 14, 600),
                $text('Note label', 'What went wrong?', 430, 14, 600),
                ! $phone && $this->edited() ? $text('Screenshot', 'Add a screenshot', 570) : null,
                ['id' => "{$id}-button", 'name' => 'Button', 'type' => 'FRAME', 'cornerRadius' => 7,
                    'absoluteBoundingBox' => ['x' => $left, 'y' => $height - 90, 'width' => 108, 'height' => 39],
                    'fills' => [['type' => 'SOLID', 'color' => ['r' => 0.357, 'g' => 0.169, 'b' => 0.878, 'a' => 1]]],
                    'children' => [$text('Label', 'Save result', $height - 81, 14, 600)]],
            ])),
        ];
    }
}
