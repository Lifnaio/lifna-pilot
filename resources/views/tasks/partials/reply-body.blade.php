@php
    // The line under a reply naming what the agent read (RepositoryTools::summary). Few people check it, so a long one folds.
    $reading = '/^(_Read `[^`\n]+`(?:, `[^`\n]+`)*(?: and \d+ more)?(?:; [^\n]*)?\._)$/m';
    $files = function (string $line): int {
        $read = \Illuminate\Support\Str::before($line, '; ');

        return intdiv(substr_count($read, '`'), 2) + (preg_match('/ and (\d+) more/', $read, $more) ? (int) $more[1] : 0);
    };
@endphp
@foreach (preg_split($reading, (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $part)
    @if ($loop->even && $files($part) > 3)
        <details class="group/read my-2" data-files-read>
            <summary class="inline-flex min-h-11 cursor-pointer list-none items-center gap-1.5 text-sm text-fg-muted hover:text-fg sm:min-h-8 [&::-webkit-details-marker]:hidden">
                <iconify-icon icon="lucide:chevron-right" class="text-sm transition-transform group-open/read:rotate-90" aria-hidden="true"></iconify-icon> Read {{ $files($part) }} files
            </summary>
            <div class="pilot-prose break-words pl-5 text-fg-muted">{!! $markdown($part) !!}</div>
        </details>
    @elseif (trim($part) !== '')
        <div class="pilot-prose break-words">{!! $markdown($part) !!}</div>
    @endif
@endforeach
