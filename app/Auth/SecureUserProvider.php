<?php

namespace App\Auth;

use App\Support\Security\AuthSecurity;
use App\Support\Security\IpGuard;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The one place every password sign-in passes through (Fortify's form, Filament's login, anything that uses the web
 * guard), so lockouts and IP blocks cannot be bypassed through another route. It decides but never counts: counting
 * happens once, from the Failed event, under a row lock.
 */
class SecureUserProvider extends EloquentUserProvider
{
    /** Set on the request when a lockout or IP block rejected the attempt, so it is not counted as a wrong password. */
    public const REJECTED = 'auth_security.rejected';

    private static ?string $dummyHash = null;

    /** A blocked account has no session, so existing sessions end at once. */
    public function retrieveById($identifier)
    {
        return $this->unlessBlocked(parent::retrieveById($identifier));
    }

    /** And its remember-me cookie stops working. */
    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        return $this->unlessBlocked(parent::retrieveByToken($identifier, $token));
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        $user = parent::retrieveByCredentials($credentials);

        // Unknown accounts cost as much time as known ones.
        if (! $user && isset($credentials['password']) && is_string($credentials['password'])) {
            Hash::check($credentials['password'], self::$dummyHash ??= Hash::make('dummy-password'));
        }

        return $user;
    }

    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        // Always hash, so a locked account answers as slowly as any other.
        $valid = parent::validateCredentials($user, $credentials);

        if (IpGuard::isBlocked(IpGuard::normalize(request()->ip())) || AuthSecurity::isLocked($user)) {
            request()->attributes->set(self::REJECTED, true);

            return false;
        }

        // Only someone who knows the password learns that the account is blocked.
        if ($valid && AuthSecurity::activeBlock($user)) {
            $message = __('security.account_blocked');

            throw ValidationException::withMessages(['email' => $message, 'data.email' => $message]);
        }

        return $valid;
    }

    private function unlessBlocked(?Authenticatable $user): ?Authenticatable
    {
        return $user && AuthSecurity::activeBlock($user) ? null : $user;
    }
}
