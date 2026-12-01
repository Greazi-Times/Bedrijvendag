<?php

use App\Exceptions\PrivilegeDenied;
use App\Filament\Pages\AccountSecurity;
use App\Filament\Pages\IpBlocks;
use App\Mail\AccountSecurityNoticeMail;
use App\Mail\AdminSecurityAlertMail;
use App\Models\AccountLoginState;
use App\Models\AuditLog;
use App\Models\IpBlock;
use App\Models\ManualAccountBlock;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Security\AuthSecurity;
use App\Support\Security\IpGuard;
use App\Support\Security\SecurityAdmin;
use App\Support\Security\Severity;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    secSeed();
    Mail::fake();
    Filament::setCurrentPanel('dashboard');
    $this->withoutMiddleware(Jeffgreco13\FilamentBreezy\Middleware\MustTwoFactor::class);
    $this->user = accountWithPassword();
    $this->manager = secUserWith('security.view', 'security.block', 'security.unblock', 'security.unlock', 'security.reset-attempts', 'dashboard.view');
});

test('administrator alerts go only to active holders of the permission', function () {
    $receiver = secUserWith('security.receive-notifications');
    $other = secUserWith('security.view');
    $blockedReceiver = secUserWith('security.receive-notifications');
    $superAdmin = secSuperAdmin();
    SecurityAdmin::blockAccount($superAdmin, $blockedReceiver, 'Left the team', null);

    foreach (range(1, 5) as $i) {
        signInAttempt($this->user->email);
        if ($until = AccountLoginState::query()->first()->locked_until) {
            $this->travelTo($until->copy()->addSecond());
        }
    }

    $recipients = Mail::queued(AdminSecurityAlertMail::class)->map(fn ($m) => $m->to[0]['address'])->all();
    expect($recipients)->toContain($receiver->email, $superAdmin->email)->not->toContain($other->email, $blockedReceiver->email);
    expect(Mail::queued(AdminSecurityAlertMail::class)->first()->severity)->toBe('medium');
});

test('blocking an account ends its sessions and remember-me, rejects sign-in and keeps the data', function () {
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
    $remember = $this->user->remember_token;
    $this->actingAs($this->manager);

    SecurityAdmin::blockAccount($this->manager, $this->user, 'Left the organisation', null);
    auth()->logout();
    config(['session.driver' => 'array']);

    expect(DB::table('sessions')->where('user_id', $this->user->id)->count())->toBe(0)
        ->and($this->user->fresh()->remember_token)->not->toBe($remember)
        ->and(User::query()->whereKey($this->user->id)->exists())->toBeTrue();
    // Sessions and remember-me tokens resolve to nobody while the block is active.
    $provider = auth()->guard()->getProvider();
    expect($provider->retrieveById($this->user->id))->toBeNull()->and($provider->retrieveByToken($this->user->id, $this->user->fresh()->remember_token))->toBeNull();

    // Only someone who knows the password learns why; a wrong password gets the usual answer.
    signInAttempt($this->user->email, 'correct-password')->assertSessionHasErrors(['email' => __('security.account_blocked')]);
    signInAttempt($this->user->email)->assertSessionHasErrors(['email' => trans('auth.failed')]);
    $this->assertGuest();
    Mail::assertQueued(AccountSecurityNoticeMail::class, fn ($m) => $m->kind === 'blocked' && $m->hasTo($this->user->email));
});

test('a manual block and its record: who, why, when, until, and the unblocking', function () {
    $until = now()->addDays(2)->startOfSecond();
    SecurityAdmin::blockAccount($this->manager, $this->user, 'Phishing report', $until);
    $block = ManualAccountBlock::query()->sole();

    expect($block->blocked_by)->toBe($this->manager->id)->and($block->reason)->toBe('Phishing report')->and($block->expires_at->equalTo($until))->toBeTrue();

    SecurityAdmin::unblockAccount($this->manager, $this->user, 'Resolved');
    expect($block->fresh()->unblocked_by)->toBe($this->manager->id)->and($block->fresh()->unblock_reason)->toBe('Resolved')->and($block->fresh()->unblocked_at)->not->toBeNull();
    signInAttempt($this->user->email, 'correct-password')->assertRedirect();
    Mail::assertQueued(AccountSecurityNoticeMail::class, fn ($m) => $m->kind === 'unblocked');
    expect(AuditLog::query()->whereIn('event', ['security.account.blocked', 'security.account.unblocked'])->where('causer_id', $this->manager->id)->count())->toBe(2);
});

