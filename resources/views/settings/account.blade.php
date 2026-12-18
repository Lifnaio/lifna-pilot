<x-layouts.app title="Your account">
    <x-lifna::page-header title="Your account" subtitle="These settings are yours and apply in every team you belong to." icon="lucide:circle-user-round" />

    <div class="max-w-2xl space-y-6">
        <x-lifna::card title="Profile" subtitle="Your name is shown to your teammates on tasks, approvals and invitations.">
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
                    <p class="mt-1 text-xs text-slate-500">You sign in with this address, and password reset links are sent to it.</p>
                </div>
                <div>
                    <x-lifna::label for="profile_current_password">Current password</x-lifna::label>
                    <x-lifna::input id="profile_current_password" name="current_password" type="password" autocomplete="current-password" :invalid="$profileErrors->has('current_password')" />
                    <x-lifna::field-error :messages="$profileErrors->get('current_password')" />
                    <p class="mt-1 text-xs text-slate-500">Only needed when you change your email address.</p>
                </div>
                <x-lifna::button icon="lucide:check">Save profile</x-lifna::button>
            </form>
        </x-lifna::card>

        <x-lifna::card title="Emails" subtitle="Pilot can tell you when a task you picked up or were added to is waiting on you." data-email-settings>
            <form method="POST" action="{{ route('settings.account.emails') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" name="email_when_needed" value="1" @checked($user->email_when_needed) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                    <span>
                        <span class="font-medium text-slate-900">Email me when a task needs me</span>
                        <span class="block text-slate-500">When the agent has questions, a plan or Jira comment is ready to approve, or a step fails. Pilot waits {{ \App\Services\Tasks\AttentionEmails::DELAY_MINUTES }} minutes first, so nothing is sent if you've already dealt with it, and emails once for each.</span>
                    </span>
                </label>
                <x-lifna::button variant="secondary" icon="lucide:check">Save email settings</x-lifna::button>
            </form>
        </x-lifna::card>

        <x-lifna::card title="Password" subtitle="Changing your password signs you out of Pilot in every other browser.">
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

        <x-lifna::card title="Two-step sign-in" subtitle="Ask for a code from an authenticator app as well as your password, or GitHub, when you sign in." id="two-factor" data-two-factor>
            @php($confirmErrors = $errors->getBag('confirmTwoFactorAuthentication'))
            @if ($user->hasEnabledTwoFactorAuthentication())
                <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                    <iconify-icon icon="lucide:shield-check" class="text-xl text-emerald-700"></iconify-icon>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-emerald-900">On</p>
                        <p class="text-emerald-800">Turned on {{ $user->two_factor_confirmed_at->diffForHumans() }}. You have {{ count($user->recoveryCodes()) }} recovery {{ str('code')->plural(count($user->recoveryCodes())) }} left.</p>
                    </div>
                </div>

                @if (session('show_recovery_codes'))
                    <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4" data-recovery-codes>
                        <p class="text-sm font-medium text-amber-950">Your recovery codes</p>
                        <p class="mt-0.5 text-sm text-amber-800">If you lose your phone, each of these signs you in once. Save them in a password manager now: Pilot won't show them again.</p>
                        <ul class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 font-mono text-sm text-slate-900">
                            @foreach ($user->recoveryCodes() as $code)
                                <li>{{ $code }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="mt-4 flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">
                        @csrf
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:refresh-cw">Make new recovery codes</x-lifna::button>
                    </form>
                    @unless ($requiredBy)
                        <form method="POST" action="{{ route('two-factor.disable') }}">
                            @csrf
                            @method('DELETE')
                            <x-lifna::button size="sm" variant="ghost" icon="lucide:shield-off">Turn off</x-lifna::button>
                        </form>
                    @endunless
                </div>
                @if ($requiredBy)
                    <p class="mt-3 text-xs text-slate-500">{{ $requiredBy->name }} requires two-step sign-in, so it can't be turned off while you're in that team.</p>
                @endif
            @elseif ($user->two_factor_secret)
                <ol class="list-decimal space-y-4 pl-5 text-sm text-slate-700">
                    <li>
                        <p>Scan this QR code with an authenticator app, such as 1Password, Google Authenticator or Microsoft Authenticator.</p>
                        <div class="mt-3 w-fit rounded-lg border border-slate-200 bg-white p-3" data-two-factor-qr>{!! $user->twoFactorQrCodeSvg() !!}</div>
                        <p class="mt-2 text-xs text-slate-500">Can't scan it? Enter this key instead: <code class="select-all font-mono text-slate-800">{{ \Laravel\Fortify\Fortify::currentEncrypter()->decrypt($user->two_factor_secret) }}</code></p>
                    </li>
                    <li>
                        <p>Enter the 6-digit code the app shows.</p>
                        <form method="POST" action="{{ route('two-factor.confirm') }}" class="mt-2 flex flex-wrap items-center gap-2">
                            @csrf
                            <div>
                                <x-lifna::label for="two_factor_code" class="sr-only">Code</x-lifna::label>
                                <x-lifna::input id="two_factor_code" name="code" data-code-input inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" required class="w-36" :invalid="$confirmErrors->has('code')" />
                                <x-lifna::field-error :messages="$confirmErrors->get('code')" />
                            </div>
                            <x-lifna::button icon="lucide:shield-check">Turn on</x-lifna::button>
                        </form>
                    </li>
                </ol>
                <form method="POST" action="{{ route('two-factor.disable') }}" class="mt-4">
                    @csrf
                    @method('DELETE')
                    <x-lifna::button size="sm" variant="ghost">Cancel</x-lifna::button>
                </form>
            @else
                @if ($requiredBy)
                    <x-lifna::alert tone="warning" class="mb-4">{{ $requiredBy->name }} requires two-step sign-in. Turn it on to carry on using Pilot.</x-lifna::alert>
                @endif
                <p class="mb-4 text-sm text-slate-600">If someone learns your password, they still can't sign in without your phone. You'll need an authenticator app, and Pilot asks for your password first.</p>
                <form method="POST" action="{{ route('two-factor.enable') }}">
                    @csrf
                    <x-lifna::button icon="lucide:smartphone">Set up two-step sign-in</x-lifna::button>
                </form>
            @endif
        </x-lifna::card>

        <x-lifna::card title="GitHub account" subtitle="Link your own GitHub account so Pilot knows which issues and pull requests are yours." data-github-account>
            @if ($user->hasLinkedGitHub())
                <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                    <x-avatar :user="$user" class="h-9 w-9 rounded-full bg-emerald-100 text-sm font-semibold text-emerald-800" />
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-emerald-900">Linked as {{ $user->github_username }}</p>
                        <p class="text-emerald-800">Confirmed with GitHub {{ $user->github_linked_at?->diffForHumans() }}. Pilot shows your GitHub photo on your profile.</p>
                    </div>
                    <form method="POST" action="{{ route('settings.account.github.destroy') }}">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button variant="ghost" size="sm" icon="lucide:unlink">Unlink</x-lifna::button>
                    </form>
                </div>
            @elseif ($githubAvailable)
                @if ($user->github_username)
                    <p class="mb-4 text-sm text-slate-600">You told Pilot your GitHub username is <span class="font-medium text-slate-900">{{ $user->github_username }}</span>. Link your account to confirm it with GitHub.</p>
                @else
                    <p class="mb-4 text-sm text-slate-600">GitHub will ask you to authorise Pilot. Pilot keeps only your GitHub username and account number, and shows your GitHub photo on your profile. Linking doesn't give Pilot access to any repositories.
                        {{ \App\Http\Controllers\GitHubSignInController::enabled() ? 'Once linked, you can also sign in with GitHub.' : 'You still sign in with your email and password.' }}</p>
                @endif
                <form method="POST" action="{{ route('settings.account.github') }}">
                    @csrf
                    <x-lifna::button icon="lucide:link">Link GitHub account</x-lifna::button>
                </form>
            @else
                <p class="text-sm text-slate-600">GitHub isn't set up on this Pilot yet. Whoever runs it needs to register a GitHub App; the steps are in <code>docs/github-app.md</code>.</p>
            @endif
        </x-lifna::card>
    </div>
</x-layouts.app>
