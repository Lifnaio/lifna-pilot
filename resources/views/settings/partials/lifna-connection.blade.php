@if ($connection)
    <div class="flex items-center gap-3 rounded-control border border-success-line bg-success-soft px-4 py-3" data-lifna-connected>
        <x-lifna::status-dot tone="success" />
        <div class="min-w-0 flex-1 text-sm">
            <p class="font-medium text-success-fg">Connected to {{ $connection->label }}</p>
            <p class="text-success-fg">Read only · checked {{ $connection->verified_at?->diffForHumans() }}</p>
        </div>
        <form method="POST" action="{{ route('settings.hosting.destroy', 'lifna') }}">
            @csrf
            @method('DELETE')
            <x-lifna::button variant="ghost" size="sm" icon="lucide:unlink">Disconnect</x-lifna::button>
        </form>
    </div>
@endif

<form method="POST" action="{{ route('settings.hosting.lifna.connect') }}" class="{{ $connection ? 'mt-5' : '' }} space-y-4">
    @csrf
    <div>
        <x-lifna::label for="lifna_url">Lifna Cloud address</x-lifna::label>
        <x-lifna::input id="lifna_url" name="lifna_url" type="url" required placeholder="https://lifna.example.com"
            :value="old('lifna_url', ($connection ? rescue(fn () => \App\Services\Hosting\Lifna\LifnaCredential::fromConnection($connection)->baseUrl, null, false) : null) ?? config('pilot.hosting.lifna_url'))" :invalid="$errors->has('lifna_url')" />
        <x-lifna::field-error :messages="$errors->get('lifna_url')" />
        <p class="mt-1 text-xs text-fg-muted">
            You'll sign in to Lifna Cloud and choose which Lifna team this Pilot team can see. Pilot asks for read-only access and stores the
            connection encrypted. Disconnect here, or remove "Lifna Pilot" from your Lifna Cloud account's AI connections, to cut it off.
        </p>
    </div>
    <x-lifna::button icon="lucide:plug">{{ $connection ? 'Reconnect Lifna Cloud' : 'Connect Lifna Cloud' }}</x-lifna::button>
</form>

@if ($connection)
    <p class="mt-4 text-xs text-fg-muted">Next, link each repository to its Lifna Cloud site in the repository defaults.</p>
@endif
