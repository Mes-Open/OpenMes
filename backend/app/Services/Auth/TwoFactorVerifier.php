<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;

/**
 * The second sign-in step, the same for every way in: the web challenge page
 * and the API login both ask this, so an account that turned two-factor
 * authentication on is never signed in by its password alone.
 *
 * Attempts are counted per account across both ways in — five wrong codes a
 * minute, then a wait — so switching from the browser to the API buys nothing.
 */
final class TwoFactorVerifier
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    /** Seconds the account still has to wait, or 0 when it may try. */
    public function lockedFor(User $user): int
    {
        return RateLimiter::tooManyAttempts($this->key($user), self::MAX_ATTEMPTS)
            ? RateLimiter::availableIn($this->key($user))
            : 0;
    }

    /** A code from the authenticator app (one step of clock drift allowed). */
    public function verifyCode(User $user, string $code): bool
    {
        $secret = $this->secret($user);
        $valid = $secret !== null && (new Google2FA)->verifyKey($secret, trim($code), 1);

        $this->count($user, $valid);

        return $valid;
    }

    /** A recovery code; each one works once and is then used up. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $codes = $this->recoveryCodes($user);

        foreach ($codes as $index => $hashed) {
            if (Hash::check(trim($code), $hashed)) {
                unset($codes[$index]);
                $user->update(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($codes)))]);
                $this->count($user, true);

                return true;
            }
        }

        $this->count($user, false);

        return false;
    }

    private function count(User $user, bool $valid): void
    {
        $valid
            ? RateLimiter::clear($this->key($user))
            : RateLimiter::hit($this->key($user), self::DECAY_SECONDS);
    }

    private function key(User $user): string
    {
        return '2fa-challenge:'.$user->getKey();
    }

    private function secret(User $user): ?string
    {
        try {
            return $user->two_factor_secret ? Crypt::decryptString($user->two_factor_secret) : null;
        } catch (\Throwable) {
            return null; // unreadable (key rotated): no code can match
        }
    }

    /** @return array<int, string> */
    private function recoveryCodes(User $user): array
    {
        try {
            $codes = $user->two_factor_recovery_codes
                ? json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true)
                : [];
        } catch (\Throwable) {
            return [];
        }

        return is_array($codes) ? $codes : [];
    }
}
