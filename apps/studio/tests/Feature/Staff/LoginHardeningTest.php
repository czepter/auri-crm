<?php

use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Integration\Models\ApiToken;
use App\Models\User;
use App\Models\UserEmailChange;
use App\Portal\Models\ClientAccess;
use App\Support\OAuthAuthorizationCode;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

const HARDENING_PASSWORD = 'correct-horse';

function hardeningUser(array $attributes = []): User
{
    return User::factory()->create(['email' => 'owner@studio.test', 'password' => HARDENING_PASSWORD, ...$attributes]);
}

function hardeningSession(int $userId, string $id, string $guardKey): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $userId,
        'payload' => base64_encode(serialize([$guardKey => $userId])),
        'last_activity' => now()->timestamp,
    ]);
}

/** A login attempt from an address of its own, so only the account counter fills. */
function loginFrom(string $ip, string $password, string $email = 'owner@studio.test')
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->from('/login')
        ->post('/login', ['email' => $email, 'password' => $password]);
}

function fillAccount(string $email = 'owner@studio.test'): void
{
    foreach (range(1, 10) as $i) {
        loginFrom("198.51.100.{$i}", 'nope', $email)->assertSessionHasErrors(['email' => __('auth.failed')]);
    }
}

function throttled(): bool
{
    return str_starts_with((string) session('errors')?->first('email'), 'Zu viele Anmeldeversuche.');
}

function deviceCookie(User $user): array
{
    return ['staff_device_'.$user->public_id => $user->fresh()->credentialStamp()];
}

function changePassword(User $user)
{
    return test()->actingAs($user, 'staff')->put('/profil/passwort', [
        'current_password' => HARDENING_PASSWORD,
        'password' => 'new-password-42',
        'password_confirmation' => 'new-password-42',
    ]);
}

function resetPassword(User $user)
{
    return test()->post('/passwort/neu', [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'new-password-42',
        'password_confirmation' => 'new-password-42',
    ]);
}

it('encrypts history and clears it on the sign-in screen', function () {
    $user = hardeningUser();

    $page = $this->actingAs($user, 'staff')->get('/profil')->viewData('page');
    expect($page['encryptHistory'] ?? false)->toBeTrue();

    $this->post('/logout')->assertRedirect('/login');
    expect($this->get('/login')->viewData('page')['clearHistory'] ?? false)->toBeTrue();
});

it('clears history in the portal when a session ends', function () {
    useSurface(Surface::PORTAL);
    $contact = Contact::factory()->create();

    expect($this->get('/anmelden')->viewData('page'))
        ->toMatchArray(['encryptHistory' => true, 'clearHistory' => true]);

    $this->actingAs($contact, 'portal')->withSession(['portal_session_started_at' => now()->subHour()->timestamp]);
    $contact->forceFill(['sessions_valid_from' => now()])->save();
    expect($this->get('/impressum')->viewData('page')['clearHistory'] ?? false)->toBeTrue();
});

dataset('password paths', ['change' => ['changePassword'], 'reset' => ['resetPassword']]);

it('ends every other access of the account', function (string $path) {
    $user = hardeningUser();
    $other = staffMember();
    $staff = Auth::guard('staff')->getName();

    hardeningSession($user->id, 'old-device', $staff);
    hardeningSession($user->id, 'portal-same-number', 'login_portal_x');
    hardeningSession($other->id, 'colleague', $staff);

    $remember = tap('old-remember', fn (string $token) => $user->forceFill(['remember_token' => $token])->save());
    $user->carddavSecret();
    $user->createToken('mcp', [Capability::ManageContacts->value]);
    $studioToken = ApiToken::factory()->create(['user_id' => $user->id]);
    UserEmailChange::create(['user_id' => $user->id, 'new_email' => 'attacker@example.test', 'token_hash' => UserEmailChange::hash('x'), 'expires_at' => now()->addDay()]);

    $path($user)->assertRedirect();

    $fresh = $user->fresh();
    expect(DB::table('sessions')->whereIn('id', ['old-device', 'portal-same-number', 'colleague'])->orderBy('id')->pluck('id')->all())
        ->toBe(['colleague', 'portal-same-number'])
        ->and($fresh->remember_token)->not->toBe($remember)
        ->and($fresh->carddav_secret)->toBeNull()
        ->and($fresh->tokens()->count())->toBe(0)
        ->and(UserEmailChange::query()->live()->count())->toBe(0)
        ->and($studioToken->fresh()->isRevoked())->toBeFalse();
})->with('password paths');

it('drops an open reset link on a password change', function () {
    $user = hardeningUser();
    $token = Password::broker()->createToken($user);

    changePassword($user);

    expect(Password::broker()->tokenExists($user->fresh(), $token))->toBeFalse();
});

