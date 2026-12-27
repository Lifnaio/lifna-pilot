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
    </div>
</x-settings-page>