test('a temporary manual block ends by itself', function () {
    SecurityAdmin::blockAccount($this->manager, $this->user, 'Cooling off', now()->addHours(2));
    signInAttempt($this->user->email, 'correct-password')->assertSessionHasErrors('email');

    $this->travel(3)->hours();
    signInAttempt($this->user->email, 'correct-password')->assertRedirect();
    $this->assertAuthenticatedAs($this->user);
});

test('administrators cannot block themselves, higher accounts, or the last active Super Admin', function () {
    $lastSuper = secSuperAdmin();
    $second = secSuperAdmin();
    $blockers = secUserWith('security.block');

    expect(fn () => SecurityAdmin::blockAccount($this->manager, $this->manager, 'x', null))->toThrow(PrivilegeDenied::class, 'own account');
    expect(fn () => SecurityAdmin::blockAccount($blockers, $lastSuper, 'x', null))->toThrow(PrivilegeDenied::class, 'more access');

    SecurityAdmin::blockAccount($lastSuper, $second, 'Rotating admins', null);
    expect(fn () => SecurityAdmin::blockAccount($second, $lastSuper, 'x', null))->toThrow(PrivilegeDenied::class, 'last active Super Admin');
    expect(ManualAccountBlock::query()->active()->where('user_id', $lastSuper->id)->exists())->toBeFalse();
});

test('every action enforces its permission on the server', function () {
    $viewer = secUserWith('security.view');

    foreach ([
        fn () => SecurityAdmin::blockAccount($viewer, $this->user, 'x', null),
        fn () => SecurityAdmin::unblockAccount($viewer, $this->user, null),
        fn () => SecurityAdmin::unlock($viewer, $this->user),
        fn () => SecurityAdmin::resetAttempts($viewer, $this->user),
    ] as $action) {
        expect($action)->toThrow(PrivilegeDenied::class);
    }
    expect(AuditLog::query()->where('event', 'security.account.blocked')->exists())->toBeFalse();
});

test('unlock removes the lockout and keeps the counter, reset clears both', function () {
    foreach (range(1, 4) as $i) {
        signInAttempt($this->user->email);
    }

    SecurityAdmin::unlock($this->manager, $this->user);
    expect(AuthSecurity::isLocked($this->user))->toBeFalse()->and(AccountLoginState::query()->first()->failed_attempts)->toBe(4);
    signInAttempt($this->user->email, 'correct-password')->assertRedirect();

    auth()->logout();
    foreach (range(1, 2) as $i) {
        signInAttempt($this->user->email);
    }
    SecurityAdmin::resetAttempts($this->manager, $this->user);
    expect(AccountLoginState::query()->count())->toBe(0);
    expect(AuditLog::query()->whereIn('event', ['security.lockout.unlocked', 'security.lockout.cleared'])->where('causer_id', $this->manager->id)->count())->toBe(2);
});

test('the Security pages are hidden from users without the permissions', function () {
    $this->actingAs(secUserWith('dashboard.view'))->get('/dashboard/security-accounts')->assertNotFound();
    $this->actingAs(secUserWith('dashboard.view', 'security.view'))->get('/dashboard/security-ip-blocks')->assertNotFound();
    $this->actingAs(secUserWith('dashboard.view', 'security.ip-view'))->get('/dashboard/security-accounts')->assertNotFound();
    $this->actingAs($this->manager)->get('/dashboard/security-accounts')->assertOk();
    $this->actingAs(secUserWith('dashboard.view', 'security.ip-view'))->get('/dashboard/security-ip-blocks')->assertOk();
    auth()->logout();
    $this->get('/dashboard/security-accounts')->assertNotFound();
});

