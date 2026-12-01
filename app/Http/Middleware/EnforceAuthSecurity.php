<?php

namespace App\Http\Middleware;

use App\Support\Security\AuthSecurity;
use App\Support\Security\IpGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies IP blocks and reset-request limits to the authentication routes only; the public website never passes through
 * here. Password sign-ins on Livewire (Filament) have no named route and are guarded in SecureUserProvider instead.
 */
class EnforceAuthSecurity
{
    private const ROUTES = ['login', 'login.store', 'two-factor.*', 'password.*', 'register', 'register.store', 'filament.*.auth.*'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(self::ROUTES)) {
            return $next($request);
        }

        $ip = IpGuard::normalize($request->ip());

        if (IpGuard::isBlocked($ip)) {
            abort(429);
        }

        // Same answer as a delivered request, so the limit cannot be used to find out which addresses have accounts.
        if ($request->routeIs('password.email') && ! AuthSecurity::allowResetRequest((string) $request->input('email'), $ip)) {
            return back()->with('status', __('passwords.sent'));
        }

        return $next($request);
    }
}
