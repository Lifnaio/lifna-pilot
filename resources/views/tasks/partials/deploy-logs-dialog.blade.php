{{-- Filled by resources/js/deploy-logs.js; without JavaScript, View in Pilot opens the page of its own. --}}
@if ($canStartTasks && $preview['environment'])
    <x-lifna::dialog id="deploy-logs" title="Deploy logs" :description="$preview['provider'].' · '.$preview['environment']->name" class="!max-w-4xl" data-deploy-logs-dialog>
        <div data-deploy-logs-content class="min-h-32"></div>
        @if ($preview['environment']->consoleUrl)
            <x-slot:footer>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:external-link" :href="$preview['environment']->consoleUrl" target="_blank" rel="noopener noreferrer">Open in {{ $preview['provider'] }}</x-lifna::button>
            </x-slot:footer>
        @endif
    </x-lifna::dialog>
@endif
