<x-layouts.guest title="Reset your password">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Reset your password</h1>
        <p class="mt-1 text-sm text-slate-500">Enter your email and we'll send you a reset link.</p>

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

    <p class="mt-6 text-center text-sm text-slate-600">
        <a href="{{ route('login') }}" class="font-medium text-purple-700 hover:text-purple-800">Back to sign in</a>
    </p>
</x-layouts.guest>
