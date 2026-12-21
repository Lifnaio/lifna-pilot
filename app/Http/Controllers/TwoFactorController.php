<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureTwoFactorWhenRequired;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;

/**
 * The account screens for two-factor authentication, laid out as Lifna Cloud does them: a setup page, then the
 * recovery codes on a page of their own, shown once. Fortify's actions do the work, so its events still audit.
 */
class TwoFactorController extends Controller
{
    private const SHOW_CODES = 'two_factor_show_recovery_codes';

    public function setup(Request $request, EnableTwoFactorAuthentication $enable): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('settings.security');
        }

        // Only makes a secret when there isn't one waiting, so reloading the page keeps the same QR code.
        $enable($user);

        return view('settings.two-factor-setup', [
            'qrCode' => $user->twoFactorQrCodeSvg(),
            'secret' => trim(chunk_split(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), 4, ' ')),
            'requiredBy' => $user->teamRequiringTwoFactor(),
        ]);
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);

        if ($user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('settings.security');
        }

        try {
            $confirm($user, preg_replace('/\s+/', '', $validated['code']));
        } catch (ValidationException) {
            return back()->withErrors(['code' => 'That code is not valid. Check the time on your phone is set automatically and try the newest code.']);
        }

        return redirect()->route('settings.two-factor.recovery-codes')
            ->with(self::SHOW_CODES, true)
            ->with('status', 'Two-factor authentication is on.');
    }

    public function recoveryCodes(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $request->session()->get(self::SHOW_CODES) || ! $user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('settings.security');
        }

        return view('settings.two-factor-recovery-codes', ['codes' => $user->recoveryCodes()]);
    }

    public function continue(Request $request): RedirectResponse
    {
        return redirect()->to($request->session()->pull(EnsureTwoFactorWhenRequired::RETURN_TO, route('dashboard')));
    }

    public function regenerateRecoveryCodes(Request $request, GenerateNewRecoveryCodes $generate): RedirectResponse
    {
        $user = $request->user();
        $request->validateWithBag('twoFactor', ['current_password' => ['required', 'current_password']]);
        abort_unless($user->hasEnabledTwoFactorAuthentication(), 404);

        $generate($user);

        return redirect()->route('settings.two-factor.recovery-codes')
            ->with(self::SHOW_CODES, true)
            ->with('status', 'New recovery codes made. The old ones no longer work.');
    }

    public function destroy(Request $request, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        $user = $request->user();
        $request->validateWithBag('twoFactor', ['current_password' => ['required', 'current_password']]);

        $disable($user);

        // A team that requires it only lets people swap phones: they go straight to scanning a new code.
        if ($user->teamRequiringTwoFactor()) {
            return redirect()->route('settings.two-factor.setup')
                ->with('status', 'Your old authenticator was removed. Scan the new code to finish.');
        }

        return redirect()->route('settings.security')->with('status', 'Two-factor authentication is off.');
    }
}
