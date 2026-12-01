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

/** To administrators with security.receive-notifications. Never contains credentials, tokens or session data. */
class AdminSecurityAlertMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SendsOnce, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    /** @param  array<string, mixed>  $details */
    public function __construct(public string $severity, public array $details, public string $onceKey)
    {
        $this->locale(config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('security.mail.admin.subject', ['severity' => __("security.severity.{$this->severity}"), 'account' => $this->details['name']]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.security.admin-alert');
    }
}
