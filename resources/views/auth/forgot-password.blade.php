@if (session('status'))
    {{-- A page of its own rather than a banner over the same form, and it never says whether the address has an account. --}}
    <x-layouts.auth title="Check your email" heading="Check your email" subtitle="If that address has a Pilot account, a reset link is on its way">
        <div class="space-y-4 text-sm text-fg-muted" data-reset-link-sent>
            <p>The link works for {{ config('auth.passwords.users.expire', 60) }} minutes. It can take a minute to arrive, so check your spam folder too.</p>
            @if (\App\Services\Demo\DemoMode::active())
                <x-lifna::button class="w-full !h-10" :href="route('demo.sent')" icon="lucide:mail-open" data-demo-open-email>Open the simulated email</x-lifna::button>
            @endif
            <x-lifna::button variant="secondary" class="w-full !h-10" :href="route('password.request')">Send it again</x-lifna::button>
        </div>
        <x-slot:after><x-lifna::link :href="route('login')">Back to sign in</x-lifna::link></x-slot:after>
    </x-layouts.auth>
@else
    <x-layouts.auth title="Reset your password" heading="Reset your password" subtitle="We'll email you a link to choose a new one">
        <x-auth.errors />
        <form method="POST" action="{{ route('password.email') }}" class="space-y-4" data-busy-on-submit>
            @csrf
            <div>
                <x-lifna::label for="email">Email address</x-lifna::label>
                <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autofocus autocomplete="username" :invalid="$errors->has('email')" />
            </div>
            <x-lifna::button class="w-full !h-10">Email me a reset link</x-lifna::button>
        </form>
        <x-slot:after><x-lifna::link :href="route('login')">Back to sign in</x-lifna::link></x-slot:after>
    </x-layouts.auth>
@endif
