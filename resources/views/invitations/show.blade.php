<x-layouts.guest title="Join {{ $invitation->organisation->name }}">
    <x-lifna::card>
        <div class="flex items-center gap-3">
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-purple-100 text-purple-700"><iconify-icon icon="lucide:building-2" class="text-xl"></iconify-icon></span>
            <div>
                <h1 class="text-xl font-semibold text-slate-900">Join {{ $invitation->organisation->name }}</h1>
                <p class="text-sm text-slate-500">{{ $invitation->inviter?->name ?? 'Someone' }} invited {{ $invitation->email }} as {{ mb_strtolower($invitation->role->label()) }}.</p>
            </div>
        </div>

        @if ($user && $emailMatches)
            <form method="POST" action="{{ route('invitations.accept', $token) }}" class="mt-6">
                @csrf
                <x-lifna::button class="w-full" icon="lucide:check">Accept and join</x-lifna::button>
            </form>
        @elseif ($user)
            <x-lifna::alert tone="warning" class="mt-6">
                You're signed in as {{ $user->email }}, but this invitation is for {{ $invitation->email }}. Sign out and sign in with that address to accept it.
            </x-lifna::alert>
        @elseif ($hasAccount)
            <p class="mt-6 text-sm text-slate-600">You already have a Pilot account with this address. Sign in and you'll come straight back here to accept.</p>
            <x-lifna::button class="mt-4 w-full" :href="route('login')" icon="lucide:log-in">Sign in to accept</x-lifna::button>
        @else
            <p class="mt-6 text-sm text-slate-600">Create your account to join. You'll also get a personal workspace of your own.</p>
            <form method="POST" action="{{ route('invitations.register', $token) }}" class="mt-4 space-y-4">
                @csrf
                <div>
                    <x-lifna::label for="email">Email</x-lifna::label>
                    <x-lifna::input id="email" type="email" :value="$invitation->email" disabled />
                </div>
                <div>
                    <x-lifna::label for="name">Name</x-lifna::label>
                    <x-lifna::input id="name" name="name" :value="old('name')" required autofocus autocomplete="name" :invalid="$errors->has('name')" />
                    <x-lifna::field-error :messages="$errors->get('name')" />
                </div>
                <div>
                    <x-lifna::label for="password">Password</x-lifna::label>
                    <x-lifna::input id="password" name="password" type="password" required autocomplete="new-password" :invalid="$errors->has('password')" />
                    <p class="mt-1 text-xs text-slate-500">At least 12 characters.</p>
                    <x-lifna::field-error :messages="$errors->get('password')" />
                </div>
                <div>
                    <x-lifna::label for="password_confirmation">Confirm password</x-lifna::label>
                    <x-lifna::input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" />
                </div>
                <x-lifna::button class="w-full">Create account and join</x-lifna::button>
            </form>
        @endif
    </x-lifna::card>
</x-layouts.guest>