test('the account security page lists, searches, sorts and runs actions', function () {
    foreach (range(1, 4) as $i) {
        signInAttempt($this->user->email);
    }
    $quiet = accountWithPassword();
    $this->actingAs($this->manager);

    Livewire::test(AccountSecurity::class)
        ->assertCanSeeTableRecords([$this->user])->assertCanNotSeeTableRecords([$quiet])
        ->searchTable($this->user->email)->assertCanSeeTableRecords([$this->user])
        ->sortTable('failed_attempts', 'desc')
        ->searchTable('')
        ->callAction(TestAction::make('block')->table($this->user), ['reason' => 'Test block', 'duration' => 'indefinite'])
        ->assertHasNoFormErrors();

    expect(ManualAccountBlock::query()->active()->where('user_id', $this->user->id)->exists())->toBeTrue();

    Livewire::test(AccountSecurity::class)
        ->filterTable('status', 'blocked')->assertCanSeeTableRecords([$this->user])
        ->callAction(TestAction::make('unblock')->table($this->user), ['reason' => 'ok']);
    expect(ManualAccountBlock::query()->active()->exists())->toBeFalse();
});

test('a reason is required to block an account in the interface', function () {
    AuthSecurity::recordFailure($this->user, $this->user->email, '198.51.100.5');
    $this->actingAs($this->manager);

    Livewire::test(AccountSecurity::class)
        ->callAction(TestAction::make('block')->table($this->user), ['reason' => '', 'duration' => 'indefinite'])
        ->assertHasFormErrors(['reason' => 'required']);
});

test('the IP block page lists blocks, filters them and unblocks with a reason', function () {
    $viewer = secUserWith('dashboard.view', 'security.ip-view', 'security.ip-block', 'security.ip-unblock');
    $this->actingAs($viewer);
    $block = IpGuard::block('192.0.2.81', 'automatic', Severity::Critical, 'Ten failed attempts', null)['block'];
    $temporary = IpGuard::block('2001:db8::7', 'manual', Severity::High, 'Scan', now()->addDay())['block'];

    Livewire::test(IpBlocks::class)
        ->assertCanSeeTableRecords([$block, $temporary])
        ->filterTable('version', 6)->assertCanSeeTableRecords([$temporary])->assertCanNotSeeTableRecords([$block])
        ->resetTableFilters()->searchTable('192.0.2.81')->assertCanSeeTableRecords([$block])
        ->callAction(TestAction::make('unblock')->table($block), ['reason' => ''])->assertHasFormErrors(['reason' => 'required'])
        ->callAction(TestAction::make('unblock')->table($block), ['reason' => 'Shared school network']);

    expect($block->fresh()->isActive())->toBeFalse()->and($block->fresh()->unblock_reason)->toBe('Shared school network');
    Livewire::test(IpBlocks::class)->callAction('blockIp', ['ip' => '192.0.2.82', 'reason' => 'Manual', 'duration' => 'permanent'])->assertHasNoFormErrors();
    expect(IpBlock::query()->where('ip', '192.0.2.82')->first()->isActive())->toBeTrue();
});

test('the new permissions are part of the permission system and kept from default Administrators', function () {
    foreach (['receive-notifications', 'unlock', 'reset-attempts', 'block', 'unblock', 'ip-view', 'ip-block', 'ip-unblock'] as $action) {
        expect(Permissions::defined("security.{$action}"))->toBeTrue();
        expect(Spatie\Permission\Models\Role::findByName('Administrator')->hasPermissionTo("security.{$action}"))->toBeFalse();
    }
});

test('existing access control is unchanged: guests and users without access get a 404 on admin pages', function () {
    $this->get('/dashboard')->assertNotFound();
    $this->actingAs(User::factory()->create())->get('/dashboard')->assertNotFound();
    $this->actingAs(secUserWith('dashboard.view'))->get('/dashboard/users')->assertNotFound();
});
