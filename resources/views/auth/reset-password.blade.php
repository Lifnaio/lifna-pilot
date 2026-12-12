<x-layouts.guest title="Choose a new password">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Choose a new password</h1>

        <form method="POST" action="{{ route('password.update') }}" class="mt-6 space-y-4">
            @csrf
            <input type="hidden" name="token" value="{{ $request->route('token') }}">
            <div>
                <x-lifna::label for="email">Email</x-lifna::label>
                <x-lifna::input id="email" name="email" type="email" :value="old('email', $request->email)" required autocomplete="username" :invalid="$errors->has('email')" />
                <x-lifna::field-error :messages="$errors->get('email')" />
            </div>
            <div>
                <x-lifna::label for="password">New password</x-lifna::label>
                <x-lifna::input id="password" name="password" type="password" required autofocus autocomplete="new-password" :invalid="$errors->has('password')" />
                <p class="mt-1 text-xs text-slate-500">At least 12 characters.</p>
                <x-lifna::field-error :messages="$errors->get('password')" />
            </div>
            <div>
                <x-lifna::label for="password_confirmation">Confirm new password</x-lifna::label>
                <x-lifna::input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" />
            </div>
            <x-lifna::button class="w-full">Reset password</x-lifna::button>
        </form>
    </x-lifna::card>
</x-layouts.guest>
