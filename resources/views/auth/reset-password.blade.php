@php($email = old('email', $request->email))
<x-layouts.auth title="Choose a new password" heading="Choose a new password" :subtitle="$email ? 'For '.$email : null">
    <x-auth.errors :labels="['email' => 'Email address', 'password' => 'New password']" />
    <form method="POST" action="{{ route('password.update') }}" class="space-y-4" data-busy-on-submit>
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        @if ($email && ! $errors->has('email'))
            {{-- The address comes from the email's link: shown above, sent with the form, and filled in for password managers. --}}
            <input type="hidden" name="email" value="{{ $email }}">
            <input type="email" value="{{ $email }}" autocomplete="username" class="sr-only" tabindex="-1" aria-hidden="true" readonly>
        @else
            <div>
                <x-lifna::label for="email">Email address</x-lifna::label>
                <x-lifna::input id="email" name="email" type="email" :value="$email" required autocomplete="username" :error="$errors->get('email')" />
            </div>
        @endif
        <div>
            <x-lifna::label for="password">New password</x-lifna::label>
            <x-lifna::password-input id="password" autocomplete="new-password" required autofocus hint="At least 12 characters." :error="$errors->get('password')" />
        </div>
        <div>
            <x-lifna::label for="password_confirmation">Confirm new password</x-lifna::label>
            <x-lifna::password-input id="password_confirmation" autocomplete="new-password" required />
        </div>
        <x-lifna::button class="w-full !h-10">Save new password</x-lifna::button>
    </form>
    <x-slot:after><x-lifna::link :href="route('login')">Back to sign in</x-lifna::link></x-slot:after>
</x-layouts.auth>
