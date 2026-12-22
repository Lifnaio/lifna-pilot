@php
    // Says what the password opens: the same check guards sign-in security and the super admin area.
    $openingAdmin = str_starts_with((string) parse_url((string) session('url.intended'), PHP_URL_PATH), '/admin');
    // Going back to an admin page would only ask for the password again.
    $back = $openingAdmin || url()->previous() === url()->current() ? route('dashboard') : url()->previous();
@endphp
<x-layouts.auth title="Confirm it's you" heading="Confirm it's you" :subtitle="$openingAdmin ? 'Enter your password to open Super admin' : 'Enter your password to change security settings'">
    <form method="POST" action="{{ route('password.confirm.store') }}" class="space-y-4" data-busy-on-submit>
        @csrf
        <div>
            <x-lifna::label for="password">Password</x-lifna::label>
            <x-lifna::password-input id="password" required autofocus :error="$errors->get('password')" />
        </div>
        <x-lifna::button class="w-full !h-10">Confirm</x-lifna::button>
    </form>
    <x-slot:after><x-lifna::link :href="$back">Back to Pilot</x-lifna::link></x-slot:after>
</x-layouts.auth>
