<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

beforeEach(function () {
    RateLimiter::clear('staff-login|127.0.0.1');
    RateLimiter::clear('staff-mfa|127.0.0.1');
});

it('confirms enrollment with a valid code, shows recovery codes once, and rejects invalid codes', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'staff');

    $secret = $this->get('/auth/mfa/enroll')->viewData('page')['props']['secret'];

    $this->from('/auth/mfa/enroll')
        ->post('/auth/mfa/confirm', ['code' => '000000'])
        ->assertSessionHasErrors(['code' => __('auth.mfa_invalid')]);
    expect($user->fresh()->hasConfirmedMfa())->toBeFalse();

    $this->post('/auth/mfa/confirm', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertRedirect('/auth/mfa/recovery-codes');

    $this->get('/auth/mfa/recovery-codes')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Auth/RecoveryCodes')->has('codes', 8));

    expect($user->fresh()->hasConfirmedMfa())->toBeTrue();
    $this->get('/auth/mfa/recovery-codes')->assertRedirect('/');
});

it('completes login with a valid totp code and rejects an invalid one', function () {
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->withMfa()->create(['mfa_secret' => $secret]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('/auth/mfa');

    $this->from('/auth/mfa')
        ->post('/auth/mfa', ['code' => '000000'])
        ->assertSessionHasErrors(['code' => __('auth.mfa_invalid')]);
    $this->assertGuest('staff');

    $this->post('/auth/mfa', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertRedirect('/');
    $this->assertAuthenticatedAs($user, 'staff');
});

it('refuses the challenge page and verify route without a pending login', function () {
    $this->get('/auth/mfa')->assertRedirect('/login');
    $this->post('/auth/mfa', ['code' => '123456'])->assertRedirect('/login');
});

it('throttles repeated code guesses', function () {
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->withMfa()->create(['mfa_secret' => $secret]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    foreach (range(1, 5) as $attempt) {
        $this->from('/auth/mfa')
            ->post('/auth/mfa', ['code' => '000000'])
            ->assertSessionHasErrors('code');
    }

    $this->from('/auth/mfa')
        ->post('/auth/mfa', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertSessionHasErrors('code');

    expect(session('errors')->first('code'))
        ->toStartWith('Zu viele Anmeldeversuche.')
        ->not->toBe(__('auth.mfa_invalid'));

    $this->assertGuest('staff');
});

it('accepts a recovery code once and then invalidates it', function () {
    $user = User::factory()->withMfa()->create(['mfa_recovery_codes' => ['rescue-me']]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    $this->post('/auth/mfa', ['code' => 'rescue-me'])->assertRedirect('/');

    expect($user->fresh()->mfa_recovery_codes)->toBe([]);
    expect(AuditLog::where('event', 'staff.mfa.recovery_code_used')->count())->toBe(1);
});

it('throttles MFA guesses per pending user even when the attacker rotates IPs', function () {
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->withMfa()->create(['mfa_secret' => $secret]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.8.0.{$i}"])
            ->from('/auth/mfa')
            ->post('/auth/mfa', ['code' => '000000'])
            ->assertSessionHasErrors('code');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.8.0.99'])
        ->from('/auth/mfa')
        ->post('/auth/mfa', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertSessionHasErrors('code');

    expect(session('errors')->first('code'))->toStartWith('Zu viele Anmeldeversuche.');
    $this->assertGuest('staff');
});

it('rejects replaying an already-used TOTP code within its window even when app.e2e_now is configured', function () {
    config(['app.e2e_now' => '2026-09-15T10:00:00Z']);
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->withMfa()->create(['mfa_secret' => $secret]);
    $otp = (new Google2FA)->getCurrentOtp($secret);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/auth/mfa');
    $this->post('/auth/mfa', ['code' => $otp])->assertRedirect('/');
    $this->assertAuthenticatedAs($user, 'staff');

    $this->post('/logout')->assertRedirect('/login');

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/auth/mfa');
    $this->from('/auth/mfa')
        ->post('/auth/mfa', ['code' => $otp])
        ->assertSessionHasErrors(['code' => __('auth.mfa_invalid')]);
    $this->assertGuest('staff');
});
