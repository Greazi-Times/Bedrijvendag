<?php

namespace App\Support\Security;

use App\Exceptions\PrivilegeDenied;
use App\Models\IpBlock;
use App\Models\ManualAccountBlock;
use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything an administrator can do to sign-in security. Each method checks the permission itself, so a hidden or
 * forged button cannot reach it, and records who did it. Refusals are PrivilegeDenied (403, logged by the handler).
 */
final class SecurityAdmin
{
    public static function unlock(User $actor, User $target): void
    {
        self::authorize($actor, 'security.unlock');
        AuthSecurity::unlock($target, $actor);
    }

    public static function resetAttempts(User $actor, User $target): void
    {
        self::authorize($actor, 'security.reset-attempts');
        AuthSecurity::clear($target, 'administrator', $actor);
    }

    public static function blockAccount(User $actor, User $target, string $reason, ?CarbonInterface $until): ManualAccountBlock
    {
        self::authorize($actor, 'security.block');
        self::deny($actor->is($target), 'You cannot block your own account.');
        self::deny(! Access::canManageUser($actor, $target), 'You cannot block an account that holds more access than you.');
        self::deny($until !== null && $until->isPast(), 'The end of a temporary block must be in the future.', 'info');
        self::deny($target->isSuperAdmin() && ! self::otherActiveSuperAdmin($target), 'The last active Super Admin cannot be blocked.', 'critical');

        $block = DB::transaction(function () use ($actor, $target, $reason, $until): ManualAccountBlock {
            $block = ManualAccountBlock::query()->create(['user_id' => $target->id, 'blocked_by' => $actor->id, 'reason' => Str::limit($reason, 500, ''), 'expires_at' => $until]);

            // Sessions end at once (the user provider also refuses a blocked account), and remember-me cookies stop matching.
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $target->id)->delete();
            }

            $target->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

            return $block;
        });

        Audit::log('security.account.blocked', "{$target->name} blocked".($until ? " until {$until->toDateTimeString()}" : ' until unblocked'), $target, ['until' => $until?->toIso8601String(), 'reason' => $block->reason], 'high', causer: $actor);
        SecurityNotifier::accountBlockChanged($target, 'blocked', $until);

        return $block;
    }

    public static function unblockAccount(User $actor, User $target, ?string $reason): void
    {
        self::authorize($actor, 'security.unblock');

        $blocks = ManualAccountBlock::query()->active()->where('user_id', $target->id)->get();
        $blocks->each->update(['unblocked_by' => $actor->id, 'unblocked_at' => now(), 'unblock_reason' => $reason ? Str::limit($reason, 500, '') : null]);

        Audit::log('security.account.unblocked', "{$target->name} unblocked", $target, ['reason' => $reason], 'high', causer: $actor);

        if ($blocks->isNotEmpty()) {
            SecurityNotifier::accountBlockChanged($target, 'unblocked');
        }
    }

    public static function blockIp(User $actor, string $ip, string $reason, ?CarbonInterface $until): IpBlock
    {
        self::authorize($actor, 'security.ip-block');

        $normalized = IpGuard::normalize($ip);
        self::deny($normalized === null, 'That is not a valid IP address.', 'info');
        self::deny(IpGuard::isProtected($normalized), 'Private, loopback and internal addresses cannot be blocked.', 'info');
        self::deny($normalized === IpGuard::normalize(request()->ip()), 'You cannot block the IP address you are using.', 'info');
        self::deny($until !== null && $until->isPast(), 'The end of a temporary block must be in the future.', 'info');

        $result = IpGuard::block($normalized, 'manual', Severity::High, $reason, $until, $actor);
        $result['block']->forceFill(['reason' => Str::limit($reason, 500, ''), 'blocked_by' => $actor->id, 'source' => 'manual', 'expires_at' => $until])->save();

        return $result['block'];
    }

    public static function unblockIp(User $actor, IpBlock $block, string $reason): void
    {
        self::authorize($actor, 'security.ip-unblock');
        IpGuard::unblock($block, $actor, Str::limit($reason, 500, ''));
    }

    private static function otherActiveSuperAdmin(User $target): bool
    {
        return User::query()->role(\App\Support\Permissions::SUPER_ADMIN)->whereKeyNot($target->id)
            ->whereDoesntHave('manualBlocks', fn ($q) => $q->active())->exists();
    }

    private static function authorize(User $actor, string $permission): void
    {
        self::deny(! $actor->can($permission), "Missing the {$permission} permission.", 'high');
    }

    private static function deny(bool $condition, string $message, string $severity = 'high'): void
    {
        if ($condition) {
            throw new PrivilegeDenied($message, $severity);
        }
    }
}
