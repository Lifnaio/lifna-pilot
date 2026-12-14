@php
    $accountType = old('account_type', request('account') === 'team' ? 'team' : 'personal');
@endphp

<x-layouts.guest title="Create an account">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Create an account</h1>
        <p class="mt-1 text-sm text-slate-500">Start on your own, or set up a team and invite people once you're in.</p>

        <form method="POST" action="{{ route('register') }}" class="group mt-6 space-y-4">
            @csrf
            <fieldset>
                <legend class="text-sm font-medium text-slate-700">Who is this account for?</legend>
                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                    @foreach ([
                        'personal' => ['Just me', 'A personal workspace for your own projects.', 'lucide:user-round'],
                        'team' => ['A team', 'A shared workspace for an agency or company. You\'ll be the owner.', 'lucide:users-round'],
                    ] as $value => [$label, $hint, $icon])
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl px-3 py-2.5 ring-1 ring-slate-200 hover:bg-slate-50 has-[:checked]:bg-purple-50 has-[:checked]:ring-2 has-[:checked]:ring-purple-600">
                            <input type="radio" name="account_type" id="account_{{ $value }}" value="{{ $value }}" @checked($accountType === $value) class="mt-1 border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span>
                                <span class="flex items-center gap-1.5 text-sm font-semibold text-slate-900">
                                    <iconify-icon icon="{{ $icon }}" class="text-base text-purple-700"></iconify-icon>{{ $label }}
                                </span>
                                <span class="mt-0.5 block text-xs text-slate-500">{{ $hint }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
                <x-lifna::field-error :messages="$errors->get('account_type')" />
            </fieldset>
            {{-- Shown by CSS alone, so it works without JavaScript; the server decides whether the name is needed. --}}
            <div class="hidden group-has-[[value=team]:checked]:block" data-team-name>
                <x-lifna::label for="team_name">Team name</x-lifna::label>
                <x-lifna::input id="team_name" name="team_name" :value="old('team_name')" maxlength="100" placeholder="Acme Agency" autocomplete="organization" :invalid="$errors->has('team_name')" />
                <x-lifna::field-error :messages="$errors->get('team_name')" />
            </div>
            <div>
                <x-lifna::label for="name">Your name</x-lifna::label>
                <x-lifna::input id="name" name="name" :value="old('name')" required autofocus autocomplete="name" :invalid="$errors->has('name')" />
                <x-lifna::field-error :messages="$errors->get('name')" />
            </div>
            <div>
                <x-lifna::label for="email">Email</x-lifna::label>
                <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autocomplete="username" :invalid="$errors->has('email')" />
                <x-lifna::field-error :messages="$errors->get('email')" />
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
            <x-lifna::button class="w-full">Create account</x-lifna::button>
            <p class="text-center text-xs text-slate-500">
                Joining a team that invited you? Use the link in your invitation email instead.
            </p>
        </form>
    </x-lifna::card>

    <p class="mt-6 text-center text-sm text-slate-600">
        Already have an account? <a href="{{ route('login') }}" class="font-medium text-purple-700 hover:text-purple-800">Sign in</a>
    </p>
</x-layouts.guest>
