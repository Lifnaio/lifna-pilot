@php($recovery = request()->boolean('recovery') || $errors->has('recovery_code'))
@if ($recovery)
    <x-layouts.auth title="Use a recovery code" heading="Use a recovery code" subtitle="One of the codes you saved when you turned on two-factor">
        <form method="POST" action="{{ route('two-factor.login.store') }}" class="space-y-4" data-busy-on-submit>
            @csrf
            <div>
                <x-lifna::label for="recovery_code">Recovery code</x-lifna::label>
                <x-lifna::input id="recovery_code" name="recovery_code" autocomplete="off" spellcheck="false" autocapitalize="none" placeholder="xxxxx-xxxxx" class="font-mono" required autofocus :error="$errors->get('recovery_code')" />
            </div>
            <x-lifna::button class="w-full !h-10">Sign in</x-lifna::button>
            <p class="text-xs text-fg-muted">Each code works once. Set up two-factor again once you're in, to get new codes.</p>
        </form>
        <x-slot:after><x-lifna::link :href="route('two-factor.login')">Use your authenticator app instead</x-lifna::link></x-slot:after>
    </x-layouts.auth>
@else
    <x-layouts.auth title="Two-factor authentication" heading="Enter your code" subtitle="From the authenticator app on your phone">
        <form method="POST" action="{{ route('two-factor.login.store') }}" class="space-y-4" data-two-factor-code data-busy-on-submit>
            @csrf
            <div>
                <x-lifna::label for="code">6-digit code</x-lifna::label>
                <x-lifna::code-input id="code" required autofocus :error="$errors->get('code')" />
            </div>
            <x-lifna::button class="w-full !h-10">Verify</x-lifna::button>
        </form>
        <x-lifna::divider class="my-5" />
        <p class="text-center text-sm"><x-lifna::link :href="route('two-factor.login', ['recovery' => 1])" :subtle="true">Lost your phone? Use a recovery code</x-lifna::link></p>
        <x-slot:after><x-lifna::link :href="route('login')">Back to sign in</x-lifna::link></x-slot:after>
    </x-layouts.auth>
@endif
