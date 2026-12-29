{{-- The box for the team's Claude key. Needs $label and $button. The saved key itself is never sent to the page. --}}
<form method="POST" action="{{ route('settings.ai.update') }}" class="space-y-4">
    @csrf
    @method('PUT')
    <div>
        <x-lifna::label for="api_key">{{ $label }}</x-lifna::label>
        <x-lifna::input id="api_key" name="api_key" type="password" required autocomplete="off" spellcheck="false" placeholder="sk-ant-…" :invalid="$errors->has('api_key')" />
        <x-lifna::field-error :messages="$errors->get('api_key')" />
        @if (\App\Services\Demo\DemoMode::active())
            <p class="mt-1 text-xs text-warning-fg" data-demo-hint>Demo: Claude is simulated, so enter <span class="font-mono">sk-ant-demo</span>. A key that looks real (<span class="font-mono">sk-ant-api…</span>) is refused.</p>
        @endif
        <p class="mt-1 text-xs text-fg-muted">Create a key in the Claude Console under API keys. Pilot checks it with Anthropic, stores it encrypted, and never shows it again. It is never sent to the machines that run code.</p>
    </div>
    <x-lifna::button icon="lucide:key-round">{{ $button }}</x-lifna::button>
</form>
