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

        <x-lifna::card title="Open in Devixar" subtitle="If you use the Devixar editor, tasks can open their repository on your computer with one click." data-devixar-settings>
            <form method="POST" action="{{ route('settings.account.editor') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <div>
                    <x-lifna::label for="devixar_folder">Folder your repositories are in</x-lifna::label>
                    <x-lifna::input id="devixar_folder" name="devixar_folder" maxlength="500" spellcheck="false" autocomplete="off" class="font-mono" placeholder="/home/you/Sites"
                        :value="old('devixar_folder', $user->devixar_folder)" :invalid="$errors->has('devixar_folder')" />
                    <x-lifna::field-error :messages="$errors->get('devixar_folder')" />
                    <p class="mt-1 text-xs text-slate-500">The full path on your computer. Pilot adds the repository's name, so <code>acme/shop</code> opens <code>/home/you/Sites/shop</code>. Only you see it. Leave it empty to turn this off.</p>
                </div>
                <x-lifna::button variant="secondary" icon="lucide:check">Save editor settings</x-lifna::button>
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

        <x-lifna::card title="GitHub account" subtitle="Link your own GitHub account so Pilot knows which issues and pull requests are yours." data-github-account>
            @if ($user->hasLinkedGitHub())
                <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                    <x-lifna::status-dot tone="success" />
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-emerald-900">Linked as {{ $user->github_username }}</p>
                        <p class="text-emerald-800">Confirmed with GitHub {{ $user->github_linked_at?->diffForHumans() }}</p>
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
                    <p class="mb-4 text-sm text-slate-600">GitHub will ask you to authorise Pilot. Pilot keeps only your GitHub username and account number. Linking doesn't give Pilot access to any repositories.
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
