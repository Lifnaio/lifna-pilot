<x-layouts.guest title="Confirm your password">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Confirm your password</h1>
        <p class="mt-1 text-sm text-slate-500">This is a secure area. Please confirm your password to continue.</p>

        <form method="POST" action="{{ route('password.confirm.store') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <x-lifna::label for="password">Password</x-lifna::label>
                <x-lifna::input id="password" name="password" type="password" required autofocus autocomplete="current-password" :invalid="$errors->has('password')" />
                <x-lifna::field-error :messages="$errors->get('password')" />
            </div>
            <x-lifna::button class="w-full">Confirm</x-lifna::button>
        </form>
    </x-lifna::card>
</x-layouts.guest>
