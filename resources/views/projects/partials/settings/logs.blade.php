@php
    $logged = $repositories->filter(fn ($r) => $r->log_provider !== null);
    $logsSummary = $logged->isEmpty() ? 'No logs linked yet' : 'Logs linked for '.$logged->count().' of '.$repositories->count().' '.\Illuminate\Support\Str::plural('repository', $repositories->count());
@endphp
<x-ui.disclosure id="logs" :level="2" :framed="false" title="Error logs" :summary="$logsSummary" :open="str_starts_with((string) old('form'), 'logs-')" data-defaults-section="logs">
    <div class="space-y-4 bg-canvas/60 px-4 py-4 sm:px-5">
        <p class="text-sm text-fg-muted">
            Tell Pilot which logs belong to each site. Log search is off on every task until someone turns on live server logs in the task's sidebar.
            The team's log tokens are in <a href="{{ route('settings.logs') }}" class="font-medium text-accent-fg hover:underline">Logs settings</a>.
        </p>

    @foreach ($logProviders as $key => $provider)
        <x-lifna::card :level="2" :title="'Error logs on '.$provider->name()" padding="p-0" data-log-settings="{{ $key }}">
            @if (! $logConnections->has($key))
                <p class="px-5 pb-5 text-sm text-fg-muted">
                    {{ $provider->name() }} isn't connected for this team yet.
                    <a href="{{ route('settings.logs') }}" class="font-medium text-accent-fg hover:underline">Add a token in Logs settings</a>.
                </p>
            @else
                <div class="px-5 pb-5">
                    <x-lifna::alert tone="info">
                        When live server logs are on for a task, matching log lines are sent to the team's AI provider during live replies. Pilot masks email addresses, IP addresses, tokens, passwords, query strings, card and phone numbers and long ids first, sends at most a few searches of up to 20 grouped errors per reply, and never stores log text. Every search is on the audit trail.
                    </x-lifna::alert>
                </div>
                @foreach ($repositories as $repository)
                    @php($on = $repository->log_provider === $key)
                    @php($mine = old('form') === "logs-{$repository->id}-{$key}")
                    <div class="border-t border-line px-5 py-5">
                        <h3 class="mb-3 flex items-center gap-2 text-sm font-semibold text-fg">
                            <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-fg-subtle"></iconify-icon>{{ $repository->full_name }}
                            <x-lifna::badge :tone="$on ? 'success' : 'neutral'">{{ $on ? 'Set up' : 'Not set up' }}</x-lifna::badge>
                        </h3>
                        @if (! $on && $repository->log_provider === null && $repository->log_scope !== null)
                            <div class="mb-4" data-log-filters-unused>
                                <x-lifna::alert tone="warning">These filters were kept from before but aren't in use, so the agent can't search this repository's logs. Press Save filters to use them again.</x-lifna::alert>
                            </div>
                        @endif
                        <form method="POST" action="{{ route('projects.repositories.logs', [$project, $repository]) }}" class="space-y-4">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="form" value="logs-{{ $repository->id }}-{{ $key }}">
                            <input type="hidden" name="provider" value="{{ $key }}">
                            <input type="hidden" name="enabled" value="1">
                            <div>
                                <x-lifna::label for="log_scope-{{ $repository->id }}-{{ $key }}">Which logs belong to this site</x-lifna::label>
                                <x-lifna::input id="log_scope-{{ $repository->id }}-{{ $key }}" name="log_scope" maxlength="500" spellcheck="false" class="font-mono" required
                                    placeholder="For example type:drupal AND env:production"
                                    :value="$mine ? old('log_scope') : ($repository->log_scope ?? '')" :invalid="$mine && $errors->has('log_scope')" />
                                @if ($mine)
                                    <x-lifna::field-error :messages="$errors->get('log_scope')" />
                                @endif
                                <p class="mt-1 text-xs text-fg-muted">A {{ $provider->name() }} search, as you would type it in its search bar. The agent only ever sees logs that match it.</p>
                            </div>
                            <div>
                                <x-lifna::label for="log_errors-{{ $repository->id }}-{{ $key }}">What counts as an error</x-lifna::label>
                                <x-lifna::input id="log_errors-{{ $repository->id }}-{{ $key }}" name="log_errors" maxlength="500" spellcheck="false" class="font-mono"
                                    :value="$mine ? old('log_errors') : ($repository->log_errors ?? \App\Services\Logs\LogSearch::DEFAULT_ERRORS)" :invalid="$mine && $errors->has('log_errors')" />
                                @if ($mine)
                                    <x-lifna::field-error :messages="$errors->get('log_errors')" />
                                @endif
                                <p class="mt-1 text-xs text-fg-muted">The default matches the usual level fields. Change it if your logs mark errors another way.</p>
                            </div>
                            <x-lifna::button variant="secondary" size="sm" icon="lucide:check">Save filters</x-lifna::button>
                        </form>
                        @if ($on)
                            <form method="POST" action="{{ route('projects.repositories.logs', [$project, $repository]) }}" class="mt-2">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="provider" value="{{ $key }}">
                                <input type="hidden" name="enabled" value="0">
                                <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove filters</x-lifna::button>
                            </form>
                        @endif
                    </div>
                @endforeach
            @endif
        </x-lifna::card>
    @endforeach
    </div>
</x-ui.disclosure>
