<x-layouts.app title="Your account">
    <x-lifna::page-header title="Your account" subtitle="These settings are yours and apply in every team you belong to." icon="lucide:circle-user-round" />

    <div class="max-w-2xl space-y-6">
        <x-lifna::card :level="2" title="Profile" subtitle="Your name is shown to your teammates on tasks, approvals and invitations.">
            @php($profileErrors = $errors->getBag('updateProfileInformation'))
            <form method="POST" action="{{ route('user-profile-information.update') }}" class="space-y-4" data-profile-form>
                @csrf
                @method('PUT')
                <div>
                    <x-lifna::label for="name">Name</x-lifna::label>
                    <x-lifna::input id="name" name="name" :value="old('name', $user->name)" required maxlength="255" autocomplete="name" :invalid="$profileErrors->has('name')" />
                    <x-lifna::field-error :messages="$profileErrors->get('name')" />
                </div>
                <div>
                    <x-lifna::label for="email">Email address</x-lifna::label>
                    <x-lifna::input id="email" name="email" type="email" :value="old('email', $user->email)" required maxlength="255" autocomplete="email" :invalid="$profileErrors->has('email')" />
                    <x-lifna::field-error :messages="$profileErrors->get('email')" />
                    <p class="mt-1 text-xs text-fg-muted">You sign in with this address, and password reset links are sent to it.</p>
                </div>
                <div>
                    <x-lifna::label for="profile_current_password">Current password</x-lifna::label>
                    <x-lifna::input id="profile_current_password" name="current_password" type="password" autocomplete="current-password" :invalid="$profileErrors->has('current_password')" />
                    <x-lifna::field-error :messages="$profileErrors->get('current_password')" />
                    <p class="mt-1 text-xs text-fg-muted">Only needed when you change your email address.</p>
                </div>
                <x-lifna::button icon="lucide:check">Save profile</x-lifna::button>
            </form>
        </x-lifna::card>

        <x-lifna::card :level="2" title="Emails" subtitle="Pilot can tell you when a task you picked up or were added to is waiting on you." data-email-settings>
            <form method="POST" action="{{ route('settings.account.emails') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" name="email_when_needed" value="1" @checked($user->email_when_needed) class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                    <span>
                        <span class="font-medium text-fg">Email me when a task needs me</span>
                        <span class="block text-fg-muted">When the agent has questions, a plan or Jira comment is ready to approve, or a step fails. Pilot waits {{ \App\Services\Tasks\AttentionEmails::DELAY_MINUTES }} minutes first, so nothing is sent if you've already dealt with it, and emails once for each.</span>
                    </span>
                </label>
                <x-lifna::button variant="secondary" icon="lucide:check">Save email settings</x-lifna::button>
            </form>
        </x-lifna::card>

        <x-lifna::card :level="2" title="Password" subtitle="Changing your password signs you out of Pilot in every other browser.">
            @php($passwordErrors = $errors->getBag('updatePassword'))
            <form method="POST" action="{{ route('user-password.update') }}" class="space-y-4" data-password-form>
                @csrf
                @method('PUT')
                <div>
                    <x-lifna::label for="current_password">Current password</x-lifna::label>
                    <x-lifna::input id="current_password" name="current_password" type="password" required autocomplete="current-password" :invalid="$passwordErrors->has('current_password')" />
                    <x-lifna::field-error :messages="$passwordErrors->get('current_password')" />
                </div>
                <div>
                    <x-lifna::label for="password">New password</x-lifna::label>
                    <x-lifna::input id="password" name="password" type="password" required autocomplete="new-password" :invalid="$passwordErrors->has('password')" />
                    <x-lifna::field-error :messages="$passwordErrors->get('password')" />
                </div>
                <div>
                    <x-lifna::label for="password_confirmation">Confirm new password</x-lifna::label>
                    <x-lifna::input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" />
                </div>
                <x-lifna::button variant="secondary" icon="lucide:key-round">Change password</x-lifna::button>
            </form>
        </x-lifna::card>

        <x-lifna::card :level="2" title="Two-factor authentication" subtitle="A code from your phone is needed as well as your password, or GitHub, when you sign in." id="two-factor" class="scroll-mt-6" data-two-factor>
            @if ($user->hasEnabledTwoFactorAuthentication())
                @php($twoFactorErrors = $errors->getBag('twoFactor'))
                @php($recoveryCodesLeft = count($user->recoveryCodes()))
                <div class="space-y-4">
                    <div class="flex flex-wrap items-center gap-3">
                        <x-lifna::badge tone="success" icon="lucide:shield-check">On</x-lifna::badge>
                        <p class="text-xs text-fg-muted">
                            Turned on {{ $user->two_factor_confirmed_at->diffForHumans() }} ·
                            {{ $recoveryCodesLeft }} recovery {{ str('code')->plural($recoveryCodesLeft) }} left
                        </p>
                    </div>

                    <form method="POST" action="{{ route('settings.two-factor.recovery-codes.regenerate') }}" class="space-y-3">
                        @csrf
                        <div>
                            <x-lifna::label for="two_factor_current_password">Current password</x-lifna::label>
                            <x-lifna::input id="two_factor_current_password" name="current_password" type="password" required autocomplete="current-password" :invalid="$twoFactorErrors->has('current_password')" />
                            <x-lifna::field-error :messages="$twoFactorErrors->get('current_password')" />
                        </div>
                        <div class="flex flex-wrap justify-end gap-2">
                            <x-lifna::button variant="secondary" icon="lucide:refresh-cw" formaction="{{ route('settings.two-factor.recovery-codes.regenerate') }}">
                                New recovery codes
                            </x-lifna::button>
                            @if ($requiredBy)
                                <x-lifna::button variant="secondary" icon="lucide:smartphone" name="_method" value="DELETE" formaction="{{ route('settings.two-factor.destroy') }}">
                                    Move to a new phone
                                </x-lifna::button>
                            @else
                                <x-lifna::button variant="danger" icon="lucide:shield-off" name="_method" value="DELETE" formaction="{{ route('settings.two-factor.destroy') }}">
                                    Turn off
                                </x-lifna::button>
                            @endif
                        </div>
                    </form>
                    @if ($requiredBy)
                        <p class="text-xs text-fg-muted">{{ $requiredBy->name }} requires two-factor authentication, so you can move it to a new phone but not turn it off.</p>
                    @endif
                </div>
            @else
                @if ($requiredBy)
                    <x-lifna::alert tone="warning" class="mb-4">{{ $requiredBy->name }} requires two-factor authentication. Set it up to carry on using Pilot.</x-lifna::alert>
                @endif
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <x-lifna::badge tone="warning" icon="lucide:shield-alert">Off</x-lifna::badge>
                    <x-lifna::button :href="route('settings.two-factor.setup')" icon="lucide:shield-check">Set up two-factor</x-lifna::button>
                </div>
            @endif
        </x-lifna::card>

        <x-lifna::card :level="2" title="GitHub account" subtitle="Link your own GitHub account so Pilot knows which issues and pull requests are yours." data-github-account>
            @if ($user->hasLinkedGitHub())
                <div class="flex items-center gap-3 rounded-control border border-success-line bg-success-soft px-4 py-3">
                    <x-avatar :user="$user" class="h-9 w-9 rounded-full bg-success-soft text-sm font-semibold text-success-fg" />
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-success-fg">Linked as {{ $user->github_username }}</p>
                        <p class="text-success-fg">Confirmed with GitHub {{ $user->github_linked_at?->diffForHumans() }}. Pilot shows your GitHub photo on your profile.</p>
                    </div>
                    <form method="POST" action="{{ route('settings.account.github.destroy') }}">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button variant="ghost" size="sm" icon="lucide:unlink">Unlink</x-lifna::button>
                    </form>
                </div>
            @elseif ($githubAvailable)
                @if ($user->github_username)
                    <p class="mb-4 text-sm text-fg-muted">You told Pilot your GitHub username is <span class="font-medium text-fg">{{ $user->github_username }}</span>. Link your account to confirm it with GitHub.</p>
                @else
                    <p class="mb-4 text-sm text-fg-muted">GitHub will ask you to authorise Pilot. Pilot keeps only your GitHub username and account number, and shows your GitHub photo on your profile. Linking doesn't give Pilot access to any repositories.
                        {{ \App\Http\Controllers\GitHubSignInController::enabled() ? 'Once linked, you can also sign in with GitHub.' : 'You still sign in with your email and password.' }}</p>
                @endif
                <form method="POST" action="{{ route('settings.account.github') }}">
                    @csrf
                    <x-lifna::button icon="lucide:link">Link GitHub account</x-lifna::button>
                </form>
            @else
                <p class="text-sm text-fg-muted">GitHub isn't set up on this Pilot yet. Whoever runs it needs to register a GitHub App; the steps are in <code>docs/github-app.md</code>.</p>
            @endif
        </x-lifna::card>

        @if ($gitlabSites)
            <x-lifna::card :level="2" title="GitLab accounts" id="gitlab" class="scroll-mt-6" data-gitlab-accounts
                subtitle="Connect your own GitLab token for {{ $team->name }}, so Pilot knows which GitLab account is yours.">
                <p class="mb-4 text-sm text-fg-muted">Where a team follows GitLab's permissions, Pilot asks GitLab with your token which repositories you can read, and shows you only those and their tasks. A token belongs to one team; Pilot stores it encrypted and never shows it again.</p>
                <ul class="divide-y divide-line">
                    @foreach ($gitlabSites as $site)
                        <li class="py-3 first:pt-0 last:pb-0" data-gitlab-site="{{ $site['host'] }}">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <p class="min-w-0 flex-1 text-sm">
                                    <span class="font-medium text-fg">{{ $site['host'] }}</span>
                                    <span class="block text-fg-muted">{{ $site['connection'] ? "Connected as {$site['connection']->gitlab_username}, token ending {$site['connection']->token_hint}".($site['connection']->expires_at ? ', expires '.$site['connection']->expires_at->toFormattedDateString() : '') : 'Not connected' }}</span>
                                </p>
                                @if ($site['connection'])
                                    <form method="POST" action="{{ route('settings.account.gitlab.destroy') }}">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="host" value="{{ $site['host'] }}">
                                        <x-lifna::button variant="ghost" size="sm" icon="lucide:unlink" aria-label="Remove your {{ $site['host'] }} token">Remove</x-lifna::button>
                                    </form>
                                @endif
                            </div>
                            <details class="group mt-2" @if (old('host') === $site['host']) open @endif>
                                <summary class="inline-flex min-h-8 cursor-pointer list-none items-center gap-1.5 rounded-control text-sm font-medium text-accent-fg hover:text-fg">
                                    <iconify-icon icon="lucide:key-round" aria-hidden="true"></iconify-icon> {{ $site['connection'] ? 'Replace token' : 'Add your token' }}
                                    <iconify-icon icon="lucide:chevron-down" class="transition group-open:rotate-180" aria-hidden="true"></iconify-icon>
                                </summary>
                                <form method="POST" action="{{ route('settings.account.gitlab') }}" class="mt-3 space-y-3">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="host" value="{{ $site['host'] }}">
                                    <div>
                                        <x-lifna::label for="account-gitlab-token-{{ $loop->index }}">Personal access token for {{ $site['host'] }}</x-lifna::label>
                                        <x-lifna::input id="account-gitlab-token-{{ $loop->index }}" name="token" type="password" required autocomplete="off" spellcheck="false" :invalid="old('host') === $site['host'] && $errors->has('token')" />
                                        @if (old('host') === $site['host'])
                                            <x-lifna::field-error :messages="$errors->get('token')" />
                                        @endif
                                        <p class="mt-1 text-xs text-fg-muted">On {{ $site['host'] }}, go to Preferences, then Access tokens, and create a token with an expiry date and the read_api scope. That is enough for Pilot to see what you can read.</p>
                                    </div>
                                    <x-lifna::button size="sm" icon="lucide:check">Save and verify</x-lifna::button>
                                </form>
                            </details>
                        </li>
                    @endforeach
                </ul>
            </x-lifna::card>
        @endif
    </div>
</x-layouts.app>
