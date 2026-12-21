<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Middleware\EnsureNotBlocked;
use App\Http\Responses\FailedPasswordResetLinkResponse;
use App\Models\User;
use App\Services\Accounts\AccountAudit;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\EmailVerificationNotificationSentResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\PasswordUpdateResponse;
use Laravel\Fortify\Contracts\ProfileInformationUpdatedResponse;
use Laravel\Fortify\Contracts\RecoveryCodesGeneratedResponse;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse;
use Laravel\Fortify\Contracts\TwoFactorDisabledResponse;
use Laravel\Fortify\Contracts\TwoFactorEnabledResponse;
use Laravel\Fortify\Contracts\VerifyEmailResponse;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, FailedPasswordResetLinkResponse::class);

        // Fortify flashes a status code such as "password-updated"; the account page shows plain words instead.
        $this->app->instance(ProfileInformationUpdatedResponse::class, new class implements ProfileInformationUpdatedResponse
        {
            public function toResponse($request)
            {
                return $request->wantsJson()
                    ? response()->noContent()
                    : redirect()->route('settings.account')->with('status', 'Saved your profile.');
            }
        });

        // Fortify's own two-factor routes still answer, for API clients; in a browser they land on the same pages as
        // the account screens (TwoFactorController), with plain words instead of codes such as "two-factor-enabled".
        $twoFactor = [
            TwoFactorEnabledResponse::class => ['settings.two-factor.setup', null, false],
            TwoFactorConfirmedResponse::class => ['settings.two-factor.recovery-codes', 'Two-factor authentication is on.', true],
            TwoFactorDisabledResponse::class => ['settings.security', 'Two-factor authentication is off.', false],
            RecoveryCodesGeneratedResponse::class => ['settings.two-factor.recovery-codes', 'New recovery codes made. The old ones no longer work.', true],
        ];

        foreach ($twoFactor as $contract => [$route, $message, $showCodes]) {
            $this->app->instance($contract, new class($route, $message, $showCodes) implements RecoveryCodesGeneratedResponse, TwoFactorConfirmedResponse, TwoFactorDisabledResponse, TwoFactorEnabledResponse
            {
                public function __construct(private readonly string $route, private readonly ?string $message, private readonly bool $showCodes) {}

                public function toResponse($request)
                {
                    return $request->wantsJson()
                        ? response()->noContent()
                        : redirect()->route($this->route)->with(array_filter(['status' => $this->message, 'two_factor_show_recovery_codes' => $this->showCodes]));
                }
            });
        }

        $this->app->instance(EmailVerificationNotificationSentResponse::class, new class implements EmailVerificationNotificationSentResponse
        {
            public function toResponse($request)
            {
                return $request->wantsJson()
                    ? response()->noContent(202)
                    : back()->with('status', "We've sent a new link to {$request->user()->email}. It can take a minute to arrive.");
            }
        });

        $this->app->instance(VerifyEmailResponse::class, new class implements VerifyEmailResponse
        {
            public function toResponse($request)
            {
                return $request->wantsJson()
                    ? response()->noContent()
                    : redirect()->route('settings.account')->with('status', 'Your email address is confirmed.');
            }
        });

        $this->app->instance(PasswordUpdateResponse::class, new class implements PasswordUpdateResponse
        {
            public function toResponse($request)
            {
                return $request->wantsJson()
                    ? response()->noContent()
                    : redirect()->route('settings.security')->with('status', 'Changed your password. Any other browsers signed in to Pilot have been signed out.');
            }
        });
    }

    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);

        // Fortify's own check plus a refusal for blocked accounts, given only once the password is right so it can't be used to probe emails.
        Fortify::authenticateUsing(function (Request $request) {
            $user = User::where(Fortify::username(), $request->string(Fortify::username())->toString())->first();

            if (! $user || ! Hash::check($request->string('password')->toString(), $user->password)) {
                return null;
            }

            if ($user->isBlocked()) {
                throw ValidationException::withMessages([Fortify::username() => EnsureNotBlocked::MESSAGE]);
            }

            return $user;
        });
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);

        Fortify::loginView(fn () => view('auth.login'));
        Fortify::registerView(fn () => view('auth.register'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', ['request' => $request]));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::verifyEmailView(fn () => view('auth.verify-email'));

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(app(LoginRateLimiter::class)->throttleKeyFor($request));
        });

        // Keyed by the account being challenged, so guessing six-digit codes is slow from any number of addresses.
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by('two-factor:'.$request->session()->get('login.id')));

        Event::listen(TwoFactorAuthenticationConfirmed::class, fn ($event) => app(AccountAudit::class)->record($event->user, 'account.two_factor_enabled'));
        Event::listen(TwoFactorAuthenticationDisabled::class, fn ($event) => app(AccountAudit::class)->record($event->user, 'account.two_factor_disabled'));
        Event::listen(RecoveryCodesGenerated::class, fn ($event) => app(AccountAudit::class)->record($event->user, 'account.two_factor_recovery_codes_regenerated'));
    }
}
