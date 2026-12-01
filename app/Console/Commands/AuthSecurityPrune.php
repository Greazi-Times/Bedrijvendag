<?php

namespace App\Console\Commands;

use App\Support\Security\AuthSecurity;
use Illuminate\Console\Command;

class AuthSecurityPrune extends Command
{
    protected $signature = 'auth-security:prune';

    protected $description = 'Log ended lockouts and remove expired failed-attempt state and old block records';

    public function handle(): int
    {
        $this->table(['Item', 'Count'], collect(AuthSecurity::prune())->map(fn (int $n, string $k) => [$k, $n])->values()->all());

        return self::SUCCESS;
    }
}
