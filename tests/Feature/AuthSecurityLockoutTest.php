<?php

use App\Mail\AccountSecurityNoticeMail;
use App\Mail\AdminSecurityAlertMail;
use App\Models\AccountLoginState;
use App\Models\AuditLog;
use App\Models\IpBlock;
use App\Support\Security\AuthSecurity;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    secSeed();
    Mail::fake();
    $this->user = accountWithPassword();
    $this->admin = secSuperAdmin();
});

function loginState(): ?AccountLoginState
{
    return AccountLoginState::query()->first();
}

/** Fails once, jumping past any active lockout first, as a patient attacker would. */
function failPastLock(string $email): void
{
    if ($until = loginState()?->locked_until) {
        test()->travelTo($until->copy()->addSecond());
    }

    signInAttempt($email);
}

test('attempts 1 and 2 only show the standard error', function () {
    $first = signInAttempt($this->user->email);
    $first->assertSessionHasErrors('email');
    signInAttempt($this->user->email);

    expect(loginState()->failed_attempts)->toBe(2)->and(loginState()->locked_until)->toBeNull();
    Mail::assertNothingQueued();
});

test('every progressive lockout threshold, notification and administrator alert', function () {
    $expected = [
        1 => [0, false, false], 2 => [0, false, false], 3 => [0, true, false], 4 => [15, false, false], 5 => [30, true, true],
        6 => [60, false, false], 7 => [120, false, false], 8 => [240, true, true], 9 => [480, false, false], 10 => [1440, true, true],
        11 => [1440, false, false],
    ];

    foreach ($expected as $attempt => [$minutes, $user, $admin]) {
        config(['auth_security.user_notify_cooldown_minutes' => 3000, 'auth_security.admin_notify_cooldown_minutes' => 3000]);
        $userBefore = Mail::queued(AccountSecurityNoticeMail::class)->count();
        $adminBefore = Mail::queued(AdminSecurityAlertMail::class)->count();

        failPastLock($this->user->email);

        expect(loginState()->failed_attempts)->toBe($attempt, "attempt {$attempt}");
        expect($minutes === 0 ? loginState()->locked_until : (int) round(loginState()->last_failed_at->diffInMinutes(loginState()->locked_until)))->toBe($minutes === 0 ? null : $minutes, "lockout at {$attempt}");
        expect(Mail::queued(AccountSecurityNoticeMail::class)->count() - $userBefore)->toBe((int) $user, "user mail at {$attempt}");
        expect(Mail::queued(AdminSecurityAlertMail::class)->count() - $adminBefore)->toBe((int) $admin, "admin mail at {$attempt}");
    }
});

test('the maximum lockout caps every step', function () {
    config(['auth_security.max_lockout_minutes' => 60]);

    expect(AuthSecurity::lockoutMinutes(10))->toBe(60)->and(AuthSecurity::lockoutMinutes(5))->toBe(30)->and(AuthSecurity::lockoutMinutes(3))->toBe(0);
});

test('thresholds are configurable', function () {
    config(['auth_security.lockout_steps' => '2:5', 'auth_security.user_notify_at' => '2']);

    signInAttempt($this->user->email);
    signInAttempt($this->user->email);

    expect((int) round(loginState()->last_failed_at->diffInMinutes(loginState()->locked_until)))->toBe(5);
    Mail::assertQueued(AccountSecurityNoticeMail::class, 1);
});

test('the correct password is rejected during a lockout, which is neither extended nor counted', function () {
    foreach (range(1, 4) as $i) {
        signInAttempt($this->user->email);
    }
    $until = loginState()->locked_until;

    signInAttempt($this->user->email, 'correct-password')->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->travel(5)->minutes();
    signInAttempt($this->user->email);

    expect(loginState()->failed_attempts)->toBe(4)->and(loginState()->locked_until->equalTo($until))->toBeTrue();
});

test('the counter survives the end of a lockout and the next failure locks for longer', function () {
    foreach (range(1, 4) as $i) {
        signInAttempt($this->user->email);
    }
    $this->travel(16)->minutes();

    expect(loginState()->failed_attempts)->toBe(4);
    signInAttempt($this->user->email);

    expect(loginState()->failed_attempts)->toBe(5)->and((int) round(loginState()->last_failed_at->diffInMinutes(loginState()->locked_until)))->toBe(30);
    expect(AuditLog::query()->where('event', 'security.lockout.expired')->count())->toBe(1);
});

test('signing in after the lockout expires works and resets the counter', function () {
    foreach (range(1, 4) as $i) {
        signInAttempt($this->user->email);
    }
    $this->travel(16)->minutes();

    signInAttempt($this->user->email, 'correct-password')->assertRedirect();
    $this->assertAuthenticatedAs($this->user);
    expect(loginState())->toBeNull();
});