it('refuses a second factor prompt opened with the old password', function () {
    $user = User::factory()->withMfa()->create(['email' => 'owner@studio.test', 'password' => HARDENING_PASSWORD, 'mfa_recovery_codes' => ['aaaaa-bbbbb']]);

    loginFrom('198.51.100.1', HARDENING_PASSWORD)->assertRedirect('/auth/mfa');
    $user->forceFill(['password' => 'new-password-42'])->save();

    $this->post('/auth/mfa', ['code' => 'aaaaa-bbbbb'])->assertRedirect('/login');
    $this->assertGuest('staff');
});

it('refuses an oauth code consented before the password changed', function () {
    $user = hardeningUser();
    $verifier = str_repeat('v', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $client = config('mcp_oauth.client_id');
    $redirect = config('mcp_oauth.redirect_uris')[0];
    $code = OAuthAuthorizationCode::issue($user, $client, $redirect, $challenge, [Capability::ManageContacts->value]);

    $user->forceFill(['password' => 'new-password-42'])->save();

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code,
        'redirect_uri' => $redirect, 'code_verifier' => $verifier,
    ])->assertStatus(400);

    expect($user->tokens()->count())->toBe(0);
});

it('throttles an account across addresses, then lets it back in', function () {
    $user = hardeningUser();
    fillAccount();

    loginFrom('203.0.113.9', HARDENING_PASSWORD);
    expect(throttled())->toBeTrue();
    $this->assertGuest('staff');

    $this->travel(16)->minutes();
    loginFrom('203.0.113.9', HARDENING_PASSWORD)->assertRedirect('/');
    $this->assertAuthenticatedAs($user, 'staff');
});

it('answers the same for an address without an account and ignores its case', function () {
    fillAccount('ghost@studio.test');

    loginFrom('203.0.113.9', 'nope', 'Ghost@Studio.test');

    expect(throttled())->toBeTrue();
});

it('lets a known device in while strangers fill the account counter', function () {
    $user = hardeningUser();

    loginFrom('203.0.113.9', HARDENING_PASSWORD)->assertCookie('staff_device_'.$user->public_id, $user->fresh()->credentialStamp());
    $this->post('/logout');
    fillAccount();

    $this->withCookies(deviceCookie($user));
    loginFrom('203.0.113.9', HARDENING_PASSWORD)->assertRedirect('/');
    $this->assertAuthenticatedAs($user, 'staff');
});

it('does not trust a cookie of another account or from before a password change', function () {
    $user = hardeningUser();
    $stale = deviceCookie($user);
    $user->forceFill(['password' => HARDENING_PASSWORD.'-2'])->save();
    fillAccount();

    foreach ([$stale, deviceCookie(staffMember())] as $cookies) {
        $this->withCookies($cookies);
        loginFrom('203.0.113.9', HARDENING_PASSWORD.'-2');
        expect(throttled())->toBeTrue();
    }
});

it('limits a known device of its own', function () {
    $user = hardeningUser();
    $this->withCookies(deviceCookie($user));

    foreach (range(1, 5) as $i) {
        loginFrom("198.51.100.{$i}", 'nope');
    }
    loginFrom('203.0.113.9', HARDENING_PASSWORD);

    expect(throttled())->toBeTrue();
});

it('makes the device that reset the password a known one', function () {
    $user = hardeningUser();
    fillAccount();

    $response = resetPassword($user);

    $response->assertCookie('staff_device_'.$user->public_id, $user->fresh()->credentialStamp());
    loginFrom('203.0.113.9', 'new-password-42')->assertRedirect('/');
});

it('throttles second factor guesses per account, except on a known device', function () {
    $user = User::factory()->withMfa()->create(['email' => 'owner@studio.test', 'password' => HARDENING_PASSWORD, 'mfa_recovery_codes' => ['aaaaa-bbbbb']]);
    loginFrom('203.0.113.9', HARDENING_PASSWORD)->assertRedirect('/auth/mfa');

    $guess = fn (string $ip, string $code) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->from('/auth/mfa')->post('/auth/mfa', ['code' => $code]);

    foreach (range(1, 10) as $i) {
        $guess("198.51.100.{$i}", '000000x');
    }
    $guess('203.0.113.9', 'aaaaa-bbbbb')->assertSessionHasErrors('code');
    $this->assertGuest('staff');

    $this->withCookies(deviceCookie($user));
    $guess('203.0.113.9', 'aaaaa-bbbbb')->assertRedirect('/');
    $this->assertAuthenticatedAs($user, 'staff');
});

it('forbids caching signed-in pages, and only those', function () {
    $user = hardeningUser();

    expect($this->get('/login')->headers->get('Cache-Control'))->not->toContain('no-store');

    $this->actingAs($user, 'staff');
    expect($this->get('/profil')->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->get('/kontakte/gibt-es-nicht')->headers->get('Cache-Control'))->toContain('no-store');

    useSurface(Surface::PORTAL);
    $this->actingAs(Contact::factory()->create(), 'portal')->withSession(['portal_session_started_at' => now()->timestamp]);
    expect($this->get('/einstellungen')->assertOk()->headers->get('Cache-Control'))->toContain('no-store');
});

