<x-layouts.app title="AI providers">
    <x-lifna::page-header title="AI providers" :subtitle="$organisation->name" icon="lucide:bot" />

    <div class="max-w-2xl space-y-6">
        <x-lifna::card title="Claude (Anthropic)" subtitle="Pilot uses this key for planning and implementing tasks in this organisation.">
            @if ($anthropic)
                <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                    <x-lifna::status-dot tone="success" />
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-emerald-900">Connected · key ending <span class="font-mono">{{ $anthropic->key_hint }}</span></p>
                        <p class="text-emerald-800">Verified {{ $anthropic->verified_at?->diffForHumans() }}</p>
                    </div>
                    <form method="POST" action="{{ route('settings.ai.destroy') }}">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-lifna::button>
                    </form>
                </div>
            @endif

            <form method="POST" action="{{ route('settings.ai.update') }}" class="{{ $anthropic ? 'mt-5' : '' }} space-y-4">
                @csrf
                @method('PUT')
                <div>
                    <x-lifna::label for="api_key">{{ $anthropic ? 'Replace key' : 'API key' }}</x-lifna::label>
                    <x-lifna::input id="api_key" name="api_key" type="password" required autocomplete="off" spellcheck="false" placeholder="sk-ant-…" :invalid="$errors->has('api_key')" />
                    <x-lifna::field-error :messages="$errors->get('api_key')" />
                    <p class="mt-1 text-xs text-slate-500">Create a key in the Claude Console under API keys. Pilot checks it with Anthropic, stores it encrypted, and never shows it again. It is never sent to the machines that run code.</p>
                </div>
                <x-lifna::button icon="lucide:key-round">{{ $anthropic ? 'Replace key' : 'Save and verify' }}</x-lifna::button>
            </form>
        </x-lifna::card>
    </div>
</x-layouts.app>
