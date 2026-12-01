<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;

/** A fresh public address per call (documentation range), so Fortify's per-address limiter never interferes. */
function nextIp(): string
{
    static $n = 0;

    return '203.0.'.intdiv(++$n, 250).'.'.(($n % 250) + 1);
}

function signInAttempt(string $email, string $password = 'wrong-password', ?string $ip = null, string $agent = 'Browser A')
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip ?? nextIp()])->withHeader('User-Agent', $agent)->post('/login', ['email' => $email, 'password' => $password]);
}

function accountWithPassword(array $attributes = []): User
{
    return User::factory()->create($attributes + ['password' => Hash::make('correct-password')]);
}

function secSeed(): void
{
    test()->seed(RolesAndPermissionsSeeder::class);
}

function secSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('Super Admin');

    return $user;
}

function secUserWith(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}
