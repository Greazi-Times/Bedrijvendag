<?php

namespace App\Support\Security;

use App\Models\IpBlock;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * IP addresses on the sign-in routes: normalising, the independent per-IP failure counter (cache, expires with the
 * window) and the persistent blocks in ip_blocks. A block only stops authentication, never the public website.
 */
final class IpGuard
{
    /** Canonical text form: IPv4-mapped IPv6 becomes IPv4, IPv6 is compressed and lower case. Null when invalid. */
    public static function normalize(?string $ip): ?string
    {
        if ($ip === null || ($packed = @inet_pton(trim($ip))) === false) {
            return null;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed) ?: null;
    }

    public static function isProtected(string $ip): bool
    {
        return IpUtils::checkIp($ip, config('auth_security.ip.protected_ranges'));
    }

    public static function isBlocked(?string $ip): bool
    {
        return $ip !== null && IpBlock::query()->active()->where('ip', $ip)->exists();
    }

    /**
     * Count one failed attempt from $ip, whether or not the account exists, and block the address when it fails too
     * often or targets too many different accounts. The hash keeps the submitted addresses out of the cache.
     */
    public static function track(string $ip, ?string $email): void
    {
        $key = "auth-sec:ip:{$ip}";
        $window = (int) config('auth_security.ip.window_minutes');
        $max = config('auth_security.ip');

        try {
            $stats = self::locked($key, function () use ($key, $email, $window): array {
                $data = Cache::get($key) ?? ['attempts' => 0, 'accounts' => [], 'first' => now()->getTimestamp()];
                $data['attempts']++;

                if (filled($email) && count($data['accounts']) < 200) {
                    $data['accounts'][self::emailHash($email)] = 1;
                }

                Cache::put($key, $data, now()->addMinutes($window));

                return $data;
            });
        } catch (LockTimeoutException) {
            return;
        }

        if ($stats['attempts'] >= $max['max_failed_attempts'] || count($stats['accounts']) >= $max['max_distinct_accounts']) {
            self::block($ip, 'automatic', Severity::High, 'Many failed sign-ins or many different accounts targeted from this address', now()->addMinutes($max['auto_block_minutes']));
        }
    }

    /** @return array{attempts: int, accounts: int} */
    public static function stats(string $ip): array
    {
        $data = Cache::get("auth-sec:ip:{$ip}") ?? [];

        return ['attempts' => $data['attempts'] ?? 0, 'accounts' => count($data['accounts'] ?? [])];
    }

    /**
     * Block one address. Returns null for an invalid or protected address. A null expiry is permanent; an active
     * permanent block is never shortened. $activated tells the caller whether this call made the block active.
     *
     * @return array{block: IpBlock, activated: bool}|null
     */
    public static function block(string $ip, string $source, Severity $severity, string $reason, ?CarbonInterface $until, ?User $actor = null): ?array
    {
        $ip = self::normalize($ip);

        if ($ip === null || self::isProtected($ip)) {
            return null;
        }

        $stats = self::stats($ip);
        $row = self::firstOrCreateRow($ip, $source, $severity, $reason, $stats);
        $wasActive = ! $row->wasRecentlyCreated && $row->isActive();
        $permanent = $wasActive && $row->expires_at === null;

        $row->forceFill([
            'severity' => $severity->value,
            'source' => $wasActive ? $row->source : $source,
            'reason' => $wasActive ? $row->reason : $reason,
            'failed_attempts' => max($row->failed_attempts, $stats['attempts']),
            'targeted_accounts' => max($row->targeted_accounts, $stats['accounts']),
            'first_detected_at' => $row->first_detected_at ?? now(),
            'last_detected_at' => now(),
            'expires_at' => $permanent ? null : $until,
            'blocked_by' => $wasActive ? $row->blocked_by : $actor?->id,
            'unblocked_by' => null, 'unblocked_at' => null, 'unblock_reason' => null,
        ])->save();

        if (! $wasActive) {
            Audit::log('security.ip.blocked', "IP address {$ip} blocked from signing in", properties: [
                'blocked_ip' => $ip, 'source' => $source, 'until' => $until?->toIso8601String(), 'severity' => $severity->value,
                'failed_attempts' => $row->failed_attempts, 'targeted_accounts' => $row->targeted_accounts,
            ], severity: $severity->audit(), causer: $actor, label: $ip);
        }

        return ['block' => $row, 'activated' => ! $wasActive];
    }

    public static function unblock(IpBlock $block, User $actor, ?string $reason): void
    {
        $block->forceFill(['unblocked_by' => $actor->id, 'unblocked_at' => now(), 'unblock_reason' => $reason])->save();

        Audit::log('security.ip.unblocked', "IP address {$block->ip} unblocked", properties: ['blocked_ip' => $block->ip, 'reason' => $reason], severity: 'high', causer: $actor, label: $block->ip);
    }

    public static function emailHash(string $email): string
    {
        return substr(hash_hmac('sha256', mb_strtolower(trim($email)), (string) config('app.key')), 0, 32);
    }

    private static function firstOrCreateRow(string $ip, string $source, Severity $severity, string $reason, array $stats): IpBlock
    {
        $attributes = ['version' => str_contains($ip, ':') ? 6 : 4, 'severity' => $severity->value, 'source' => $source, 'reason' => $reason, 'failed_attempts' => $stats['attempts'], 'targeted_accounts' => $stats['accounts']];

        try {
            return IpBlock::query()->firstOrCreate(['ip' => $ip], $attributes);
        } catch (UniqueConstraintViolationException) {
            return IpBlock::query()->where('ip', $ip)->firstOrFail();
        }
    }

    /** Runs $callback while holding a short cache lock, so concurrent requests cannot lose an increment. */
    private static function locked(string $key, \Closure $callback): mixed
    {
        /** @var Lock $lock */
        $lock = Cache::lock("{$key}:lock", 5);

        return $lock->block(3, $callback);
    }
}
