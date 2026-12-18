<x-layouts.guest title="Two-factor authentication">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Two-factor authentication</h1>
        <p class="mt-1 text-sm text-slate-500">Enter the 6-digit code from your authenticator app.</p>

        <form method="POST" action="{{ route('two-factor.login.store') }}" class="mt-6 space-y-4" data-two-factor-code>
            @csrf
            <div>
                <x-lifna::label for="code">Authentication code</x-lifna::label>
                <x-two-factor-code-input autofocus :invalid="$errors->has('code')" />
                <x-lifna::field-error :messages="$errors->get('code')" />
            </div>

            <x-lifna::button class="w-full" iconRight="lucide:arrow-right">Verify</x-lifna::button>
        </form>

        <details class="group mt-6" @if ($errors->has('recovery_code')) open @endif>
            <summary class="cursor-pointer list-none text-center text-sm font-semibold text-purple-700 hover:text-purple-900">
                Lost your phone? Use a recovery code
            </summary>
            <form method="POST" action="{{ route('two-factor.login.store') }}" class="mt-4 space-y-4">
                @csrf
                <div>
                    <x-lifna::label for="recovery_code">Recovery code</x-lifna::label>
                    <x-lifna::input id="recovery_code" name="recovery_code" autocomplete="off" spellcheck="false" placeholder="xxxxx-xxxxx" class="font-mono" :invalid="$errors->has('recovery_code')" />
                    <x-lifna::field-error :messages="$errors->get('recovery_code')" />
                </div>
                <x-lifna::button variant="secondary" class="w-full" icon="lucide:life-buoy">Use recovery code</x-lifna::button>
            </form>
        </details>
    </x-lifna::card>

    <p class="mt-6 text-center text-sm text-slate-600">
        <a href="{{ route('login') }}" class="font-semibold text-purple-700 hover:text-purple-900">Back to sign in</a>
    </p>
</x-layouts.guest>
