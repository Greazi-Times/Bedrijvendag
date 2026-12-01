<?php

namespace App\Console\Commands;

use App\Models\IpBlock;
use App\Models\ManualAccountBlock;
use App\Models\User;
use App\Support\Audit;
use App\Support\Security\AuthSecurity;
use App\Support\Security\IpGuard;
use Illuminate\Console\Command;

/** Recovery from the command line, for when administrators locked themselves out (or a shared IP address was blocked). */
class AuthSecurityRelease extends Command
{
    protected $signature = 'auth-security:release {--ip= : IP address to unblock} {--email= : Account to release (lockout, attempts and manual block)}';

    protected $description = 'Remove an IP block and/or an account lockout and block. Requires server access; recorded in the audit log';

    public function handle(): int
    {
        if ($ip = IpGuard::normalize($this->option('ip'))) {
            $count = IpBlock::query()->active()->where('ip', $ip)->update(['unblocked_at' => now(), 'unblock_reason' => 'Released from the command line']);
            Audit::log('security.ip.unblocked', "IP address {$ip} unblocked from the command line", properties: ['blocked_ip' => $ip], severity: 'high', label: $ip);
            $this->info("IP block removed: {$count}");
        }

        if ($email = $this->option('email')) {
            $user = User::query()->where('email', $email)->first();

            if (! $user) {
                $this->error('No account with that email address.');

                return self::FAILURE;
            }

            AuthSecurity::clear($user, 'command_line');
            ManualAccountBlock::query()->active()->where('user_id', $user->id)->update(['unblocked_at' => now(), 'unblock_reason' => 'Released from the command line']);
            Audit::log('security.account.unblocked', "{$user->name} released from the command line", $user, severity: 'high');
            $this->info('Account released.');
        }

        return self::SUCCESS;
    }
}