it('answers a reset for an unknown address like one with a wrong token', function () {
    $user = hardeningUser();
    $attempt = fn (string $email) => $this->post('/passwort/neu', [
        'token' => 'falsch', 'email' => $email,
        'password' => 'new-password-42', 'password_confirmation' => 'new-password-42',
    ])->assertSessionHasErrors(['email' => __('passwords.token')]);

    $attempt($user->email);
    $attempt('ghost@studio.test');
});

it('limits the reset routes per address', function (string $path) {
    $send = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->post($path, [
        'token' => 'falsch', 'email' => 'ghost@studio.test',
        'password' => 'new-password-42', 'password_confirmation' => 'new-password-42',
    ]);

    foreach (range(1, 5) as $i) {
        $send('198.51.100.1');
    }
    $send('198.51.100.1')->assertSessionHasErrors(['email' => __('passwords.throttled')]);

    $other = $send('198.51.100.2');
    expect(session('errors')?->first('email'))->not->toBe(__('passwords.throttled'));
})->with(['/passwort/vergessen', '/passwort/neu']);

it('disconnects Telegram', function (string $path) {
    $user = hardeningUser();
    $user->forceFill([
        'telegram_chat_id' => 4711, 'telegram_username' => 'altes-geraet',
        'telegram_link_token' => hash('sha256', 'offen'), 'telegram_link_expires_at' => now()->addMinutes(10),
    ])->save();

    $path($user)->assertRedirect();

    expect($user->fresh()->only(['telegram_chat_id', 'telegram_username', 'telegram_link_token', 'telegram_link_expires_at']))
        ->each->toBeNull();
})->with('password paths');

it('names the ways out of an account lock, the same with and without an account', function () {
    hardeningUser();
    $message = function (string $email) {
        fillAccount($email);
        loginFrom('203.0.113.9', 'nope', $email);

        return preg_replace('/\d+/', 'n', session('errors')->first('email'));
    };

    expect($message('owner@studio.test'))->toContain('Passwort zurücksetzen')->toContain('Passkey')
        ->toBe($message('ghost@studio.test'));
});

it('frees a locked known device with a reset', function () {
    $user = hardeningUser();
    $this->withCookies(deviceCookie($user));
    foreach (range(1, 5) as $i) {
        loginFrom("198.51.100.{$i}", 'nope');
    }

    resetPassword($user);
    $this->withCookies(deviceCookie($user));

    loginFrom('203.0.113.9', 'new-password-42')->assertRedirect('/');
});

it('ends this user\'s portal previews with the password, and no client session', function () {
    $user = hardeningUser();
    $contact = Contact::factory()->create();
    $issue = fn (User $by, string $token) => ClientAccess::create([
        'contact_id' => $contact->id, 'token_hash' => ClientAccess::hash($token),
        'expires_at' => now()->addMinutes(15), 'preview_by_id' => $by->id,
    ]);
    $issue($user, 'offen');
    $colleague = $issue(staffMember(), 'kollege');
    $issue($user, 'benutzt');

    useSurface(Surface::PORTAL);
    $this->get('/zugang/benutzt')->assertRedirect('/');
    $preview = session()->all();

    useSurface(Surface::ADMIN);
    changePassword($user);

    expect(ClientAccess::forToken('offen'))->toBeNull()
        ->and($colleague->fresh()->isLive())->toBeTrue();

    useSurface(Surface::PORTAL);
    Auth::forgetGuards();
    $this->flushSession()->withSession($preview);
    $this->get('/einstellungen')->assertRedirectContains('/anmelden');

    Auth::forgetGuards();
    $this->flushSession()->actingAs($contact, 'portal')->withSession(['portal_session_started_at' => now()->timestamp]);
    $this->get('/einstellungen')->assertOk();
});

it('keeps this device remembered after a password change', function () {
    $user = hardeningUser();
    $recaller = Auth::guard('staff')->getRecallerName();

    $response = $this->withCookie($recaller, $user->id.'|alt|'.$user->password)
        ->actingAs($user, 'staff')->put('/profil/passwort', [
            'current_password' => HARDENING_PASSWORD,
            'password' => 'new-password-42', 'password_confirmation' => 'new-password-42',
        ]);

    expect($response->getCookie($recaller)?->getValue())->toStartWith($user->id.'|'.$user->fresh()->remember_token.'|');
});

it('does not start remembering a device that did not ask for it', function () {
    $user = hardeningUser();

    changePassword($user)->assertCookieMissing(Auth::guard('staff')->getRecallerName());
});
