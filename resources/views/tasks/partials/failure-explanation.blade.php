@php
    // Raw output in the reason (ComposerLocks::refresh) is fenced with no language: text and output in turn, the output at odd places.
    $parts = preg_split('/^```\n(.*?)\n```$/ms', (string) $message->body, -1, PREG_SPLIT_DELIM_CAPTURE);
    // Composer numbers what went wrong. Its other lines are never the error, though package names like symfony/error-handler read as one.
    $lines = fn (string $output) => preg_match('/^\s*Problem \d+$/m', $output)
        ? array_map(fn ($line) => ['text' => $line, 'level' => preg_match('/^\s*Problem \d+$/', $line) ? 'error' : 'info'], explode("\n", $output))
        : $output;
@endphp
@foreach ($parts as $part)
    @if ($loop->odd)
        @include('tasks.partials.reply-body', ['text' => $part])
    @else
        <x-lifna::log-viewer class="my-3" :id="'failure-output-'.$message->id.'-'.$loop->index" :log="$lines($part)" source="Output" :filename="'pilot-output-'.$message->id.'.log'" max-height="max-h-96" data-failure-output />
    @endif
@endforeach
