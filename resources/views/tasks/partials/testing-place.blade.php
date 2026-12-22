{{-- Where to test: the preview when it is really there, otherwise why not and which branches to run. --}}
@if ($testingPlace['url'])
    <div data-testing-preview><p class="text-xs text-fg-muted">Preview</p><a href="{{ $testingPlace['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all font-mono text-sm text-accent-fg hover:underline">{{ preg_replace('#^https?://#', '', $testingPlace['url']) }}</a></div>
@endif
@if ($testingPlace['note'])
    <p class="text-sm text-fg" data-testing-note>{{ $testingPlace['note'] }}</p>
@endif
@if ($testingPlace['branches'] !== [])
    <ul class="space-y-1.5" data-testing-branches>
        @foreach ($testingPlace['branches'] as $place)
            <li class="min-w-0 text-xs text-fg-muted">
                <a href="{{ $place['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all font-medium text-accent-fg hover:underline">{{ $place['repository'] }}</a>
                <code class="mt-0.5 block break-all font-mono text-fg">git fetch origin {{ $place['branch'] }} && git switch {{ $place['branch'] }}</code>
            </li>
        @endforeach
    </ul>
@endif
