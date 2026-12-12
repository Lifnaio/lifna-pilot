<x-layouts.guest title="Create an account">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Create an account</h1>
        <p class="mt-1 text-sm text-slate-500">You'll get a personal workspace. You can invite your team later.</p>

        <form method="POST" action="{{ route('register') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <x-lifna::label for="name">Name</x-lifna::label>
                <x-lifna::input id="name" name="name" :value="old('name')" required autofocus autocomplete="name" :invalid="$errors->has('name')" />
                <x-lifna::field-error :messages="$errors->get('name')" />
            </div>
            <div>
                <x-lifna::label for="email">Email</x-lifna::label>
                <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autocomplete="username" :invalid="$errors->has('email')" />
                <x-lifna::field-error :messages="$errors->get('email')" />
            </div>
            <div>
                <x-lifna::label for="password">Password</x-lifna::label>
                <x-lifna::input id="password" name="password" type="password" required autocomplete="new-password" :invalid="$errors->has('password')" />
                <p class="mt-1 text-xs text-slate-500">At least 12 characters.</p>
                <x-lifna::field-error :messages="$errors->get('password')" />
            </div>
            <div>
                <x-lifna::label for="password_confirmation">Confirm password</x-lifna::label>
                <x-lifna::input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" />
            </div>
            <x-lifna::button class="w-full">Create account</x-lifna::button>
        </form>
    </x-lifna::card>

    <p class="mt-6 text-center text-sm text-slate-600">
        Already have an account? <a href="{{ route('login') }}" class="font-medium text-purple-700 hover:text-purple-800">Sign in</a>
    </p>
</x-layouts.guest>
