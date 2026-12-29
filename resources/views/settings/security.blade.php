<x-settings-page current="security" title="Sign-in and security" subtitle="Yours, in every team you belong to.">
    <div class="space-y-6">
        <x-lifna::card :level="2" title="Password" subtitle="Changing your password signs you out of Pilot in every other browser." id="change-password" class="scroll-mt-20">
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
                            Turned on {{ $user->two_factor_confirmed_at->diffForHumans() }}
                        </p>
                    </div>

                    {{-- Each has its own form, so making new codes and turning two-factor off can't be mixed up. Both ask for the password. --}}
                    @php($removing = $twoFactorErrors->any() && old('_method') === 'DELETE')
                    <div class="divide-y divide-line overflow-hidden rounded-control border border-line">
                        <x-lifna::disclosure id="recovery-codes" title="Recovery codes" :framed="false" :open="$twoFactorErrors->any() && ! $removing" :summary="$recoveryCodesLeft.' recovery '.str('code')->plural($recoveryCodesLeft).' left'">
                            <form method="POST" action="{{ route('settings.two-factor.recovery-codes.regenerate') }}" class="space-y-3 p-4 sm:p-5">
                                @csrf
                                <p class="text-sm text-fg-muted">New codes replace the ones you have now, which stop working.</p>
                                <div>
                                    <x-lifna::label for="codes_current_password">Current password</x-lifna::label>
                                    <x-lifna::input id="codes_current_password" name="current_password" type="password" required autocomplete="current-password" :invalid="! $removing && $twoFactorErrors->has('current_password')" />
                                    <x-lifna::field-error :messages="$removing ? [] : $twoFactorErrors->get('current_password')" />
                                </div>
                                <x-lifna::button variant="secondary" icon="lucide:refresh-cw">New recovery codes</x-lifna::button>
                            </form>
                        </x-lifna::disclosure>
                        <x-lifna::disclosure id="remove-two-factor" :title="$requiredBy ? 'Move to a new phone' : 'Turn off two-factor'" :framed="false" :open="$removing">
                            <form method="POST" action="{{ route('settings.two-factor.destroy') }}" class="space-y-3 p-4 sm:p-5">
                                @csrf
                                @method('DELETE')
                                <p class="text-sm text-fg-muted">{{ $requiredBy ? 'Pilot forgets this phone, then asks you to set up the new one.' : 'You\'ll sign in with your password or GitHub alone, and your recovery codes stop working.' }}</p>
                                <div>
                                    <x-lifna::label for="two_factor_current_password">Current password</x-lifna::label>
                                    <x-lifna::input id="two_factor_current_password" name="current_password" type="password" required autocomplete="current-password" :invalid="$removing && $twoFactorErrors->has('current_password')" />
                                    <x-lifna::field-error :messages="$removing ? $twoFactorErrors->get('current_password') : []" />
                                </div>
                                @if ($requiredBy)
                                    <x-lifna::button variant="secondary" icon="lucide:smartphone">Move to a new phone</x-lifna::button>
                                @else
                                    <x-lifna::button variant="danger" icon="lucide:shield-off">Turn off</x-lifna::button>
                                @endif
                            </form>
                        </x-lifna::disclosure>
                    </div>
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

        @if (\App\Http\Controllers\GitHubSignInController::enabled())
            <x-lifna::card :level="2" title="Other ways to sign in" data-sign-in-methods>
                <div class="flex flex-wrap items-center gap-3">
                    <x-lifna::brand-logo brand="github" />
                    <div class="min-w-0 flex-[1_1_12rem] text-sm">
                        <p class="font-medium text-fg">GitHub</p>
                        <p class="text-fg-muted">{{ $user->hasLinkedGitHub() ? "You can sign in as {$user->github_username}." : 'Link your GitHub account to sign in with it.' }}</p>
                    </div>
                    <x-lifna::button size="sm" variant="secondary" :href="route('settings.account').'#github'">{{ $user->hasLinkedGitHub() ? 'Manage' : 'Link account' }}</x-lifna::button>
                </div>
            </x-lifna::card>
        @endif
    </div>
</x-settings-page>
