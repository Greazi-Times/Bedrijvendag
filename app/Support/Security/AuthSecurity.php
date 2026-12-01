<?php

namespace App\Support\Security;

use App\Models\AccountLoginState;
use App\Models\IpBlock;
use App\Models\ManualAccountBlock;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Failed-password counting and progressive lockout for existing accounts. The state lives in account_login_states and
 * is only changed while holding a row lock, so simultaneous requests are counted one by one. Every sign-in route ends
 * up here through the Failed event, and the lock itself is enforced in SecureUserProvider.
 */
final class AuthSecurity
{
    /** @return array<int, int> failed attempt => lockout minutes, ascending */
    public static function steps(): array
    {
        $steps = [];

        foreach (explode(',', (string) config('auth_security.lockout_steps')) as $pair) {
            [$attempt, $minutes] = array_pad(explode(':', trim($pair)), 2, null);

            if (is_numeric($attempt) && is_numeric($minutes)) {
                $steps[(int) $attempt] = min((int) $minutes, (int) config('auth_security.max_lockout_minutes'));
            }
        }

        ksort($steps);

        return $steps;
    }

    public static function lockoutMinutes(int $attempts): int
    {
        $minutes = 0;

        foreach (self::steps() as $attempt => $value) {
            if ($attempts >= $attempt) {
                $minutes = $value;
            }
        }

        return $minutes;
    }

