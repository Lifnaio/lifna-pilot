<x-layouts.app title="Logs">
    <x-lifna::page-header title="Logs" :subtitle="$organisation->name" icon="lucide:scroll-text" />

    <div class="max-w-2xl space-y-6">
        @foreach ($providers as $key => $provider)
            @php($connection = $connections->get($key))
            <x-lifna::card :level="2" :title="$provider->name()" subtitle="The agent can search a live site's errors while it plans a ticket, so it can find the cause of a bug. Pilot only searches; it never changes anything in your account.">
                @if ($connection)
                    <div class="flex items-center gap-3 rounded-control border border-success-line bg-success-soft px-4 py-3">
                        <x-lifna::status-dot tone="success" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-success-fg">Connected · {{ $provider->regions()[$connection->region] ?? $connection->region }} · token ending <span class="font-mono">{{ $connection->credential_hint }}</span></p>
                            <p class="text-success-fg">Verified {{ $connection->verified_at?->diffForHumans() }}</p>
                        </div>
                        <form method="POST" action="{{ route('settings.logs.destroy', $key) }}">
                            @csrf
                            @method('DELETE')
                            <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-lifna::button>
                        </form>
                    </div>
                @endif

                <form method="POST" action="{{ route('settings.logs.update', $key) }}" class="{{ $connection ? 'mt-5' : '' }} space-y-4">
                    @csrf
                    @method('PUT')
                    <div>
                        <x-lifna::label for="region-{{ $key }}">Region</x-lifna::label>
                        <select id="region-{{ $key }}" name="region" required class="mt-1 block w-full rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                            @foreach ($provider->regions() as $code => $label)
                                <option value="{{ $code }}" @selected(old('region', $connection?->region) === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <x-lifna::field-error :messages="$errors->get('region')" />
                        <p class="mt-1 text-xs text-fg-muted">The address you sign in to {{ $provider->name() }} at shows the region.</p>
                    </div>
                    <div>
                        <x-lifna::label for="credential-{{ $key }}">{{ $connection ? 'Replace API token' : 'API token' }}</x-lifna::label>
                        <x-lifna::input id="credential-{{ $key }}" name="credential" type="password" required autocomplete="off" spellcheck="false" :invalid="$errors->has('credential')" />
                        <x-lifna::field-error :messages="$errors->get('credential')" />
                        @if ($key === 'logzio')
                            <p class="mt-1 text-xs text-fg-muted">
                                Logz.io API tokens can't be limited to reading, so make one in a sub account that holds only the logs Pilot should see.
                                In Logz.io, open Settings, then Manage tokens, then API tokens. The API needs a Pro or Enterprise plan.
                                Pilot checks the token with Logz.io, stores it encrypted and never shows it again.
                            </p>
                        @endif
                    </div>
                    <x-lifna::button icon="lucide:key-round">{{ $connection ? 'Replace token' : 'Save and verify' }}</x-lifna::button>
                </form>

                @if ($connection)
                    <div class="mt-6 border-t border-line pt-5">
                        <h3 class="text-sm font-medium text-fg">Repositories</h3>
                        <p class="mt-1 text-xs text-fg-muted">The agent only searches logs for repositories where log search is on. Turn it on in each repository's settings, under Error logs on {{ $provider->name() }}.</p>
                        @if ($repositories->isEmpty())
                            <p class="mt-3 text-sm text-fg-muted">This team has no repositories yet.</p>
                        @else
                            <ul class="mt-3 divide-y divide-line text-sm">
                                @foreach ($repositories as $repository)
                                    <li class="flex items-center gap-3 py-2">
                                        <x-lifna::status-dot :tone="$repository->log_provider === $key ? 'success' : 'neutral'" />
                                        <span class="min-w-0 flex-1 truncate"><span class="text-fg-muted">{{ $repository->project->name }} ·</span> {{ $repository->full_name }}</span>
                                        <span class="text-xs {{ $repository->log_provider === $key ? 'text-success-fg' : 'text-fg-muted' }}">{{ $repository->log_provider === $key ? 'Log search on' : 'Off' }}</span>
                                        <a href="{{ route('projects.repositories.settings', [$repository->project, $repository]) }}" class="text-xs font-medium text-accent-fg hover:underline">{{ $repository->log_provider === $key ? 'Settings' : 'Turn on' }}</a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif
            </x-lifna::card>
        @endforeach
    </div>
</x-layouts.app>
