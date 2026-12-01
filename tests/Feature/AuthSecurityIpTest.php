<?php

use App\Exceptions\PrivilegeDenied;
use App\Mail\AccountSecurityNoticeMail;
use App\Mail\AdminSecurityAlertMail;
use App\Models\AccountLoginState;
use App\Models\IpBlock;
use App\Support\Security\IpGuard;
use App\Support\Security\SecurityAdmin;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    secSeed();
    Mail::fake();
    $this->user = accountWithPassword();
    $this->admin = secSuperAdmin();
});

function tenFailuresFrom(string $email, string $lastIp): void
{
    foreach (range(1, 9) as $i) {
        if ($until = AccountLoginState::query()->first()?->locked_until) {
            test()->travelTo($until->copy()->addSecond());
        }
        signInAttempt($email, ip: "198.51.100.{$i}");
    }

    test()->travelTo(AccountLoginState::query()->first()->locked_until->copy()->addSecond());
    signInAttempt($email, ip: $lastIp);
}

test('the tenth failed attempt locks for 24 hours and blocks only that IP address permanently', function () {
    tenFailuresFrom($this->user->email, '192.0.2.77');

    $state = AccountLoginState::query()->first();
    expect($state->failed_attempts)->toBe(10)->and((int) round($state->last_failed_at->diffInHours($state->locked_until)))->toBe(24);

    $block = IpBlock::query()->sole();
    expect($block->ip)->toBe('192.0.2.77')->and($block->expires_at)->toBeNull()->and($block->source)->toBe('automatic')->and($block->severity)->toBe('critical')->and($block->isActive())->toBeTrue();
    expect(IpBlock::query()->where('ip', 'like', '198.51.100.%')->exists())->toBeFalse();
});

test('critical alerts go to administrators and the account owner once, with the IP block confirmed', function () {
    tenFailuresFrom($this->user->email, '192.0.2.77');
    // Further requests from the blocked address and during the lockout send nothing more.
    signInAttempt($this->user->email, ip: '192.0.2.77');
    signInAttempt($this->user->email, 'correct-password', ip: '198.51.100.200');

    Mail::assertQueued(AdminSecurityAlertMail::class, fn (AdminSecurityAlertMail $m) => $m->severity === 'critical' && $m->details['ip_blocked'] === true && $m->details['ip'] === '192.0.2.77' && $m->hasTo($this->admin->email));
    expect(Mail::queued(AdminSecurityAlertMail::class)->where('severity', 'critical')->count())->toBe(1);
    Mail::assertQueued(AccountSecurityNoticeMail::class, fn ($m) => $m->details['attempts'] === 10 && $m->details['ip_blocked'] === true);
    $html = (new AdminSecurityAlertMail('critical', Mail::queued(AdminSecurityAlertMail::class)->last()->details, 'x'))->render();
    expect($html)->toContain(__('security.mail.admin.ip_blocked'))->toContain('/dashboard/security-accounts')->not->toContain('wrong-password');
});

test('a blocked address cannot sign in and cannot count against accounts, another address can', function () {
    IpGuard::block('192.0.2.50', 'automatic', App\Support\Security\Severity::Critical, 'test', null);
    $other = accountWithPassword();

    signInAttempt($other->email, 'correct-password', '192.0.2.50')->assertStatus(429);
    $this->assertGuest();
    foreach (range(1, 6) as $i) {
        signInAttempt($other->email, ip: '192.0.2.50');
    }
    expect(AccountLoginState::query()->where('user_id', $other->id)->exists())->toBeFalse();

    signInAttempt($other->email, 'correct-password', '192.0.2.51')->assertRedirect();
    $this->assertAuthenticatedAs($other);
});

test('authentication routes refuse a blocked address but the public website stays open', function () {
    IpGuard::block('192.0.2.50', 'manual', App\Support\Security\Severity::High, 'test', null);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50']);

    $this->get('/login')->assertStatus(429);
    $this->post('/forgot-password', ['email' => 'a@b.nl'])->assertStatus(429);
    $this->get('/dashboard/login')->assertStatus(429);
    $this->get('/')->assertOk();
    $this->get('/bedrijven')->assertOk();
    $this->get('/voor-bedrijven')->assertOk();
});

test('the block is stored in the database, has no expiry and survives a password reset', function () {
    tenFailuresFrom($this->user->email, '192.0.2.77');
    event(new PasswordReset($this->user));

    expect(AccountLoginState::query()->count())->toBe(0);
    $block = IpBlock::query()->where('ip', '192.0.2.77')->sole();
    expect($block->expires_at)->toBeNull()->and($block->isActive())->toBeTrue();
    $this->travel(5)->years();
    expect(IpGuard::isBlocked('192.0.2.77'))->toBeTrue();
});

