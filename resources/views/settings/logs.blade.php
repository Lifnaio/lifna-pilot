<x-layouts.app title="Logs">
    <x-lifna::page-header title="Logs" :subtitle="$organisation->name" icon="lucide:scroll-text" />

    <div class="max-w-2xl space-y-6">
        @foreach ($providers as $key => $provider)
            @php($connection = $connections->get($key))
            <x-lifna::card :title="$provider->name()" subtitle="The agent can search a live site's errors while it plans a ticket, so it can find the cause of a bug. Pilot only searches; it never changes anything in your account.">
                @if ($connection)
                    <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                        <x-lifna::status-dot tone="success" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-emerald-900">Connected · {{ $provider->regions()[$connection->region] ?? $connection->region }} · token ending <span class="font-mono">{{ $connection->credential_hint }}</span></p>
                            <p class="text-emerald-800">Verified {{ $connection->verified_at?->diffForHumans() }}</p>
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
                        <select id="region-{{ $key }}" name="region" required class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                            @foreach ($provider->regions() as $code => $label)
                                <option value="{{ $code }}" @selected(old('region', $connection?->region) === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <x-lifna::field-error :messages="$errors->get('region')" />
                        <p class="mt-1 text-xs text-slate-500">The address you sign in to {{ $provider->name() }} at shows the region.</p>
                    </div>
                    <div>
                        <x-lifna::label for="credential-{{ $key }}">{{ $connection ? 'Replace API token' : 'API token' }}</x-lifna::label>
                        <x-lifna::input id="credential-{{ $key }}" name="credential" type="password" required autocomplete="off" spellcheck="false" :invalid="$errors->has('credential')" />
                        <x-lifna::field-error :messages="$errors->get('credential')" />
                        @if ($key === 'logzio')
                            <p class="mt-1 text-xs text-slate-500">
                                Logz.io API tokens can't be limited to reading, so make one in a sub account that holds only the logs Pilot should see.
                                In Logz.io, open Settings, then Manage tokens, then API tokens. The API needs a Pro or Enterprise plan.
                                Pilot checks the token with Logz.io, stores it encrypted and never shows it again.
                            </p>
                        @endif
                    </div>
                    <x-lifna::button icon="lucide:key-round">{{ $connection ? 'Replace token' : 'Save and verify' }}</x-lifna::button>
                </form>

                @if ($connection)
                    <p class="mt-4 text-xs text-slate-500">Next, turn log search on for each repository in its settings, and choose which logs belong to its site.</p>
                @endif
            </x-lifna::card>
        @endforeach
    </div>
</x-layouts.app>
