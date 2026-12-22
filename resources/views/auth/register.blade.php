@php
    $accountType = old('account_type', request('account') === 'team' ? 'team' : 'personal');
    $labels = ['account_type' => 'Who is it for', 'team_name' => 'Team name', 'name' => 'Your name', 'email' => 'Email address', 'password' => 'Password'];
@endphp

<x-layouts.auth title="Create an account" heading="Create your Pilot account" subtitle="Start on your own, or set up a team and invite people once you're in">
    <x-auth.errors :labels="$labels" />

    <form method="POST" action="{{ route('register') }}" class="group space-y-4" data-busy-on-submit>
        @csrf
        <fieldset>
            <legend class="mb-1.5 text-sm font-medium text-fg">Who is it for?</legend>
            <div class="grid grid-cols-1 gap-2 min-[22em]:grid-cols-2" id="account_type">
                <x-lifna::choice-card name="account_type" value="personal" id="account_personal" label="Just me" description="Your own workspace" icon="lucide:user-round" :checked="$accountType === 'personal'" />
                <x-lifna::choice-card name="account_type" value="team" id="account_team" label="A team" description="You'll be the owner" icon="lucide:users-round" :checked="$accountType === 'team'" />
            </div>
            <x-lifna::field-error :messages="$errors->get('account_type')" />
        </fieldset>
        {{-- Shown by CSS alone, so it works without JavaScript; the server decides whether the name is needed. --}}
        <div class="hidden group-has-[[value=team]:checked]:block" data-team-name>
            <x-lifna::label for="team_name">Team name</x-lifna::label>
            <x-lifna::input id="team_name" name="team_name" :value="old('team_name')" maxlength="100" placeholder="Acme Agency" autocomplete="organization" :error="$errors->get('team_name')" />
        </div>
        <div>
            <x-lifna::label for="name">Your name</x-lifna::label>
            <x-lifna::input id="name" name="name" :value="old('name')" required autofocus autocomplete="name" :error="$errors->get('name')" />
        </div>
        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autocomplete="username" :error="$errors->get('email')" />
        </div>
        <div>
            <x-lifna::label for="password">Password</x-lifna::label>
            <x-lifna::password-input id="password" autocomplete="new-password" required hint="At least 12 characters." :error="$errors->get('password')" />
        </div>
        <div>
            <x-lifna::label for="password_confirmation">Confirm password</x-lifna::label>
            <x-lifna::password-input id="password_confirmation" autocomplete="new-password" required />
        </div>
        <x-lifna::button class="w-full !h-10">Create account</x-lifna::button>
        <p class="text-center text-xs leading-5 text-fg-muted">By creating an account you have read the <x-lifna::link :href="route('privacy')" :subtle="true">privacy notice</x-lifna::link>.</p>
    </form>

    <x-slot:after>
        <p>Already have an account? <x-lifna::link :href="route('login')">Sign in</x-lifna::link></p>
        <p class="mt-2 text-xs">Invited to a team? Use the link in your invitation email.</p>
    </x-slot:after>
</x-layouts.auth>
