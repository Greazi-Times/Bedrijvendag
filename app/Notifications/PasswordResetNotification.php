<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The branded password reset email, for Fortify and Filament alike. Deliberately not queued: Filament's own
 * notification is, which silently drops the email when no queue worker runs. A transport failure is caught by the
 * caller so the response is the same for every address.
 */
class PasswordResetNotification extends ResetPassword
{
    /** Set by Filament, which builds a signed URL. Fortify's flow builds one from APP_URL. */
    public ?string $url = null;

    protected function resetUrl($notifiable): string
    {
        if ($this->url) {
            return $this->url;
        }

        $path = route('password.reset', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()], false);

        return config('auth_security.reset_url_from_app_url') ? rtrim((string) config('app.url'), '/').$path : url($path);
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('security.mail.reset.subject'))
            ->view('emails.security.password-reset', [
                'url' => $this->resetUrl($notifiable),
                'minutes' => (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
            ]);
    }
}
