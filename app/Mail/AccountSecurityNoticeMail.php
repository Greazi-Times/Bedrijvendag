<?php

namespace App\Mail;

use App\Mail\Concerns\SendsOnce;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * To the account owner: failed sign-ins, a manual block or its removal. Carries no password, token or link that signs
 * anyone in; the reset link only points at the public request page.
 */
class AccountSecurityNoticeMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SendsOnce, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    /** @param  array<string, mixed>  $details  scalar values only, see resources/views/emails/security/user-notice.blade.php */
    public function __construct(public string $kind, public string $name, public array $details, public string $onceKey)
    {
        $this->locale(config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __("security.mail.user.{$this->kind}.subject"));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.security.user-notice');
    }
}
