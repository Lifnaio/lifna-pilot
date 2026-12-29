<x-layouts.app :title="$person->name.' · Super admin'" admin="people">
    <a href="{{ route('admin.users') }}" class="mb-3 inline-flex items-center gap-1 text-sm text-fg-muted hover:text-fg" data-admin-back><iconify-icon icon="lucide:arrow-left" aria-hidden="true"></iconify-icon>People</a>
    <x-lifna::page-header :title="$person->name" :subtitle="$person->email.' · joined '.$person->created_at->format('j M Y')" icon="lucide:user-round" />

    @error('person')
        <x-lifna::alert tone="danger" class="mb-6">{{ $message }}</x-lifna::alert>
    @enderror

    @if ($person->isErased())
        <x-lifna::alert tone="neutral" class="mb-6">Erased on {{ $person->erased_at->format('j M Y \a\t H:i') }}. Their name, email and sign-in details were removed; what they wrote in their teams' tasks stays with those teams.</x-lifna::alert>
    @elseif ($person->isBlocked())
        <x-lifna::alert tone="warning" class="mb-6">Blocked on {{ $person->blocked_at->format('j M Y \a\t H:i') }}. They can't sign in with a password or GitHub until you unblock them.</x-lifna::alert>
    @endif

    <div class="grid items-start gap-6 lg:grid-cols-2">
        <x-lifna::card :level="2" padding="p-0" :title="$teams->count().' '.str('team')->plural($teams->count())">
            @if ($teams->isEmpty())
                <p class="px-5 pb-5 text-sm text-fg-muted">Not in any team.</p>
            @else
                <ul class="divide-y divide-line border-t border-line">
                    @foreach ($teams as $team)
                        <li class="flex items-center gap-3 px-5 py-2.5 text-sm">
                            <div class="min-w-0 flex-1">
                                <a href="{{ route('admin.teams.show', $team) }}" class="block truncate font-medium text-fg hover:text-fg">{{ $team->name }}</a>
                                <p class="truncate text-xs text-fg-muted">{{ $team->personal ? 'Personal workspace' : $team->members_count.' '.str('member')->plural($team->members_count) }}</p>
                            </div>
                            <x-lifna::badge :tone="$team->membership->role === \App\Enums\OrganisationRole::Owner ? 'purple' : 'neutral'">{{ $team->membership->role->label() }}</x-lifna::badge>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-lifna::card>

        @unless ($person->isErased())
        <div class="space-y-6">
            <x-lifna::card :level="2" title="Sign-in" subtitle="You never see or set their password.">
                <div class="space-y-4">
                    <div class="flex items-center justify-between gap-3">
                        <div class="min-w-0 text-sm">
                            <p class="font-medium text-fg">Password</p>
                            <p class="text-fg-muted">Email them a link to choose a new one.</p>
                        </div>
                        <form method="POST" action="{{ route('admin.users.password-reset', $person) }}">
                            @csrf
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:mail">Send reset link</x-lifna::button>
                        </form>
                    </div>

                    <div class="flex items-center justify-between gap-3 border-t border-line pt-4">
                        <div class="min-w-0 text-sm">
                            <p class="flex items-center gap-1.5 font-medium text-fg"><x-lifna::brand-logo brand="github" size="sm" />GitHub</p>
                            <p class="truncate text-fg-muted">{{ $person->hasLinkedGitHub() ? 'Linked to '.$person->github_username.'.' : 'Not linked.' }}</p>
                        </div>
                        @if ($person->hasLinkedGitHub())
                            <form method="POST" action="{{ route('admin.users.github.destroy', $person) }}" data-confirm="Unlink their GitHub account? They will no longer be able to sign in with GitHub.">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button size="sm" variant="secondary" icon="lucide:unlink">Unlink</x-lifna::button>
                            </form>
                        @endif
                    </div>

                    <div class="flex items-center justify-between gap-3 border-t border-line pt-4" data-admin-two-factor>
                        <div class="min-w-0 text-sm">
                            <p class="flex items-center gap-1.5 font-medium text-fg"><iconify-icon icon="lucide:smartphone"></iconify-icon>Two-factor authentication</p>
                            <p class="truncate text-fg-muted">{{ $person->hasEnabledTwoFactorAuthentication() ? 'On. Turn it off only once you are sure the request is really from them.' : 'Off.' }}</p>
                        </div>
                        @if ($person->hasEnabledTwoFactorAuthentication())
                            <form method="POST" action="{{ route('admin.users.two-factor.destroy', $person) }}" data-confirm="Turn off two-factor for {{ $person->name }}? Their password alone will then sign them in.">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button size="sm" variant="secondary" icon="lucide:shield-off">Turn off</x-lifna::button>
                            </form>
                        @endif
                    </div>
                </div>
            </x-lifna::card>

            <x-lifna::card :level="2" :title="$person->isBlocked() ? 'Unblock' : 'Block'" :subtitle="$person->isBlocked() ? 'Let them sign in again. Their teams and work are unchanged.' : 'Sign them out everywhere and stop them signing in. Their teams and work stay as they are.'">
                @if ($person->isSuperAdmin())
                    <p class="text-sm text-fg-muted">Super admins can't be blocked. Revoke super admin on the server first.</p>
                @elseif ($person->is(auth()->user()))
                    <p class="text-sm text-fg-muted">You can't block yourself.</p>
                @elseif ($person->isBlocked())
                    <form method="POST" action="{{ route('admin.users.unblock', $person) }}">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button variant="secondary" icon="lucide:lock-open">Unblock {{ $person->name }}</x-lifna::button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.users.block', $person) }}" data-confirm="Block {{ $person->name }}? They will be signed out everywhere.">
                        @csrf
                        <x-lifna::button variant="danger" icon="lucide:ban">Block {{ $person->name }}</x-lifna::button>
                    </form>
                @endif
            </x-lifna::card>

            <x-lifna::card :level="2" title="Personal data" subtitle="For GDPR requests. You never see the export or what they wrote.">
                <div class="space-y-4">
                    <div class="flex items-center justify-between gap-3">
                        <div class="min-w-0 text-sm">
                            <p class="font-medium text-fg">Export</p>
                            <p class="text-fg-muted">Email them a file of everything Pilot holds about them.</p>
                        </div>
                        <form method="POST" action="{{ route('admin.users.data-export', $person) }}" class="shrink-0">
                            @csrf
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:file-down">Send export</x-lifna::button>
                        </form>
                    </div>

                    <div class="border-t border-line pt-4 text-sm">
                        <p class="font-medium text-fg">Erase account</p>
                        <p class="text-fg-muted">Removes their name, email, sign-in details and connections, takes them out of every team, and deletes their personal workspace. What they wrote in their teams' tasks stays with those teams. This can't be undone.</p>
                        @if ($person->isSuperAdmin() || $person->is(auth()->user()))
                            <p class="mt-3 text-fg-muted">{{ $person->is(auth()->user()) ? 'You can\'t erase your own account here.' : 'Super admins can\'t be erased. Revoke super admin on the server first.' }}</p>
                        @elseif ($blockingTeams->isNotEmpty())
                            <x-lifna::alert tone="warning" class="mt-3">They are the only owner of {{ $blockingTeams->pluck('name')->join(', ', ' and ') }}. Make someone else an owner first.</x-lifna::alert>
                        @else
                            <form method="POST" action="{{ route('admin.users.erase', $person) }}" class="mt-3 flex flex-wrap items-end gap-2">
                                @csrf
                                @method('DELETE')
                                <div class="min-w-0 flex-1">
                                    <x-lifna::label for="confirm_email">Type {{ $person->email }} to confirm</x-lifna::label>
                                    <x-lifna::input id="confirm_email" name="confirm_email" autocomplete="off" required />
                                    @error('confirm_email')
                                        <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                                    @enderror
                                </div>
                                <x-lifna::button variant="danger" icon="lucide:user-x">Erase account</x-lifna::button>
                            </form>
                        @endif
                    </div>
                </div>
            </x-lifna::card>
        </div>
        @endunless
    </div>

    <p class="mt-6 text-xs text-fg-muted">Every action on this page is recorded in the platform audit trail.</p>
</x-layouts.app>
