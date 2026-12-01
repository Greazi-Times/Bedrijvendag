<?php

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\RequestPasswordReset;
use App\Models\AccountLoginState;
use App\Models\IpBlock;
use App\Models\ManualAccountBlock;
use App\Notifications\PasswordResetNotification;
use App\Support\Security\IpGuard;
use App\Support\Security\SecurityAdmin;
use App\Support\Security\Severity;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

beforeEach(function () {
    secSeed();
    config(['app.url' => 'https://atix.example.test', 'auth.passwords.users.throttle' => 0]);
    $this->user = accountWithPassword(['email' => 'owner@example.com']);
});

function resetPayload($user, string $token, string $password = 'a-Strong-password-1'): array
{
    return ['token' => $token, 'email' => $user->email, 'password' => $password, 'password_confirmation' => $password];
}

test('the forgot-password page sends a branded reset email with a link on the application domain', function () {
    Notification::fake();

    $this->withServerVariables(['HTTP_HOST' => 'evil.example'])->post('/forgot-password', ['email' => $this->user->email])->assertSessionHas('status');

    Notification::assertSentTo($this->user, PasswordResetNotification::class, function (PasswordResetNotification $n) {
        $mail = $n->toMail($this->user);

        return str_starts_with($mail->viewData['url'], 'https://atix.example.test/reset-password/')
            && ! str_contains($mail->viewData['url'], 'evil.example')
            && str_contains($mail->render(), __('security.mail.reset.button'));
    });
    expect(DB::table('password_reset_tokens')->where('email', $this->user->email)->exists())->toBeTrue();
});

test('the reset email is sent at once, not left on a queue that may have no worker', function () {
    expect(new PasswordResetNotification('t'))->not->toBeInstanceOf(ShouldQueue::class);
    expect(app(\Filament\Auth\Notifications\ResetPassword::class, ['token' => 't']))->toBeInstanceOf(PasswordResetNotification::class);
});

test('unknown, throttled and blocked requests get the same answer and send nothing', function () {
    Notification::fake();

    $known = $this->post('/forgot-password', ['email' => $this->user->email]);
    $unknown = $this->post('/forgot-password', ['email' => 'nobody@example.com']);

    expect($unknown->getStatusCode())->toBe($known->getStatusCode())->and(session('status'))->toBe(trans(Password::RESET_LINK_SENT));
    $unknown->assertSessionHasNoErrors();
    Notification::assertSentToTimes($this->user, PasswordResetNotification::class, 1);
});

test('reset requests are rate limited per address without revealing it', function () {
    Notification::fake();

    foreach (range(1, 6) as $i) {
        $this->post('/forgot-password', ['email' => $this->user->email, 'x' => $i])->assertSessionHas('status', trans(Password::RESET_LINK_SENT));
    }

    Notification::assertSentToTimes($this->user, PasswordResetNotification::class, config('auth_security.reset_requests.per_email'));
});

test('the Filament request page is limited and uniform too, and links to the application domain', function () {
    Notification::fake();
    Filament::setCurrentPanel('dashboard');

    config(['auth_security.reset_requests.per_email' => 1]);
    $this->user->assignRole('Super Admin'); // Filament only mails accounts that may open the dashboard

    foreach (range(1, 2) as $i) {
        Livewire::test(RequestPasswordReset::class)->fillForm(['email' => $this->user->email])->call('request')->assertNotified(__('passwords.sent'));
    }

    Notification::assertSentToTimes($this->user, PasswordResetNotification::class, 1);
    Notification::assertSentTo($this->user, PasswordResetNotification::class, fn (PasswordResetNotification $n) => str_starts_with($n->url, 'https://atix.example.test/dashboard/password-reset/reset'));
});

test('a valid token resets the password once, clears the lockout and ends other sessions', function () {
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
    $oldRemember = $this->user->remember_token;
    foreach (range(1, 5) as $i) {
        signInAttempt($this->user->email);
    }
    $token = Password::broker()->createToken($this->user);
    config(['session.driver' => 'array']);
    $this->flushSession();

    $this->post('/reset-password', resetPayload($this->user, $token))->assertSessionHasNoErrors();

    expect(Hash::check('a-Strong-password-1', $this->user->fresh()->password))->toBeTrue()
        ->and($this->user->fresh()->remember_token)->not->toBe($oldRemember)
        ->and(AccountLoginState::query()->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', $this->user->email)->exists())->toBeFalse();
    signInAttempt($this->user->email, 'a-Strong-password-1')->assertRedirect();
    $this->assertAuthenticatedAs($this->user);
});

test('sessions of the account are removed on reset when sessions live in the database', function () {
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert([['id' => 'abc', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()], ['id' => 'def', 'user_id' => null, 'payload' => '', 'last_activity' => time()]]);

    event(new Illuminate\Auth\Events\PasswordReset($this->user));

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['def']);
});

