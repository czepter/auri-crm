<?php

use App\Models\User;
use App\Notifications\StaffPasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

it('sends a reset link', function () {
    Notification::fake();
    $user = User::factory()->withMfa()->create();

    $this->post('/passwort/vergessen', ['email' => $user->email])->assertRedirect();

    Notification::assertSentTo($user, StaffPasswordReset::class);
});

it('answers the same for an address with no account', function () {
    // A differing response tells a stranger which addresses exist.
    Notification::fake();

    $known = User::factory()->create();

    $first = $this->post('/passwort/vergessen', ['email' => $known->email]);
    $second = $this->post('/passwort/vergessen', ['email' => 'niemand@nordlicht.test']);

    expect($second->getStatusCode())->toBe($first->getStatusCode())
        ->and(session('status'))->toBe(__('auth.reset_sent'));
});

it('changes the password without signing anyone in', function () {
    // The story's acceptance: a reset alone does not grant access.
    $user = User::factory()->withMfa()->create();
    $token = Password::broker()->createToken($user);

    $this->post('/passwort/neu', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'ein-ganz-neues-passwort',
        'password_confirmation' => 'ein-ganz-neues-passwort',
    ])->assertRedirect('/login');

    expect(auth('staff')->check())->toBeFalse()
        ->and(Hash::check('ein-ganz-neues-passwort', $user->fresh()->password))->toBeTrue();

    // And the protected surface is still shut.
    $this->get('/')->assertRedirect('/login');
});

it('never clears the second factor', function () {
    // A reset that unset MFA would turn "I forgot my password" into a way
    // around it — which is the one thing this flow must never become.
    $user = User::factory()->withMfa()->create();
    $secret = $user->mfa_secret;
    $token = Password::broker()->createToken($user);

    $this->post('/passwort/neu', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'ein-ganz-neues-passwort',
        'password_confirmation' => 'ein-ganz-neues-passwort',
    ]);

    $fresh = $user->fresh();

    expect($fresh->hasConfirmedMfa())->toBeTrue()
        ->and($fresh->mfa_secret)->toBe($secret);
});

it('still demands the second factor after a reset', function () {
    $user = User::factory()->withMfa()->create();
    $token = Password::broker()->createToken($user);

    $this->post('/passwort/neu', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'ein-ganz-neues-passwort',
        'password_confirmation' => 'ein-ganz-neues-passwort',
    ]);

    // The new password gets them as far as the challenge, and no further.
    $this->post('/login', ['email' => $user->email, 'password' => 'ein-ganz-neues-passwort'])
        ->assertRedirect('/auth/mfa');

    $this->get('/')->assertRedirect('/login');
});

it('refuses a spent or forged token', function () {
    $user = User::factory()->withMfa()->create();

    $this->post('/passwort/neu', [
        'token' => 'nicht-echt',
        'email' => $user->email,
        'password' => 'ein-ganz-neues-passwort',
        'password_confirmation' => 'ein-ganz-neues-passwort',
    ])->assertSessionHasErrors('email');

    expect(Hash::check('ein-ganz-neues-passwort', $user->fresh()->password))->toBeFalse();
});

it('rejects a weak password', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);

    $this->post('/passwort/neu', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'kurz',
        'password_confirmation' => 'kurz',
    ])->assertSessionHasErrors('password');
});

it('writes the reset mail in German with the reset link', function () {
    $user = User::factory()->create();

    $html = (string) (new StaffPasswordReset('tok'))->toMail($user)->render();

    expect($html)->toContain('Neues Passwort festlegen')
        ->toContain('öffne diesen Link')
        ->toContain('/passwort/neu/tok')
        ->not->toContain('Reset Password');
});

function holdPasskey(User $user): void
{
    $user->passkeys()->create(['name' => 'MacBook', 'credential_id' => 'abc'.$user->id, 'source' => '{}']);
}

function resetPasswordOf(User $user): TestResponse
{
    return test()->post('/passwort/neu', [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'ein-ganz-neues-passwort',
        'password_confirmation' => 'ein-ganz-neues-passwort',
    ]);
}

it('deletes every passkey on a reset and says they have to be set up again', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    holdPasskey($user);
    holdPasskey($other);

    resetPasswordOf($user)->assertSessionHas('status', __('auth.reset_done_passkeys'));

    expect($user->passkeys()->count())->toBe(0)
        ->and($other->passkeys()->count())->toBe(1);
});

it('says nothing about passkeys to an account that had none', function () {
    resetPasswordOf(User::factory()->create())->assertSessionHas('status', __('auth.reset_done'));
});

it('keeps the passkeys on a normal password change and confirms it', function () {
    $user = User::factory()->create(['password' => 'password']);
    holdPasskey($user);

    $this->actingAs($user, 'staff')->put('/profil/passwort', [
        'current_password' => 'password',
        'password' => 'ein-ganz-neues-passwort',
        'password_confirmation' => 'ein-ganz-neues-passwort',
    ])->assertSessionHasNoErrors()->assertSessionHas('status', __('auth.password_changed'));

    expect($user->passkeys()->count())->toBe(1);
});
