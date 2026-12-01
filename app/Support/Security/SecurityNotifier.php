<?php

namespace App\Support\Security;

use App\Mail\AccountSecurityNoticeMail;
use App\Mail\AdminSecurityAlertMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Builds and queues the security emails. A failure to queue one is logged and never breaks the sign-in. */
final class SecurityNotifier
{
    /** @param  array<string, mixed>  $context  attempts, at, ip, until, severity, ip_blocked, targeted_accounts */
    public static function toUser(User $user, array $context): void
    {
        $details = self::details($context) + ['locked' => $context['until'] !== null, 'ip_blocked' => $context['ip_blocked']];
        $key = "user:{$user->id}:{$context['attempts']}:{$context['at']->getTimestamp()}";

        self::queue($user->email, new AccountSecurityNoticeMail('failed', $user->name, $details, $key), 'user', $context['severity'], $user);
    }

    /** @param  array<string, mixed>  $context */
    public static function toAdministrators(User $account, array $context): void
    {
        $recipients = self::administrators();
        $details = self::details($context) + [
            'name' => $account->name, 'email' => $account->email,
            'activity' => self::activity($account),
            'ip_blocked' => $context['ip_blocked'], 'targeted_accounts' => $context['targeted_accounts'],
        ];
        $key = "admin:{$account->id}:{$context['attempts']}:{$context['at']->getTimestamp()}";

        foreach ($recipients as $recipient) {
            self::queue($recipient->email, new AdminSecurityAlertMail($context['severity']->value, $details, "{$key}:{$recipient->id}"), 'administrators', $context['severity'], $account, false);
        }

        if ($recipients->isNotEmpty()) {
            Audit::log('security.notification.sent', 'Security alert sent to administrators', $account, ['audience' => 'administrators', 'severity' => $context['severity']->value, 'attempts' => $context['attempts'], 'recipients' => $recipients->count()], $context['severity']->audit());
        }
    }

    /** Account owner told about an administrator's block or unblock. */
    public static function accountBlockChanged(User $user, string $kind, ?\DateTimeInterface $until = null): void
    {
        $details = ['until' => $until?->format('Y-m-d H:i'), 'timezone' => config('audit.display_timezone')];

        self::queue($user->email, new AccountSecurityNoticeMail($kind, $user->name, $details, "{$kind}:{$user->id}:".now()->getTimestamp()), 'user', Severity::Informational, $user);
    }

    /** Active users that hold the permission (Super Admins hold every permission). @return \Illuminate\Support\Collection<int, User> */
    public static function administrators(): \Illuminate\Support\Collection
    {
        return User::query()
            ->whereDoesntHave('manualBlocks', fn ($q) => $q->active())
            ->get()
            ->filter(fn (User $user) => $user->can('security.receive-notifications'))
            ->values();
    }

    /** @return array<string, mixed> */
    private static function details(array $context): array
    {
        return [
            'attempts' => $context['attempts'],
            'at' => $context['at']->timezone(config('audit.display_timezone'))->format('Y-m-d H:i:s'),
            'timezone' => config('audit.display_timezone'),
            'ip' => $context['ip'],
            'until' => $context['until']?->timezone(config('audit.display_timezone'))->format('Y-m-d H:i:s'),
            'minutes' => $context['until'] ? (int) round($context['at']->diffInMinutes($context['until'], true)) : 0,
            'severity' => $context['severity']->value,
        ];
    }

    /** The latest sign-in related audit lines for an account: event, time and address, no request data. @return list<array<string, string>> */
    private static function activity(User $account): array
    {
        return AuditLog::query()
            ->where('subject_type', $account->getMorphClass())->where('subject_id', $account->id)
            ->whereIn('log_name', ['auth', 'security'])->latest('id')->limit(6)->get()
            ->map(fn (AuditLog $log) => ['event' => $log->event, 'at' => $log->created_at->timezone(config('audit.display_timezone'))->format('Y-m-d H:i'), 'ip' => (string) $log->ip_address])
            ->all();
    }

    private static function queue(string $to, $mail, string $audience, Severity $severity, User $subject, bool $audit = true): void
    {
        try {
            Mail::to($to)->queue($mail);

            if ($audit) {
                Audit::log('security.notification.sent', "Security notice sent to the account owner of {$subject->name}", $subject, ['audience' => $audience, 'severity' => $severity->value, 'kind' => $mail->kind], $severity->audit());
            }
        } catch (Throwable $e) {
            Log::error('Could not queue a security notification.', ['mail' => $mail::class, 'error' => \App\Support\LogRedactor::scrub($e->getMessage())]);
        }
    }
}
