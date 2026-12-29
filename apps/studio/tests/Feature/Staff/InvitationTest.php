<?php

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StaffInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function invite(array $overrides = []): StaffInvitation
{
    return StaffInvitation::create([
        'email' => 'nina@nordlicht.test',
        'name' => 'Nina Sturm',
        'role' => StaffRole::Contributor,
        'token_hash' => StaffInvitation::hash('raw-token'),
        'expires_at' => now()->addDays(7),
        'invited_by_id' => User::factory()->create()->id,
        ...$overrides,
    ]);
}

it('lets only a role with staff management invite', function (StaffRole $role, int $status) {
    $this->actingAs(User::factory()->withMfa()->create(['role' => $role]), 'staff')
        ->get('/team')
        ->assertStatus($status);
})->with([
    [StaffRole::Admin, 200],
    [StaffRole::Manager, 403],
    [StaffRole::Contributor, 403],
]);

it('stores the token as a hash and keeps it out of serialization and audit logs', function () {
    Notification::fake();

    $invitation = invite();
    expect($invitation->token_hash)->toBe(hash('sha256', 'raw-token'))
        ->and($invitation->fresh()->toArray())->not->toHaveKey('token_hash');

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post('/team/einladungen', [
            'email' => 'other@nordlicht.test',
            'name' => 'Other User',
            'role' => StaffRole::Contributor->value,
        ]);

    $context = AuditLog::where('event', 'staff.invited')->sole()->context;
    expect(json_encode($context))->not->toContain('token');
});

it('refuses an expired, unknown or spent token', function (callable $setup, string $token) {
    $setup();

    $this->get("/einladung/{$token}")->assertRedirect('/login');
})->with([
    'expired' => [fn () => invite(['expires_at' => now()->subDay()]), 'raw-token'],
    'unknown' => [fn () => invite(), 'not-a-token'],
    'accepted' => [fn () => invite()->forceFill(['accepted_at' => now()])->save(), 'raw-token'],
]);

it('creates the account with the invited role and signs them in directly', function () {
    invite();

    $this->post('/einladung/raw-token', [
        'password' => 'ein-sehr-langes-passwort',
        'password_confirmation' => 'ein-sehr-langes-passwort',
    ])->assertRedirect('/');

    $user = User::where('email', 'nina@nordlicht.test')->sole();

    expect($user->role)->toBe(StaffRole::Contributor)
        ->and($user->hasConfirmedMfa())->toBeFalse();
});

it('refuses to invite an address that already has an account', function () {
    Notification::fake();
    User::factory()->create(['email' => 'nina@nordlicht.test']);

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post('/team/einladungen', [
            'email' => 'nina@nordlicht.test',
            'name' => 'Nina Sturm',
            'role' => StaffRole::Contributor->value,
        ])->assertSessionHasErrors('email');
});

it('replaces a live invitation and invalidates the old link', function () {
    Notification::fake();
    invite();

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post('/team/einladungen', [
            'email' => 'nina@nordlicht.test',
            'name' => 'Nina Sturm',
            'role' => StaffRole::Contributor->value,
        ]);

    expect(StaffInvitation::count())->toBe(1);

    auth('staff')->logout();
    $this->get('/einladung/raw-token')->assertRedirect('/login');
});

it('stops a revoked invitation from being accepted', function () {
    $invitation = invite();

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->delete("/team/einladungen/{$invitation->public_id}")
        ->assertRedirect();

    auth('staff')->logout();

    $this->post('/einladung/raw-token', [
        'password' => 'ein-sehr-langes-passwort',
        'password_confirmation' => 'ein-sehr-langes-passwort',
    ])->assertRedirect('/login');

    expect(User::where('email', 'nina@nordlicht.test')->exists())->toBeFalse();
});

it('keeps resend and link behind staff management', function (string $route) {
    $invitation = invite();

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Manager]), 'staff')
        ->post("/team/einladungen/{$invitation->public_id}/{$route}")
        ->assertForbidden();
})->with(['erneut', 'link']);

it('B-3: requires current_password when inviting an admin or issuing an admin invitation link', function () {
    Notification::fake();

    $admin = User::factory()->withMfa()->create([
        'role' => StaffRole::Admin,
        'password' => Hash::make('correct-horse'),
    ]);

    // Inviting an Admin without password or with wrong password fails validation.
    $this->actingAs($admin, 'staff')
        ->post('/team/einladungen', [
            'email' => 'neu-admin@nordlicht.test',
            'name' => 'Neuer Admin',
            'role' => StaffRole::Admin->value,
        ])
        ->assertSessionHasErrors('current_password');

    $this->actingAs($admin, 'staff')
        ->post('/team/einladungen', [
            'email' => 'neu-admin@nordlicht.test',
            'name' => 'Neuer Admin',
            'role' => StaffRole::Admin->value,
            'current_password' => 'wrong',
        ])
        ->assertSessionHasErrors('current_password');

    expect(StaffInvitation::where('email', 'neu-admin@nordlicht.test')->exists())->toBeFalse();

    // With correct password it succeeds.
    $this->actingAs($admin, 'staff')
        ->post('/team/einladungen', [
            'email' => 'neu-admin@nordlicht.test',
            'name' => 'Neuer Admin',
            'role' => StaffRole::Admin->value,
            'current_password' => 'correct-horse',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $adminInvite = StaffInvitation::where('email', 'neu-admin@nordlicht.test')->sole();

    // Issuing a plaintext link for an Admin invitation also requires current_password.
    $this->actingAs($admin, 'staff')
        ->post("/team/einladungen/{$adminInvite->public_id}/link")
        ->assertSessionHasErrors('current_password');

    $this->actingAs($admin, 'staff')
        ->post("/team/einladungen/{$adminInvite->public_id}/link", ['current_password' => 'correct-horse'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('secret');

    // Non-admin invitation link still works without current_password.
    $contribInvite = invite(['role' => StaffRole::Contributor]);
    $this->actingAs($admin, 'staff')
        ->post("/team/einladungen/{$contribInvite->public_id}/link")
        ->assertSessionHasNoErrors()
        ->assertSessionHas('secret');
});