test('IPv4 and IPv6 addresses are normalised', function () {
    expect(IpGuard::normalize('2001:0DB8:0000:0000:0000:0000:0000:0001'))->toBe('2001:db8::1')
        ->and(IpGuard::normalize('::ffff:192.0.2.9'))->toBe('192.0.2.9')
        ->and(IpGuard::normalize('192.0.2.9'))->toBe('192.0.2.9')
        ->and(IpGuard::normalize('not an ip'))->toBeNull();

    IpGuard::block('2001:0DB8::0001', 'manual', App\Support\Security\Severity::High, 'v6', null);
    expect(IpBlock::query()->sole()->version)->toBe(6)->and(IpGuard::isBlocked('2001:db8::1'))->toBeTrue();
});

test('loopback, private and internal addresses are never blocked', function () {
    foreach (['127.0.0.1', '10.1.2.3', '172.20.0.1', '192.168.1.1', '100.64.0.9', '::1', 'fd00::1'] as $ip) {
        expect(IpGuard::block($ip, 'automatic', App\Support\Security\Severity::High, 'x', null))->toBeNull($ip);
    }
    tenFailuresFrom($this->user->email, '10.0.0.5');

    expect(IpBlock::query()->count())->toBe(0);
    Mail::assertQueued(AdminSecurityAlertMail::class, fn ($m) => $m->details['ip_blocked'] === false);
});

test('one address attacking many accounts, existing or not, is blocked however the email changes', function () {
    foreach (range(1, 8) as $i) {
        signInAttempt("victim{$i}@example.com", ip: '192.0.2.99');
    }

    $block = IpBlock::query()->sole();
    expect($block->ip)->toBe('192.0.2.99')->and($block->targeted_accounts)->toBe(8)->and($block->expires_at)->not->toBeNull()->and($block->source)->toBe('automatic');
    signInAttempt($this->user->email, 'correct-password', '192.0.2.99')->assertStatus(429);
    expect(AccountLoginState::query()->count())->toBe(0); // account counters stay separate
});

test('many failures from one address on a single email are blocked too', function () {
    config(['auth_security.ip.max_failed_attempts' => 5, 'auth_security.ip.max_distinct_accounts' => 100]);
    foreach (range(1, 5) as $i) {
        signInAttempt('same@example.com', ip: '192.0.2.98');
    }

    expect(IpGuard::isBlocked('192.0.2.98'))->toBeTrue();
});

test('forwarded headers are ignored unless the sender is a trusted proxy', function () {
    TrustProxies::flushState();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->withHeader('X-Forwarded-For', '192.0.2.200');
    $this->post('/login', ['email' => $this->user->email, 'password' => 'x']);
    expect(AccountLoginState::query()->first()->recent_ips[0]['ip'])->toBe('192.0.2.10');

    TrustProxies::at(['192.0.2.10']);
    $this->flushHeaders();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->withHeader('X-Forwarded-For', '192.0.2.200')->post('/login', ['email' => $this->user->email, 'password' => 'x']);
    expect(collect(AccountLoginState::query()->first()->recent_ips)->pluck('ip'))->toContain('192.0.2.200');

    // A different sender claiming the same header is still ignored.
    $this->flushHeaders();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])->withHeader('X-Forwarded-For', '192.0.2.201')->post('/login', ['email' => $this->user->email, 'password' => 'x']);
    expect(collect(AccountLoginState::query()->first()->recent_ips)->pluck('ip'))->not->toContain('192.0.2.201');

    TrustProxies::flushState();
});

test('administrators block and unblock IP addresses with the right permissions only', function () {
    $this->actingAs($manager = secUserWith('security.ip-block', 'security.ip-unblock'));

    $block = SecurityAdmin::blockIp($manager, '2001:db8::99', 'Shared lab credential stuffing', null);
    expect($block->source)->toBe('manual')->and($block->blocked_by)->toBe($manager->id)->and($block->expires_at)->toBeNull();

    SecurityAdmin::blockIp($manager, '192.0.2.60', 'Temporary', now()->addHour());
    expect(IpBlock::query()->where('ip', '192.0.2.60')->sole()->expires_at)->not->toBeNull();

    SecurityAdmin::unblockIp($manager, $block, 'Was a school network');
    expect($block->fresh()->isActive())->toBeFalse()->and($block->fresh()->unblocked_by)->toBe($manager->id);
    expect(fn () => SecurityAdmin::blockIp($manager, '10.0.0.1', 'x', null))->toThrow(PrivilegeDenied::class);
    expect(fn () => SecurityAdmin::blockIp($manager, 'garbage', 'x', null))->toThrow(PrivilegeDenied::class);

    $viewer = secUserWith('security.ip-view');
    expect(fn () => SecurityAdmin::blockIp($viewer, '192.0.2.61', 'x', null))->toThrow(PrivilegeDenied::class);
    expect(fn () => SecurityAdmin::unblockIp($viewer, IpBlock::query()->where('ip', '192.0.2.60')->first(), 'x'))->toThrow(PrivilegeDenied::class);
});

test('an administrator cannot block the address they are using', function () {
    $manager = secUserWith('security.ip-block');
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.70']);
    $this->get('/');

    expect(fn () => SecurityAdmin::blockIp($manager, '192.0.2.70', 'oops', null))->toThrow(PrivilegeDenied::class);
});
