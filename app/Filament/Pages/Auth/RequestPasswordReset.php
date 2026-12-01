<?php

namespace App\Filament\Pages\Auth;

use App\Support\Security\AuthSecurity;
use App\Support\Security\IpGuard;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Filament's reset request with one answer for everyone: unknown, throttled, blocked and failed requests look like
 * delivered ones, so the page cannot be used to probe accounts or to flood a mailbox.
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    public function request(): void
    {
        $ip = IpGuard::normalize(request()->ip());

        if (IpGuard::isBlocked($ip) || ! AuthSecurity::allowResetRequest((string) ($this->data['email'] ?? ''), $ip)) {
            $this->getSentNotification(Password::RESET_LINK_SENT)->send();
            $this->form->fill();

            return;
        }

        // The signed link must point at this application, not at whatever Host header the request carried.
        if (config('auth_security.reset_url_from_app_url') && filled(config('app.url'))) {
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme(parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https');
        }

        try {
            parent::request();
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            // A mail transport failure must not show for existing accounts only.
            report($e);
            $this->getSentNotification(Password::RESET_LINK_SENT)->send();
        }
    }

    protected function getFailureNotification(string $status): ?Notification
    {
        return $this->getSentNotification(Password::RESET_LINK_SENT);
    }
}
