<x-layouts.guest title="Two-step sign-in">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Two-step sign-in</h1>
        <p class="mt-1 text-sm text-slate-500">Enter the 6-digit code from your authenticator app.</p>

        <form method="POST" action="{{ route('two-factor.login.store') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <x-lifna::label for="code">Code</x-lifna::label>
                <x-lifna::input id="code" name="code" data-code-input inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" autofocus :invalid="$errors->has('code')" />
                <x-lifna::field-error :messages="$errors->get('code')" />
            </div>

            <details class="group text-sm" @if ($errors->has('recovery_code')) open @endif>
                <summary class="cursor-pointer font-medium text-purple-700 hover:text-purple-800">Lost your phone? Use a recovery code</summary>
                <div class="mt-3">
                    <x-lifna::label for="recovery_code">Recovery code</x-lifna::label>
                    <x-lifna::input id="recovery_code" name="recovery_code" autocomplete="off" spellcheck="false" :invalid="$errors->has('recovery_code')" />
                    <x-lifna::field-error :messages="$errors->get('recovery_code')" />
                    <p class="mt-1 text-xs text-slate-500">Each recovery code works once.</p>
                </div>
            </details>

            <x-lifna::button class="w-full">Sign in</x-lifna::button>
        </form>
    </x-lifna::card>

    <p class="mt-6 text-center text-sm text-slate-600">
        <a href="{{ route('login') }}" class="font-medium text-purple-700 hover:text-purple-800">Back to sign in</a>
    </p>
</x-layouts.guest>
