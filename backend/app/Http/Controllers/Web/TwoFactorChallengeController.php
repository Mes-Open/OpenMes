<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactorVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class TwoFactorChallengeController extends Controller
{
    public function __construct(private readonly TwoFactorVerifier $verifier) {}

    /**
     * Show the 2FA challenge form.
     */
    public function show(Request $request)
    {
        if (! $request->session()->has('2fa_user_id')) {
            return redirect()->route('login');
        }

        return Inertia::render('auth/TwoFactorChallenge');
    }

    /**
     * Verify the 2FA code and complete login.
     */
    public function verify(Request $request)
    {
        $request->validate([
            'code' => 'nullable|string',
            'recovery_code' => 'nullable|string',
        ]);

        $userId = $request->session()->get('2fa_user_id');
        $remember = $request->session()->get('2fa_remember', false);

        if (! $userId) {
            return redirect()->route('login');
        }

        $user = User::find($userId);
        if (! $user || ! $user->two_factor_enabled) {
            $request->session()->forget(['2fa_user_id', '2fa_remember']);

            return redirect()->route('login');
        }

        if ($seconds = $this->verifier->lockedFor($user)) {
            return back()->withErrors([
                'code' => __('Too many attempts. Please wait :seconds seconds.', ['seconds' => $seconds]),
            ]);
        }

        if ($request->filled('code')) {
            return $this->verifier->verifyCode($user, $request->input('code'))
                ? $this->completeLogin($request, $user, $remember)
                : back()->withErrors(['code' => __('Invalid authentication code.')]);
        }

        if ($request->filled('recovery_code')) {
            return $this->verifier->useRecoveryCode($user, $request->input('recovery_code'))
                ? $this->completeLogin($request, $user, $remember)
                : back()->withErrors(['recovery_code' => __('Invalid recovery code.')]);
        }

        return back()->withErrors(['code' => __('Please enter an authentication code or recovery code.')]);
    }

    /**
     * Complete login after 2FA verification.
     */
    protected function completeLogin(Request $request, User $user, bool $remember)
    {
        $request->session()->forget(['2fa_user_id', '2fa_remember']);

        Auth::login($user, $remember);
        $request->session()->regenerate();
        $user->update(['last_login_at' => now()]);

        if ($user->force_password_change) {
            return redirect()->route('change-password')
                ->with('error', __('You must change your password before continuing.'));
        }

        // Redirect based on role (same logic as AuthController), back to the
        // page that asked for the login when there was one.
        if ($user->hasRole('Admin')) {
            if (OnboardingController::shouldShowWizard()) {
                return redirect()->route('onboarding.index');
            }

            return redirect()->intended(route('admin.dashboard'));
        }

        if ($user->hasRole('Supervisor')) {
            return redirect()->intended(route('supervisor.dashboard'));
        }

        if ($user->account_type === 'workstation' && $user->workstation_id) {
            $lineId = $user->workstation?->line_id;
            if ($lineId) {
                return redirect()->intended(route('operator.queue', ['line' => $lineId]));
            }
        }

        return redirect()->intended(route('operator.select-line'));
    }
}
