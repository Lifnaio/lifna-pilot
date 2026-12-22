<x-layouts.auth title="Confirm your email" heading="Confirm your email" :subtitle="'We sent a link to '.auth()->user()->email">
    <div class="space-y-4 text-sm text-fg-muted">
        <p>Open it to confirm the address. Until then you can look around, but not connect GitHub, Jira, GitLab, an AI key, hosting or logs.</p>
        @if (session('error'))
            <x-lifna::alert tone="danger" :live="false">{{ session('error') }}</x-lifna::alert>
        @endif
        @if (session('status') === 'verification-link-sent' || session('status'))
            <x-lifna::alert tone="success" :live="false">We've sent a new link.</x-lifna::alert>
        @endif
        @if (\App\Services\Demo\DemoMode::active())
            <x-lifna::button class="w-full !h-10" :href="route('demo.outbox')" icon="lucide:mail-open" data-demo-open-email>Open the simulated email</x-lifna::button>
        @endif
        <form method="POST" action="{{ route('verification.send') }}" data-busy-on-submit>
            @csrf
            <x-lifna::button variant="secondary" class="w-full !h-10" icon="lucide:mail">Send the link again</x-lifna::button>
        </form>
        <x-lifna::button variant="ghost" class="w-full" :href="route('dashboard')">Continue to Pilot</x-lifna::button>
    </div>
    <x-slot:after>
        Wrong address? <x-lifna::link :href="route('settings.account')">Change it</x-lifna::link>
        <span aria-hidden="true">·</span>
        <form method="POST" action="{{ route('logout') }}" class="inline">@csrf<button type="submit" class="font-medium text-accent-fg underline underline-offset-2 hover:text-fg">Sign out</button></form>
    </x-slot:after>
</x-layouts.auth>
