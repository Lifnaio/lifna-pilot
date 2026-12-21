<x-layouts.auth title="Confirm it's you" heading="Confirm it's you" subtitle="Enter your password to change security settings">
    <form method="POST" action="{{ route('password.confirm.store') }}" class="space-y-4" data-busy-on-submit>
        @csrf
        <div>
            <x-lifna::label for="password">Password</x-lifna::label>
            <x-lifna::password-input id="password" required autofocus :error="$errors->get('password')" />
        </div>
        <x-lifna::button class="w-full !h-10">Confirm</x-lifna::button>
    </form>
    <x-slot:after><x-lifna::link :href="url()->previous() !== url()->current() ? url()->previous() : route('dashboard')">Back to Pilot</x-lifna::link></x-slot:after>
</x-layouts.auth>