    /** @return list<int> */
    public static function thresholds(string $setting): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) config("auth_security.{$setting}"))), fn (int $n) => $n > 0));
    }

    public static function isLocked(User $user): bool
    {
        return AccountLoginState::query()->where('user_id', $user->id)->where('locked_until', '>', now())->exists();
    }

    public static function activeBlock(User $user): ?ManualAccountBlock
    {
        return ManualAccountBlock::query()->active()->where('user_id', $user->id)->latest('id')->first();
    }

    /**
     * One failed password for $user (null when the address is unknown). Attempts during an active lockout change
     * nothing. $ip is the address of the request, already normalised.
     */
    public static function recordFailure(?User $user, ?string $email, ?string $ip): void
    {
        if ($ip !== null) {
            IpGuard::track($ip, $email);
        }

        if (! $user) {
            return;
        }

        $outcome = DB::transaction(fn () => self::count($user, $ip));

        if ($outcome === null) {
            return;
        }

        ['attempts' => $attempts, 'minutes' => $minutes, 'until' => $until, 'expired' => $expired, 'user_notice' => $notifyUser, 'admin_notice' => $notifyAdmin, 'at' => $at] = $outcome;

        if ($expired) {
            Audit::log('security.lockout.expired', "Automatic lockout of {$user->name} ended", $user, ['expired_at' => $expired->toIso8601String()], 'info');
        }

        if ($minutes > 0) {
            Audit::log('security.lockout.activated', "{$user->name} locked for {$minutes} minutes after {$attempts} failed attempts", $user, ['attempts' => $attempts, 'minutes' => $minutes, 'until' => $until->toIso8601String()], Severity::forAttempts($attempts)->audit(), 'denied');
        }

        $ipBlocked = false;
        $ipBlock = null;

        if ($ip !== null && $attempts >= (int) config('auth_security.ip.permanent_block_at_attempt')) {
            $ipBlock = IpGuard::block($ip, 'automatic', Severity::Critical, "{$attempts} consecutive failed attempts on one account", null);
            $ipBlocked = $ipBlock !== null;
        }

        $context = ['attempts' => $attempts, 'at' => $at, 'ip' => $ip, 'until' => $until, 'severity' => Severity::forAttempts($attempts), 'ip_blocked' => $ipBlocked, 'targeted_accounts' => $ip ? IpGuard::stats($ip)['accounts'] : 0];

        if ($notifyUser) {
            SecurityNotifier::toUser($user, $context);
        }

        if ($notifyAdmin) {
            SecurityNotifier::toAdministrators($user, $context);
        }
    }

    /** The locked part of recordFailure. Returns null when nothing was counted. */
    private static function count(User $user, ?string $ip): ?array
    {
        DB::table('account_login_states')->insertOrIgnore(['user_id' => $user->id, 'failed_attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $state = AccountLoginState::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();

        if ($state->isLocked()) {
            return null;
        }

        $now = now();
        $expired = $state->locked_until && ! $state->lock_expiry_logged_at ? $state->locked_until : null;

        // The history has expired: this is the first failure of a new sequence.
        if ($state->expires_at && $state->expires_at->isPast()) {
            $state->forceFill(['failed_attempts' => 0, 'first_failed_at' => null, 'locked_until' => null, 'recent_ips' => null, 'user_notified_at' => null, 'admin_notified_at' => null]);
        }

        $attempts = $state->failed_attempts + 1;
        $minutes = self::lockoutMinutes($attempts);
        $until = $minutes > 0 ? $now->copy()->addMinutes($minutes) : null;

        $userNotice = self::due($attempts, self::thresholds('user_notify_at'), $state->user_notified_at, (int) config('auth_security.user_notify_cooldown_minutes'));
        $adminNotice = self::due($attempts, self::thresholds('admin_notify_at'), $state->admin_notified_at, (int) config('auth_security.admin_notify_cooldown_minutes'));

        $recent = collect($state->recent_ips ?? [])->reject(fn (array $entry) => $entry['ip'] === $ip)->push(['ip' => $ip, 'at' => $now->toIso8601String()])->filter(fn (array $entry) => $entry['ip'])->take(-5)->values()->all();

        $state->forceFill([
            'failed_attempts' => $attempts,
            'first_failed_at' => $state->first_failed_at ?? $now,
            'last_failed_at' => $now,
            'locked_until' => $until,
            'lock_expiry_logged_at' => $until ? null : $state->lock_expiry_logged_at,
            'recent_ips' => $recent,
            'user_notified_at' => $userNotice ? $now : $state->user_notified_at,
            'admin_notified_at' => $adminNotice ? $now : $state->admin_notified_at,
            // History is kept for the inactivity period, and never shorter than a lockout.
            'expires_at' => collect([$now->copy()->addHours((int) config('auth_security.history_ttl_hours')), $until])->filter()->max(),
        ])->save();

        return ['attempts' => $attempts, 'minutes' => $minutes, 'until' => $until, 'expired' => $expired, 'user_notice' => $userNotice, 'admin_notice' => $adminNotice, 'at' => $now];
    }

    /** A threshold sends once per sequence (attempts only ever go up by one under the row lock); beyond the last one, once per cooldown. */
    private static function due(int $attempts, array $thresholds, $lastNotified, int $cooldownMinutes): bool
    {
        if (in_array($attempts, $thresholds, true)) {
            return true;
        }

        return $thresholds !== [] && $attempts > max($thresholds) && (! $lastNotified || $lastNotified->copy()->addMinutes($cooldownMinutes)->isPast());
    }

    /** Forget the failed attempts and lockout of an account. Manual blocks and IP blocks are never touched. */
    public static function clear(User $user, string $reason, ?User $actor = null): bool
    {
        $state = AccountLoginState::query()->where('user_id', $user->id)->first();

        if (! $state) {
            return false;
        }

        $state->delete();

        if ($reason !== 'login') {
            Audit::log('security.lockout.cleared', "Failed attempts and lockout of {$user->name} cleared", $user, ['reason' => $reason], $actor ? 'high' : 'info', causer: $actor);
        }

        return true;
    }

    /** Ends an automatic lockout but keeps the failed attempt counter, so the next wrong password locks for longer. */
    public static function unlock(User $user, User $actor): void
    {
        AccountLoginState::query()->where('user_id', $user->id)->update(['locked_until' => null, 'lock_expiry_logged_at' => now()]);

        Audit::log('security.lockout.unlocked', "Automatic lockout of {$user->name} removed", $user, severity: 'high', causer: $actor);
    }

    /** Scheduled: logs lockouts that ended, and removes expired temporary state and old records. @return array<string, int> */
    public static function prune(): array
    {
        $ended = AccountLoginState::query()->with('user')->where('locked_until', '<=', now())->whereNull('lock_expiry_logged_at')->get();

        foreach ($ended as $state) {
            $state->forceFill(['lock_expiry_logged_at' => now()])->save();

            if ($state->user) {
                Audit::log('security.lockout.expired', "Automatic lockout of {$state->user->name} ended", $state->user, ['expired_at' => $state->locked_until->toIso8601String()], 'info');
            }
        }

        return [
            'lockouts ended' => $ended->count(),
            'attempt histories expired' => AccountLoginState::query()->where('expires_at', '<=', now())->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<=', now()))->delete(),
            'manual blocks removed' => ManualAccountBlock::query()->whereNotNull('unblocked_at')->where('unblocked_at', '<', now()->subDays((int) config('auth_security.block_history_retention_days')))->delete()
                + ManualAccountBlock::query()->whereNull('unblocked_at')->whereNotNull('expires_at')->where('expires_at', '<', now()->subDays((int) config('auth_security.block_history_retention_days')))->delete(),
            'ip blocks removed' => IpBlock::query()->where(fn ($q) => $q->whereNotNull('unblocked_at')->where('unblocked_at', '<', now()->subDays((int) config('auth_security.ip.history_retention_days')))
                ->orWhere(fn ($q) => $q->whereNull('unblocked_at')->whereNotNull('expires_at')->where('expires_at', '<', now()->subDays((int) config('auth_security.ip.history_retention_days')))))->delete(),
        ];
    }

    /** Password reset request limiter; the caller answers identically whether this passes or not. */
    public static function allowResetRequest(?string $email, ?string $ip): bool
    {
        $config = config('auth_security.reset_requests');
        $keys = ['email:'.IpGuard::emailHash((string) $email) => $config['per_email']];

        if ($ip !== null) {
            $keys["ip:{$ip}"] = $config['per_ip'];
        }

        $allowed = true;

        foreach ($keys as $key => $max) {
            $allowed = RateLimiter::attempt("auth-sec:reset:{$key}", $max, fn () => true, 3600) !== false && $allowed;
        }

        return $allowed;
    }
}
