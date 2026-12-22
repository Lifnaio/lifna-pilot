<x-layouts.auth title="Sign in" heading="Sign in to Pilot" subtitle="Welcome back">
    @if (session('status'))
        <x-lifna::alert tone="success" class="mb-5" :live="false">{{ session('status') }}</x-lifna::alert>
    @endif
    <x-auth.errors>Check them and try again, or reset your password.</x-auth.errors>

    @if (\App\Http\Controllers\GitHubSignInController::enabled())
        <form method="POST" action="{{ route('login.github') }}" data-github-sign-in>
            @csrf
            <x-lifna::provider-button />
        </form>
        <p class="mt-2 text-center text-xs text-fg-muted">Works once you've linked GitHub under Your account.</p>
        <x-lifna::divider label="or with email" class="my-5" />
    @endif

    <form method="POST" action="{{ route('login') }}" class="space-y-4" data-busy-on-submit>
        @csrf
        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autofocus autocomplete="username" :invalid="$errors->has('email')" />
        </div>
        <div>
            <div class="flex items-baseline justify-between gap-3">
                <x-lifna::label for="password">Password</x-lifna::label>
                <x-lifna::link :href="route('password.request')" class="text-sm">Forgot password?</x-lifna::link>
            </div>
            <x-lifna::password-input id="password" required :error="$errors->get('password')" />
        </div>
        <x-lifna::checkbox id="remember" name="remember" label="Keep me signed in" />
        <x-lifna::button class="w-full !h-10">Sign in</x-lifna::button>
    </form>

    @if (Route::has('register'))
        <x-slot:after>New to Pilot? <x-lifna::link :href="route('register')">Create an account</x-lifna::link></x-slot:after>
    @endif
</x-layouts.auth>
