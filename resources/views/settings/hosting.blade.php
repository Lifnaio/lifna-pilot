<x-settings-page current="integrations" title="Hosting" :subtitle="$organisation->name">

    <div class="space-y-6">
        @foreach ($providers as $key => $provider)
            @php($connection = $connections->get($key))
            <x-lifna::card :level="2" :title="$provider->name()" subtitle="Pilot reads environments from here, so each task shows its preview site. It never deploys or changes anything.">
                {{-- Lifna Cloud is our own product, so it shows its product symbol; other hosts show their mark or a monogram. --}}
                <x-slot:actions>@if ($key === 'lifna')<x-lifna-brand::product-icon product="cloud" :size="24" aria-hidden="true" data-brand-logo="lifna-cloud" />@else<x-lifna::brand-logo :brand="$provider->name()" size="lg" />@endif</x-slot:actions>
                @if ($key === 'lifna')
                    @include('settings.partials.lifna-connection', ['connection' => $connection])
                @else
                @if ($connection)
                    <div class="flex items-center gap-3 rounded-control border border-success-line bg-success-soft px-4 py-3">
                        <x-lifna::status-dot tone="success" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-success-fg">Connected · token ending <span class="font-mono">{{ $connection->credential_hint }}</span></p>
                            <p class="text-success-fg">Verified {{ $connection->verified_at?->diffForHumans() }}</p>
                        </div>
                        <form method="POST" action="{{ route('settings.hosting.destroy', $key) }}">
                            @csrf
                            @method('DELETE')
                            <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-lifna::button>
                        </form>
                    </div>
                @endif

                <form method="POST" action="{{ route('settings.hosting.update', $key) }}" class="{{ $connection ? 'mt-5' : '' }} space-y-4">
                    @csrf
                    @method('PUT')
                    <div>
                        <x-lifna::label for="credential-{{ $key }}">{{ $connection ? 'Replace token' : 'API token' }}</x-lifna::label>
                        <x-lifna::input id="credential-{{ $key }}" name="credential" type="password" required autocomplete="off" spellcheck="false" :invalid="$errors->has('credential')" />
                        <x-lifna::field-error :messages="$errors->get('credential')" />
                        @if ($key === 'upsun')
                            <p class="mt-1 text-xs text-fg-muted">
                                Upsun tokens can do whatever their user can, so create one for a separate machine user that has only the Viewer role on the projects Pilot should see.
                                In the Upsun Console, open that user's account settings and choose API tokens.
                                Pilot checks the token with Upsun, stores it encrypted and never shows it again.
                            </p>
                        @elseif ($key === 'vallic')
                            <p class="mt-1 text-xs text-fg-muted">
                                Vallic Cloud tokens can do whatever their user's role allows, so invite a separate user for Pilot with the Viewer role, limited to the projects Pilot should see.
                                Sign in as that user and create a token under Your account, then Access tokens. Tokens expire after 90 days at most, so add a new one here before it runs out.
                                Pilot checks the token with Vallic Cloud, stores it encrypted and never shows it again.
                            </p>
                        @endif
                    </div>
                    <x-lifna::button icon="lucide:key-round">{{ $connection ? 'Replace token' : 'Save and verify' }}</x-lifna::button>
                </form>

                @if ($connection)
                    <p class="mt-4 text-xs text-fg-muted">Next, link each repository to its {{ $provider->name() }} project in the repository defaults.</p>
                @endif
                @endif
            </x-lifna::card>
        @endforeach
    </div>
</x-settings-page>
