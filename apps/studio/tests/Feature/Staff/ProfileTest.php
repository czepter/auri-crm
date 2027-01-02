<?php

use App\Enums\StaffRole;
use App\Models\UserEmailChange;
use App\Staff\Notifications\StaffEmailChangeConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('never writes a new e-mail before confirmation and requires current password', function () {
    Notification::fake();

    $user = staffMember();
    $user->forceFill(['email' => 'alt@studio.test', 'password' => Hash::make('correct-horse')])->save();

    $this->actingAs($user, 'staff')
        ->patch('/profil', ['name' => $user->name, 'email' => 'neu@studio.test', 'current_password' => 'falsch'])
        ->assertSessionHasErrors('current_password');

    expect(UserEmailChange::query()->count())->toBe(0);

    $this->actingAs($user, 'staff')
        ->patch('/profil', ['name' => $user->name, 'email' => 'neu@studio.test', 'current_password' => 'correct-horse'])
        ->assertRedirect();

    expect($user->fresh()->email)->toBe('alt@studio.test')
        ->and(UserEmailChange::query()->live()->where('user_id', $user->id)->count())->toBe(1);

    Notification::assertSentOnDemand(
        StaffEmailChangeConfirmation::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'neu@studio.test',
    );
});

it('moves the login once the confirmation link is followed, and spends the token', function () {
    $user = staffMember();
    $user->forceFill(['email' => 'alt@studio.test'])->save();
    $token = bin2hex(random_bytes(8));

    UserEmailChange::create([
        'user_id' => $user->id,
        'new_email' => 'neu@studio.test',
        'token_hash' => UserEmailChange::hash($token),
        'expires_at' => now()->addHour(),
    ]);

    $this->get("/profil/e-mail-bestaetigen/{$token}")->assertRedirect('/profil');
    expect($user->fresh()->email)->toBe('neu@studio.test');

    $this->get("/profil/e-mail-bestaetigen/{$token}")->assertRedirect('/login');
});

it('changes the password only against the current one and revokes tokens', function () {
    $user = staffMember();
    $user->forceFill(['password' => Hash::make('correct-horse')])->save();
    $user->createToken('mcp', ['manage_notes']);

    $this->actingAs($user, 'staff')
        ->put('/profil/passwort', [
            'current_password' => 'falsch',
            'password' => 'battery-staple-42',
            'password_confirmation' => 'battery-staple-42',
        ])
        ->assertSessionHasErrors('current_password');

    $this->actingAs($user, 'staff')
        ->put('/profil/passwort', [
            'current_password' => 'correct-horse',
            'password' => 'battery-staple-42',
            'password_confirmation' => 'battery-staple-42',
        ])
        ->assertRedirect();

    expect(Hash::check('battery-staple-42', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
});

it('restricts carddav access by role and never serialises its secret', function () {
    $this->actingAs(staffMember(StaffRole::Contributor), 'staff');
    $this->get('/profil/adressbuch')->assertForbidden();
    $this->post('/profil/adressbuch/passwort')->assertForbidden();

    $user = staffMember();
    $user->carddavSecret();
    expect($user->fresh()->toArray())->not->toHaveKey('carddav_secret');
});

it('B-7: invalidates other staff web sessions and rotates remember_token on profile password change', function () {
    $user = staffMember();
    $user->forceFill([
        'password' => Hash::make('correct-horse'),
        'remember_token' => 'old-remember-token',
    ])->save();

    $guardKey = Auth::guard('staff')->getName();
    $otherStaffSessionId = 'other-staff-session-123';
    $portalCollisionSessionId = 'portal-contact-session-456';

    DB::table(config('session.table'))->insert([
        [
            'id' => $otherStaffSessionId,
            'user_id' => $user->id,
            'ip_address' => '198.51.100.10',
            'user_agent' => 'OtherBrowser/1.0',
            'payload' => base64_encode(serialize([$guardKey => $user->id])),
            'last_activity' => now()->timestamp,
        ],
        [
            'id' => $portalCollisionSessionId,
            'user_id' => $user->id,
            'ip_address' => '198.51.100.11',
            'user_agent' => 'PortalBrowser/1.0',
            'payload' => base64_encode(serialize(['login_portal_12345' => $user->id])),
            'last_activity' => now()->timestamp,
        ],
    ]);

    $this->actingAs($user, 'staff')
        ->put('/profil/passwort', [
            'current_password' => 'correct-horse',
            'password' => 'battery-staple-42',
            'password_confirmation' => 'battery-staple-42',
        ])
        ->assertRedirect();

    expect($user->fresh()->remember_token)->not->toBe('old-remember-token')
        ->and(DB::table(config('session.table'))->where('id', $otherStaffSessionId)->exists())->toBeFalse()
        ->and(DB::table(config('session.table'))->where('id', $portalCollisionSessionId)->exists())->toBeTrue();
});
