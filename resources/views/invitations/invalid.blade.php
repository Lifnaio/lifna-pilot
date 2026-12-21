<x-layouts.auth title="Invitation link not working" heading="This invitation link doesn't work" subtitle="It may have expired, been withdrawn or already been used">
    <div class="space-y-4 text-sm text-fg-muted" data-invitation-invalid>
        <p>Invitations last {{ \App\Services\InvitationService::EXPIRES_IN_DAYS }} days and work once. Ask the person who invited you to send a new one.</p>
        <p>If you've already accepted it, sign in and the team will be in your team menu.</p>
        <x-lifna::button :href="route('login')" variant="secondary" class="w-full">Sign in</x-lifna::button>
    </div>
</x-layouts.auth>
