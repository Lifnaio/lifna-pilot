<x-layouts.auth title="Sign-ups are closed" heading="Sign-ups are closed" :subtitle="\App\Services\Demo\DemoMode::active() ? 'This demonstration uses test accounts only' : 'This Pilot only takes people who are invited'">
    <div class="space-y-4 text-sm text-fg-muted" data-registration-closed>
        @if (\App\Services\Demo\DemoMode::active())
            <p>Sign in with one of the test accounts listed in the demonstration guide you were given. Nothing you do here reaches a real service.</p>
        @else
            <p>Ask an owner or admin of your team to invite you. The invitation email has a link that creates your account.</p>
        @endif
        <x-lifna::button :href="route('login')" class="w-full">Sign in</x-lifna::button>
    </div>
</x-layouts.auth>
