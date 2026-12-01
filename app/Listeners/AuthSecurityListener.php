<?php

namespace App\Listeners;

use App\Auth\SecureUserProvider;
use App\Models\AccountLoginState;
use App\Models\User;
use App\Support\Security\AuthSecurity;
use App\Support\Security\IpGuard;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

/** Connects Laravel's authentication events to the lockout state. Passwords in the event are never read. */
class AuthSecurityListener
{
    public function failed(Failed $event): void
    {
        $request = request();

        // Attempts refused by an active lockout or IP block are not wrong passwords: no counting, no extension.
        if ($request->attributes->get(SecureUserProvider::REJECTED)) {
            return;
        }

        $email = $event->credentials['email'] ?? $event->credentials[Fortify::username()] ?? null;

        AuthSecurity::recordFailure($event->user instanceof User ? $event->user : null, is_string($email) ? $email : null, IpGuard::normalize($request->ip()));
    }

    /**
     * Fortify fires Login after its two-factor challenge. The dashboard signs in first and asks for the code
     * afterwards, so accounts with confirmed two-factor are cleared by TwoFactorChallenge instead.
     */
    public function login(Login $event): void
    {
        if ($event->user instanceof User && ! $event->user->hasConfirmedTwoFactor()) {
            AccountLoginState::query()->where('user_id', $event->user->getKey())->delete();
        }
    }

    /** A reset clears automatic lockouts only, ends every other session and remember-me cookie. Manual and IP blocks stay. */
    public function passwordReset(PasswordReset $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        AuthSecurity::clear($event->user, 'password_reset');

        $event->user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $event->user->getKey())->delete();
        }
    }

    /** @return array<class-string, string> */
    public function subscribe(Dispatcher $events): array
    {
        return [Failed::class => 'failed', Login::class => 'login', PasswordReset::class => 'passwordReset'];
    }
}
