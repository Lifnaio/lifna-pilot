@php
    $team = $invitation->organisation->name;
    $inviter = $invitation->inviter?->name ?? 'Someone';
    $role = mb_strtolower($invitation->role->label());
    $article = in_array(mb_substr($role, 0, 1), ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
@endphp
@if ($user && ! $emailMatches)
    <x-layouts.auth title="Invitation for someone else" heading="This invitation is for someone else" :subtitle="'It was sent to '.$invitation->email">
        <div class="space-y-4 text-sm text-fg-muted" data-invitation-wrong-account>
            <p>You're signed in as <span class="font-medium text-fg">{{ $user->email }}</span>. Sign out, then open the link again and sign in or create an account with the invited address.</p>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <x-lifna::button variant="secondary" class="w-full !h-10">Sign out</x-lifna::button>
            </form>
        </div>
        <x-slot:after><x-lifna::link :href="route('dashboard')">Back to Pilot</x-lifna::link></x-slot:after>
    </x-layouts.auth>
@elseif ($user)
    <x-layouts.auth :title="'Join '.$team" :heading="'Join '.$team.' on Pilot'" :subtitle="$inviter.' invited you as '.$article.' '.$role">
        <dl class="divide-y divide-line text-sm" data-invitation-summary>
            <div class="flex justify-between gap-4 pb-3"><dt class="text-fg-muted">Team</dt><dd class="font-medium text-fg">{{ $team }}</dd></div>
            <div class="flex justify-between gap-4 py-3"><dt class="text-fg-muted">Role</dt><dd class="text-fg">{{ $invitation->role->label() }}</dd></div>
            <div class="flex justify-between gap-4 pt-3"><dt class="text-fg-muted">Signed in as</dt><dd class="min-w-0 truncate text-fg">{{ $user->email }}</dd></div>
        </dl>
        <form method="POST" action="{{ route('invitations.accept', $token) }}" class="mt-5" data-busy-on-submit>
            @csrf
            <x-lifna::button class="w-full !h-10">Accept and join</x-lifna::button>
        </form>
        <x-slot:after>
            Not you?
            <form method="POST" action="{{ route('logout') }}" class="inline">@csrf<button type="submit" class="font-medium text-accent-fg underline underline-offset-2 hover:text-fg">Sign out</button></form>
        </x-slot:after>
    </x-layouts.auth>
@elseif ($hasAccount)
    <x-layouts.auth :title="'Join '.$team" :heading="'Join '.$team.' on Pilot'" :subtitle="$inviter.' invited '.$invitation->email.' as '.$article.' '.$role">
        <div class="space-y-4 text-sm text-fg-muted">
            <p>You already have a Pilot account with this address. Sign in and you'll come straight back here to accept.</p>
            <x-lifna::button class="w-full !h-10" :href="route('login')">Sign in to accept</x-lifna::button>
        </div>
        @if ($invitation->expires_at)
            <x-slot:after><p class="text-xs">The invitation expires on {{ $invitation->expires_at->format('j F') }}.</p></x-slot:after>
        @endif
    </x-layouts.auth>
@else
    <x-layouts.auth :title="'Join '.$team" :heading="'Join '.$team.' on Pilot'" :subtitle="$inviter.' invited '.$invitation->email.' as '.$article.' '.$role">
        <x-auth.errors :labels="['name' => 'Your name', 'password' => 'Password']" />
        <form method="POST" action="{{ route('invitations.register', $token) }}" class="space-y-4" data-busy-on-submit>
            @csrf
            <div>
                <x-lifna::label for="email">Email address</x-lifna::label>
                <x-lifna::input id="email" type="email" :value="$invitation->email" disabled autocomplete="username" hint="The invitation is for this address." />
            </div>
            <div>
                <x-lifna::label for="name">Your name</x-lifna::label>
                <x-lifna::input id="name" name="name" :value="old('name')" required autofocus autocomplete="name" :error="$errors->get('name')" />
            </div>
            <div>
                <x-lifna::label for="password">Password</x-lifna::label>
                <x-lifna::password-input id="password" autocomplete="new-password" required hint="At least 12 characters." :error="$errors->get('password')" />
            </div>
            <div>
                <x-lifna::label for="password_confirmation">Confirm password</x-lifna::label>
                <x-lifna::password-input id="password_confirmation" autocomplete="new-password" required />
            </div>
            <x-lifna::button class="w-full !h-10">Create account and join</x-lifna::button>
            <x-auth.terms-notice />
        </form>
        <x-slot:after>
            <p>Already have an account? <x-lifna::link :href="route('login')">Sign in to accept</x-lifna::link></p>
            @if ($invitation->expires_at)
                <p class="mt-2 text-xs">The invitation expires on {{ $invitation->expires_at->format('j F') }}.</p>
            @endif
        </x-slot:after>
    </x-layouts.auth>
@endif
