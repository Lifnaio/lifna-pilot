<x-layouts.guest title="Reset your password">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-fg">Reset your password</h1>
        <p class="mt-1 text-sm text-fg-muted">Enter your email and we'll send you a reset link.</p>

        @if (session('status'))
            <x-lifna::alert tone="success" class="mt-4">{{ session('status') }}</x-lifna::alert>
        @endif

        <form method="POST" action="{{ route('password.email') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <x-lifna::label for="email">Email</x-lifna::label>
                <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autofocus autocomplete="username" :invalid="$errors->has('email')" />
                <x-lifna::field-error :messages="$errors->get('email')" />
            </div>
            <x-lifna::button class="w-full">Send reset link</x-lifna::button>
        </form>
    </x-lifna::card>

    <p class="mt-6 text-center text-sm text-fg-muted">
        <a href="{{ route('login') }}" class="font-medium text-accent-fg hover:text-fg">Back to sign in</a>
    </p>
</x-layouts.guest>