test('failed attempt history expires after the inactivity period but never before a lockout ends', function () {
    signInAttempt($this->user->email);
    signInAttempt($this->user->email);

    $this->travel(47)->hours();
    AuthSecurity::prune();
    expect(loginState()->failed_attempts)->toBe(2);

    $this->travel(2)->hours();
    AuthSecurity::prune();
    expect(loginState())->toBeNull();

    // A lockout longer than the inactivity period keeps the row.
    config(['auth_security.history_ttl_hours' => 1, 'auth_security.lockout_steps' => '1:300']);
    signInAttempt($this->user->email);
    expect(loginState()->expires_at->gte(loginState()->locked_until))->toBeTrue();
});

test('an expired history starts a new sequence', function () {
    foreach (range(1, 4) as $i) {
        signInAttempt($this->user->email);
    }
    $this->travel(49)->hours();
    signInAttempt($this->user->email);

    expect(loginState()->failed_attempts)->toBe(1)->and(loginState()->locked_until)->toBeNull();
});

test('attempts from different addresses and browsers count against the same account', function () {
    signInAttempt($this->user->email, ip: '198.51.100.1', agent: 'Firefox');
    signInAttempt($this->user->email, ip: '198.51.100.2', agent: 'Safari');
    signInAttempt($this->user->email, ip: '2001:db8::5', agent: 'Incognito');

    expect(loginState()->failed_attempts)->toBe(3);
    Mail::assertQueued(AccountSecurityNoticeMail::class, 1);
});

test('unknown addresses get the same answer as wrong passwords', function () {
    $known = signInAttempt($this->user->email);
    $knownError = session('errors')->first('email');
    $unknown = signInAttempt('nobody@example.com');

    expect(session('errors')->first('email'))->toBe($knownError)->toBe(trans('auth.failed'))
        ->and($unknown->getStatusCode())->toBe($known->getStatusCode());
});

test('unknown addresses never trigger an email', function () {
    foreach (range(1, 12) as $i) {
        signInAttempt('nobody@example.com');
    }

    Mail::assertNothingQueued();
    expect(AccountLoginState::query()->count())->toBe(0);
});

test('the notification and lockout are not repeated by simultaneous requests at the same count', function () {
    foreach (range(1, 2) as $i) {
        signInAttempt($this->user->email);
    }
    // Two requests that both saw "2 failures": the second runs after the first has taken the row lock.
    AuthSecurity::recordFailure($this->user, $this->user->email, '198.51.100.9');
    AuthSecurity::recordFailure($this->user, $this->user->email, '198.51.100.10');

    expect(loginState()->failed_attempts)->toBe(4);
    Mail::assertQueued(AccountSecurityNoticeMail::class, 1);

    // Everything after the fourth is ignored while locked.
    foreach (range(1, 5) as $i) {
        AuthSecurity::recordFailure($this->user, $this->user->email, '198.51.100.11');
    }
    expect(loginState()->failed_attempts)->toBe(4);
});

test('the same security email is delivered once even when the queue retries it', function () {
    Mail::swap(new Illuminate\Mail\MailManager(app()));
    config(['mail.default' => 'array', 'queue.default' => 'sync']);

    $mail = new AccountSecurityNoticeMail('failed', 'Jane', ['attempts' => 3, 'at' => 'now', 'timezone' => 'UTC', 'ip' => null, 'until' => null, 'locked' => false], 'once-key-1');
    Mail::to('jane@example.com')->send($mail);
    Mail::to('jane@example.com')->send(clone $mail);

    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
});

test('notifications beyond the last threshold are rate limited', function () {
    config(['auth_security.user_notify_cooldown_minutes' => 3000, 'auth_security.admin_notify_cooldown_minutes' => 3000, 'auth_security.history_ttl_hours' => 200]);

    foreach (range(1, 11) as $i) {
        failPastLock($this->user->email);
    }
    expect(Mail::queued(AccountSecurityNoticeMail::class)->count())->toBe(4); // 3, 5, 8, 10
    expect(Mail::queued(AdminSecurityAlertMail::class)->count())->toBe(3);

    $this->travel(3001)->minutes();
    signInAttempt($this->user->email);
    expect(Mail::queued(AccountSecurityNoticeMail::class)->count())->toBe(5);
});

test('a successful password reset clears the counter and automatic lockout', function () {
    foreach (range(1, 5) as $i) {
        failPastLock($this->user->email);
    }
    expect(loginState())->not->toBeNull();

    event(new Illuminate\Auth\Events\PasswordReset($this->user));

    expect(loginState())->toBeNull();
    expect(AuditLog::query()->where('event', 'security.lockout.cleared')->exists())->toBeTrue();
});

test('the audit trail records the security events and never a password', function () {
    foreach (range(1, 10) as $i) {
        failPastLock($this->user->email);
    }

    $events = AuditLog::query()->pluck('event')->unique();
    expect($events)->toContain('auth.login.failed', 'security.lockout.activated', 'security.notification.sent', 'security.ip.blocked');
    expect(AuditLog::query()->get()->toJson())->not->toContain('wrong-password')->not->toContain('correct-password');
    expect(IpBlock::query()->count())->toBe(1);
});