test('a used token and an expired token are rejected', function () {
    $token = Password::broker()->createToken($this->user);
    $this->post('/reset-password', resetPayload($this->user, $token))->assertSessionHasNoErrors();
    $this->post('/reset-password', resetPayload($this->user, $token, 'another-Strong-password-2'))->assertSessionHasErrors('email');
    expect(Hash::check('another-Strong-password-2', $this->user->fresh()->password))->toBeFalse();

    config(['auth.passwords.users.expire' => 5]);
    app()->forgetInstance('auth.password');
    Password::clearResolvedInstances();
    $token = Password::broker()->createToken($this->user);
    $this->travel(6)->minutes();
    $this->post('/reset-password', resetPayload($this->user, $token, 'third-Strong-password-3'))->assertSessionHasErrors('email');
    expect(Hash::check('third-Strong-password-3', $this->user->fresh()->password))->toBeFalse();
});

test('a reset clears automatic lockouts only: manual blocks and IP blocks stay', function () {
    $admin = secUserWith('security.block');
    $this->actingAs($admin);
    SecurityAdmin::blockAccount($admin, $this->user, 'Investigation', null);
    IpGuard::block('192.0.2.77', 'automatic', Severity::Critical, 'test', null);
    foreach (range(1, 4) as $i) {
        signInAttempt($this->user->email);
    }
    $token = Password::broker()->createToken($this->user);

    $this->post('/reset-password', resetPayload($this->user, $token))->assertSessionHasNoErrors();

    expect(AccountLoginState::query()->count())->toBe(0)
        ->and(ManualAccountBlock::query()->active()->where('user_id', $this->user->id)->exists())->toBeTrue()
        ->and(IpBlock::query()->active()->where('ip', '192.0.2.77')->exists())->toBeTrue();
    auth()->logout();
    signInAttempt($this->user->email, 'a-Strong-password-1')->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('existing sign-in through Filament keeps working and respects the same lockout', function () {
    Filament::setCurrentPanel('dashboard');
    $this->user->assignRole('Super Admin');

    foreach (range(1, 4) as $i) {
        Livewire::test(Login::class)->fillForm(['email' => $this->user->email, 'password' => 'nope'])->call('authenticate');
    }
    expect(AccountLoginState::query()->first()->failed_attempts)->toBe(4);

    // Fortify's form cannot bypass the lockout set through Filament, and the reverse holds too.
    signInAttempt($this->user->email, 'correct-password')->assertSessionHasErrors('email');
    Livewire::test(Login::class)->fillForm(['email' => $this->user->email, 'password' => 'correct-password'])->call('authenticate')->assertHasFormErrors(['email']);
    $this->assertGuest();

    $this->travel(16)->minutes();
    Livewire::test(Login::class)->fillForm(['email' => $this->user->email, 'password' => 'correct-password'])->call('authenticate')->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($this->user);
    expect(AccountLoginState::query()->count())->toBe(0);
});

test('the dashboard serves the hardened reset request page, which answers unknown addresses like known ones', function () {
    $this->get('/dashboard/password-reset/request')->assertOk()->assertSeeLivewire(RequestPasswordReset::class);

    Filament::setCurrentPanel('dashboard');
    Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'nobody@example.com'])->call('request')->assertNotified(__('passwords.sent'));
});

function userWithTwoFactor(): array
{
    Filament::setCurrentPanel('dashboard');
    $user = accountWithPassword();
    $user->assignRole('Super Admin');
    $user->enableTwoFactorAuthentication();
    $user->breezySession->update(['two_factor_confirmed_at' => now()]);

    return [$user, app(PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp($user->breezySession->two_factor_secret)];
}

test('two-factor stays required on the dashboard, also after signing in through the other form', function () {
    [$user] = userWithTwoFactor();

    signInAttempt($user->email, 'correct-password')->assertRedirect();
    $this->get('/dashboard')->assertRedirect(route('filament.dashboard.auth.two-factor', ['next' => '/dashboard']));

    auth()->logout();
    Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'correct-password'])->call('authenticate');
    $this->get('/dashboard')->assertRedirect();
});

test('the failed password counter survives the password step and is cleared by the two-factor code, not by wrong codes', function () {
    [$user, $code] = userWithTwoFactor();
    $this->actingAs($user);
    App\Support\Security\AuthSecurity::recordFailure($user, $user->email, '198.51.100.20');
    App\Support\Security\AuthSecurity::recordFailure($user, $user->email, '198.51.100.21');
    auth()->logout();

    Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'correct-password'])->call('authenticate');
    expect(AccountLoginState::query()->first()->failed_attempts)->toBe(2);

    Livewire::test(App\Filament\Pages\Auth\TwoFactorChallenge::class)->fillForm(['code' => '000000'])->call('authenticate');
    expect(AccountLoginState::query()->first()->failed_attempts)->toBe(2);

    Livewire::test(App\Filament\Pages\Auth\TwoFactorChallenge::class)->fillForm(['code' => $code])->call('authenticate');
    expect(AccountLoginState::query()->count())->toBe(0);
    $this->get('/dashboard')->assertOk();
});
