<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function () {
    RateLimiter::clear('staff-login|127.0.0.1');
    RateLimiter::clear('staff-login-account|owner@studio.test');
});

it('signs in a user without mfa and sends an mfa user to the challenge without a session', function () {
    $plain = User::factory()->create(['email' => 'plain@studio.test', 'password' => 'correct-horse']);
    User::factory()->withMfa()->create(['email' => 'mfa@studio.test', 'password' => 'correct-horse']);

    $this->post('/login', ['email' => 'mfa@studio.test', 'password' => 'correct-horse'])
        ->assertRedirect('/auth/mfa');
    $this->assertGuest('staff');

    $this->post('/login', ['email' => 'plain@studio.test', 'password' => 'correct-horse'])
        ->assertRedirect('/');
    $this->assertAuthenticatedAs($plain, 'staff');
});

it('returns an identical error for a wrong password and an unknown account', function () {
    User::factory()->create(['email' => 'owner@studio.test', 'password' => 'correct-horse']);

    $this->from('/login')
        ->post('/login', ['email' => 'owner@studio.test', 'password' => 'nope'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => __('auth.failed')]);

    RateLimiter::clear('staff-login|127.0.0.1');

    $this->from('/login')
        ->post('/login', ['email' => 'ghost@studio.test', 'password' => 'nope'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => __('auth.failed')]);
});

it('throttles repeated failures from one address', function () {
    User::factory()->create(['email' => 'owner@studio.test', 'password' => 'correct-horse']);

    foreach (range(1, 5) as $attempt) {
        $this->from('/login')->post('/login', [
            'email' => 'owner@studio.test',
            'password' => 'nope',
        ])->assertSessionHasErrors('email');
    }

    $this->from('/login')->post('/login', [
        'email' => 'owner@studio.test',
        'password' => 'correct-horse',
    ])->assertSessionHasErrors('email');

    $message = session('errors')->first('email');

    expect($message)->toStartWith('Zu viele Anmeldeversuche.')
        ->and($message)->not->toBe(__('auth.failed'));

    $this->assertGuest('staff');
    expect(AuditLog::where('event', 'staff.login.throttled')->count())->toBe(1);
});

it('audits logins and signout without storing the password', function () {
    $user = User::factory()->create(['email' => 'owner@studio.test', 'password' => 'correct-horse']);

    $this->post('/login', ['email' => 'owner@studio.test', 'password' => 'nope']);
    $this->post('/login', ['email' => 'owner@studio.test', 'password' => 'correct-horse']);
    $this->post('/logout')->assertRedirect('/login');

    $this->assertGuest('staff');
    expect(AuditLog::orderBy('id')->pluck('event')->all())->toBe(['staff.login.failed', 'staff.login.succeeded', 'staff.logout'])
        ->and(AuditLog::all()->pluck('context')->flatten()->all())->not->toContain('correct-horse');
});

it('throttles repeated failures against one account across rotating IPs', function () {
    User::factory()->create(['email' => 'owner@studio.test', 'password' => 'correct-horse']);

    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.9.0.{$i}"])
            ->from('/login')
            ->post('/login', ['email' => 'Owner@Studio.test', 'password' => 'nope'])
            ->assertSessionHasErrors('email');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.0.99'])
        ->from('/login')
        ->post('/login', ['email' => 'owner@studio.test', 'password' => 'correct-horse'])
        ->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toStartWith('Zu viele Anmeldeversuche.');
    $this->assertGuest('staff');
});
