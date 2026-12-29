<x-settings-page current="account" title="Account" page-title="Your account" subtitle="Yours, in every team you belong to.">

    <div class="space-y-6">
        <x-lifna::card :level="2" title="Profile" subtitle="Your name is shown to your teammates on tasks, approvals and invitations.">
            @php($profileErrors = $errors->getBag('updateProfileInformation'))
            <form method="POST" action="{{ route('user-profile-information.update') }}" class="space-y-4" data-profile-form data-saved-email="{{ $user->email }}">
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
                {{-- Hidden by the page's script until the address changes. Without the script it stays in view. --}}
                <div data-email-password>
                    <x-lifna::label for="profile_current_password">Current password</x-lifna::label>
                    <x-lifna::input id="profile_current_password" name="current_password" type="password" autocomplete="current-password" :invalid="$profileErrors->has('current_password')" />
                    <x-lifna::field-error :messages="$profileErrors->get('current_password')" />
                    <p class="mt-1 text-xs text-fg-muted">Needed to change your email address.</p>
                </div>
                <x-lifna::button icon="lucide:check">Save profile</x-lifna::button>
            </form>
            <p class="mt-5 text-sm text-fg-muted">Your password and two-factor authentication are under <a href="{{ route('settings.security') }}#change-password" class="font-medium text-accent-fg hover:text-fg hover:underline">Sign-in and security</a>.</p>
        </x-lifna::card>

        <x-lifna::card :level="2" title="GitHub account" id="github" class="scroll-mt-20" subtitle="Link your own GitHub account so Pilot knows which issues and pull requests are yours." data-github-account>
            <x-slot:actions><x-lifna::brand-logo :brand="'github'" size="lg" /></x-slot:actions>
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
                    <x-lifna::button><x-lifna::brand-logo brand="github" size="sm" class="-ml-0.5" />Link GitHub account</x-lifna::button>
                </form>
            @else
                <p class="text-sm text-fg-muted">GitHub isn't set up on this Pilot yet. Whoever runs it needs to register a GitHub App; the steps are in <code>docs/github-app.md</code>.</p>
            @endif
        </x-lifna::card>

        @if ($gitlabSites)
            <x-lifna::card :level="2" title="GitLab accounts" id="gitlab" class="scroll-mt-6" data-gitlab-accounts
                subtitle="Connect your own GitLab token for {{ $team->name }}, so Pilot knows which GitLab account is yours.">
                <x-slot:actions><x-lifna::brand-logo :brand="'gitlab'" size="lg" /></x-slot:actions>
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
</x-settings-page>
