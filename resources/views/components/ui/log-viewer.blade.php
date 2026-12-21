{{-- Stand-in for lifna-ui's log viewer (Lifnaio/lifna-ui#12, v0.3.1), copied unchanged apart from the LogLines class and the behaviours tag (Pilot's layout loads them; the log buttons are in resources/js/log-viewer.js). Replace <x-ui.log-viewer> with <x-lifna::log-viewer> once Pilot is on that release. --}}
@props([
    'log' => null, // raw text, or a list of lines (strings or ['text', 'time', 'level'])
    'source' => null, // shown in the header: a filename, a command or the log's name
    'filename' => null, // download name; defaults to the source
    'state' => null, // ready | loading | streaming | empty | failed; worked out from the log when left out
    'emptyMessage' => 'No output yet.',
    'failedMessage' => 'The log could not be loaded.',
    'maxHeight' => 'max-h-[32rem]',
    'maxLines' => 2000, // only the last lines are drawn, so a huge log never freezes the page
    'wrap' => true,
    'lineNumbers' => true,
    'highlight' => 'first-error', // first-error | errors | none
    'copy' => true,
    'download' => true,
    'downloadUrl' => null, // an authorised URL for the full log, used instead of the lines on the page
    'expandable' => true,
    'id' => null,
])
@php
    $id ??= \Lifnaio\LifnaUi\Id::make('log');
    $parsed = \App\Support\LogLines::parse($log, (int) $maxLines);
    $lines = $parsed['lines'];
    $state ??= $lines === [] ? 'empty' : 'ready';
    $source ??= 'Output';
    $filename ??= preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $source) . (str_contains((string) $source, '.') ? '' : '.log');
    $truncated = $parsed['total'] > count($lines);
    $levelText = ['error' => 'text-terminal-error', 'warning' => 'text-terminal-warning', 'success' => 'text-terminal-success', 'command' => 'text-terminal-fg font-semibold', 'info' => 'text-terminal-fg'];
    $levelWord = ['error' => 'Error', 'warning' => 'Warning'];
    $showActions = $state !== 'loading' && $state !== 'failed' && $lines !== [];
@endphp
<figure {{ $attributes->merge(['class' => 'group/log overflow-hidden rounded-card border border-terminal-line bg-terminal text-terminal-fg shadow-surface']) }} id="{{ $id }}" data-lifna-log data-wrap="{{ $wrap ? 'true' : 'false' }}" data-expanded="false" data-state="{{ $state }}">
    <figcaption class="flex flex-wrap items-center justify-between gap-2 border-b border-terminal-line bg-terminal-header px-3 py-1.5">
        <span class="flex min-w-0 items-center gap-2 font-mono text-xs text-terminal-muted">
            <iconify-icon icon="lucide:terminal" class="shrink-0 text-sm" aria-hidden="true"></iconify-icon>
            <span class="truncate" data-log-source>{{ $source }}</span>
            @if ($state === 'streaming')
                <span class="inline-flex shrink-0 items-center gap-1 text-terminal-success"><span class="h-1.5 w-1.5 rounded-full bg-terminal-success motion-safe:animate-pulse" aria-hidden="true"></span>Live</span>
            @endif
            @if ($lines !== [])
                <span class="shrink-0" data-log-count>· {{ $truncated ? 'last ' . number_format(count($lines)) . ' of ' . number_format($parsed['total']) . ' lines' : number_format(count($lines)) . ' ' . (count($lines) === 1 ? 'line' : 'lines') }}</span>
            @endif
        </span>
        @if ($showActions)
            <span class="-mr-1.5 flex items-center gap-0.5">
                <button type="button" data-log-wrap aria-pressed="{{ $wrap ? 'true' : 'false' }}" class="flex h-7 items-center gap-1.5 rounded-control px-2 text-xs text-terminal-muted hover:bg-terminal-line hover:text-terminal-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                    <iconify-icon icon="lucide:wrap-text" aria-hidden="true"></iconify-icon><span>Wrap</span>
                </button>
                @if ($expandable)
                    <button type="button" data-log-expand aria-expanded="false" aria-controls="{{ $id }}-body" class="flex h-7 items-center gap-1.5 rounded-control px-2 text-xs text-terminal-muted hover:bg-terminal-line hover:text-terminal-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                        <iconify-icon icon="lucide:maximize-2" aria-hidden="true"></iconify-icon><span data-log-expand-label>Expand</span>
                    </button>
                @endif
                @if ($copy)
                    <button type="button" data-log-copy class="flex h-7 items-center gap-1.5 rounded-control px-2 text-xs text-terminal-muted hover:bg-terminal-line hover:text-terminal-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                        <iconify-icon icon="lucide:copy" aria-hidden="true"></iconify-icon><span data-copy-label>Copy</span>
                    </button>
                @endif
                @if ($download)
                    @if ($downloadUrl)
                        <a href="{{ $downloadUrl }}" download="{{ $filename }}" class="flex h-7 items-center gap-1.5 rounded-control px-2 text-xs text-terminal-muted hover:bg-terminal-line hover:text-terminal-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                            <iconify-icon icon="lucide:download" aria-hidden="true"></iconify-icon><span>Download</span>
                        </a>
                    @else
                        <button type="button" data-log-download="{{ $filename }}" class="flex h-7 items-center gap-1.5 rounded-control px-2 text-xs text-terminal-muted hover:bg-terminal-line hover:text-terminal-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                            <iconify-icon icon="lucide:download" aria-hidden="true"></iconify-icon><span>Download</span>
                        </button>
                    @endif
                @endif
            </span>
        @endif
    </figcaption>
    {{-- Focusable so keyboard users can scroll; the region is named so screen readers can find it. --}}
    <div id="{{ $id }}-body" tabindex="0" role="log" aria-live="{{ $state === 'streaming' ? 'polite' : 'off' }}" aria-label="{{ $source }} log" data-log-body
        class="{{ $maxHeight }} overflow-auto py-2 font-mono text-xs leading-5 group-data-[expanded=true]/log:max-h-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-accent">
        @if ($state === 'loading')
            <p class="flex items-center gap-2 px-4 py-2 text-terminal-muted" role="status"><iconify-icon icon="lucide:loader-circle" class="motion-safe:animate-spin" aria-hidden="true"></iconify-icon>Loading the log…</p>
        @elseif ($state === 'failed')
            <p class="flex items-start gap-2 px-4 py-2 text-terminal-error" role="alert"><iconify-icon icon="lucide:circle-x" class="mt-0.5 shrink-0" aria-hidden="true"></iconify-icon><span>{{ $failedMessage }}</span></p>
        @elseif ($lines === [])
            <p class="px-4 py-2 text-terminal-muted" data-log-empty>{{ $state === 'streaming' ? 'Waiting for output…' : $emptyMessage }}</p>
        @endif
        @if ($state !== 'loading' && $state !== 'failed')
            <ol class="min-w-max group-data-[wrap=true]/log:min-w-0" data-log-lines>
                @foreach ($lines as $line)
                    @php
                        $marked = $line['level'] === 'error' && ($highlight === 'errors' || ($highlight === 'first-error' && $line['number'] === $parsed['firstError']));
                    @endphp
                    <li @class([
                        'flex gap-3 px-4',
                        'border-l-2 border-terminal-error bg-terminal-error-bg pl-[0.875rem]' => $marked,
                    ]) data-log-line="{{ $line['number'] }}" data-level="{{ $line['level'] }}" @if ($marked) data-log-first-error @endif>
                        @if ($lineNumbers)
                            <span class="w-10 shrink-0 select-none text-right text-terminal-muted/70" aria-hidden="true">{{ $line['number'] }}</span>
                        @endif
                        @if ($line['time'])
                            <time class="shrink-0 text-terminal-muted" data-log-time>{{ $line['time'] }}</time>
                        @endif
                        <span class="{{ $levelText[$line['level']] ?? 'text-terminal-fg' }} min-w-0 whitespace-pre group-data-[wrap=true]/log:whitespace-pre-wrap group-data-[wrap=true]/log:break-words" data-log-text>@if (isset($levelWord[$line['level']]))<span class="sr-only">{{ $levelWord[$line['level']] }}: </span>@endif{{ $line['text'] === '' ? ' ' : $line['text'] }}</span>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
    @if ($truncated && !$downloadUrl && $download)
        <p class="border-t border-terminal-line px-4 py-1.5 text-xs text-terminal-muted">Only the last {{ number_format(count($lines)) }} lines are shown and downloaded.</p>
    @endif
</figure>
