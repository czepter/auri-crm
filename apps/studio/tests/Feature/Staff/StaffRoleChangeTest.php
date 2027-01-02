<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Staff\Actions\ChangeStaffRole;
use App\Staff\Notifications\StaffAdminGranted;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('rejects role changes from roles without ManageStaff', function (StaffRole $role) {
    $actor = staffMember($role);
    $target = staffMember(StaffRole::Contributor);

    $this->actingAs($actor, 'staff')
        ->patch("/team/{$target->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertForbidden();

    expect($target->fresh()->role)->toBe(StaffRole::Contributor)
        ->and(AuditLog::where('event', 'staff.role_changed')->exists())->toBeFalse();
})->with([
    StaffRole::Manager,
    StaffRole::Contributor,
    StaffRole::Reader,
]);

it('changes another member role, syncs permissions, audits the change and exposes team metadata', function () {
    $admin = staffMember(StaffRole::Admin);
    $member = staffMember(StaffRole::Contributor);

    StaffInvitation::create([
        'email' => 'morgen@nordlicht.test',
        'name' => 'Mara Brandt',
        'role' => StaffRole::Contributor,
        'token_hash' => StaffInvitation::hash('expiring-soon'),
        'expires_at' => now()->addHours(18),
        'invited_by_id' => $admin->id,
    ]);

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$member->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertRedirect();

    $member->refresh();

    expect($member->role)->toBe(StaffRole::Manager)
        ->and($member->hasRole(StaffRole::Manager->value))->toBeTrue()
        ->and($member->can(Capability::ManageContacts->value))->toBeTrue()
        ->and($member->can(Capability::ManageSettings->value))->toBeFalse();

    $audit = AuditLog::where('event', 'staff.role_changed')->sole();
    expect($audit->subject)->toBe($member->public_id)
        ->and($audit->context)->toMatchArray(['from' => StaffRole::Contributor->value, 'to' => StaffRole::Manager->value]);

    $props = $this->actingAs($admin, 'staff')->get('/team')->assertOk()->viewData('page')['props'];
    $staffById = collect($props['staff'])->keyBy('id');

    expect(integerIdPaths($props))->toBe([])
        ->and($staffById[$admin->public_id]['isSelf'])->toBeTrue()
        ->and($staffById[$admin->public_id]['canChangeRole'])->toBeFalse()
        ->and($staffById[$member->public_id]['isSelf'])->toBeFalse()
        ->and($staffById[$member->public_id]['canChangeRole'])->toBeTrue()
        ->and($props['expiringInvitationCount'])->toBe(1)
        ->and($props['invitations'][0]['expiresSoon'])->toBeTrue();
});

it('forbids an admin from changing their own role', function () {
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$admin->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertForbidden();

    expect($admin->fresh()->role)->toBe(StaffRole::Admin);
});

it('prevents two admins from leaving the studio without any admin across tabs', function () {
    $adminA = staffMember(StaffRole::Admin);
    $adminB = staffMember(StaffRole::Admin);

    $this->actingAs($adminA, 'staff')
        ->patch("/team/{$adminB->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertRedirect();

    // Tab 2 still holds adminB's session and tries to demote adminA.
    $this->actingAs($adminB->fresh(), 'staff')
        ->patch("/team/{$adminA->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertForbidden();

    expect(User::where('role', StaffRole::Admin)->pluck('id')->all())->toBe([$adminA->id]);
});

it('returns 404 when attempting to change the role of a user in another tenant', function () {
    $admin = staffMember(StaffRole::Admin);
    $otherTenant = (string) Str::uuid();
    $foreignPublicId = strtolower(Str::random(24));

    DB::table('users')->insert([
        'tenant_id' => $otherTenant,
        'public_id' => $foreignPublicId,
        'name' => 'Fremd',
        'email' => 'fremd@other.test',
        'password' => bcrypt('secret'),
        'role' => StaffRole::Contributor->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$foreignPublicId}/rolle", ['role' => StaffRole::Admin->value])
        ->assertNotFound();

    expect(DB::table('users')->where('public_id', $foreignPublicId)->value('role'))
        ->toBe(StaffRole::Contributor->value);
});

it('revokes mcp tokens on role change and reflects the new role on the api surface', function () {
    $admin = staffMember(StaffRole::Admin);
    $otherAdmin = staffMember(StaffRole::Admin);
    $bearer = 'Bearer '.$otherAdmin->createToken('mcp', [
        Capability::ManageSettings->value,
        Capability::ManageCrew->value,
    ])->plainTextToken;

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$otherAdmin->public_id}/rolle", ['role' => StaffRole::Reader->value])
        ->assertRedirect();

    expect($otherAdmin->tokens()->where('name', 'mcp')->count())->toBe(0);

    $adminBearer = 'Bearer '.$admin->createToken('mcp', [Capability::ManageCrew->value])->plainTextToken;
    $freshReaderBearer = 'Bearer '.$otherAdmin->fresh()->createToken('mcp', [Capability::ManageSettings->value])->plainTextToken;

    useSurface(Surface::API);

    // Revoked token is rejected as unauthenticated.
    $this->withHeader('Authorization', $bearer)->getJson('/api/studio-settings')->assertUnauthorized();
    Auth::forgetGuards();
    // Even a freshly minted token cannot exceed the downgraded role's capabilities.
    $this->withHeader('Authorization', $freshReaderBearer)->getJson('/api/studio-settings')->assertForbidden();
    Auth::forgetGuards();
    // Admin API token sees the updated role on /api/staff.
    $staffList = $this->withHeader('Authorization', $adminBearer)->getJson('/api/staff')->assertOk()->json('data');
    $updated = collect($staffList)->firstWhere('id', $otherAdmin->public_id);

    expect($updated['role'])->toBe(StaffRole::Reader->value);
});

it('requires current_password when promoting a member to admin and notifies both sides', function () {
    Notification::fake();

    $admin = User::factory()->withMfa()->create([
        'role' => StaffRole::Admin,
        'password' => Hash::make('correct-horse'),
    ]);
    $member = staffMember(StaffRole::Manager);

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$member->public_id}/rolle", ['role' => StaffRole::Admin->value])
        ->assertSessionHasErrors('current_password');

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$member->public_id}/rolle", [
            'role' => StaffRole::Admin->value,
            'current_password' => 'wrong-password',
        ])
        ->assertSessionHasErrors('current_password');

    expect($member->fresh()->role)->toBe(StaffRole::Manager);
    Notification::assertNothingSent();

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$member->public_id}/rolle", [
            'role' => StaffRole::Admin->value,
            'current_password' => 'correct-horse',
        ])
        ->assertRedirect();

    expect($member->fresh()->role)->toBe(StaffRole::Admin)
        ->and(AuditLog::where('event', 'staff.role_changed')->where('subject', $member->public_id)->exists())->toBeTrue();

    Notification::assertSentTo([$admin, $member], StaffAdminGranted::class);

    $mail = new StaffAdminGranted($admin->fresh(), $member->fresh());
    expect((string) $mail->toMail($member)->render())->toContain('Admin-Rechte')
        ->and((string) $mail->toMail($admin)->render())->toContain($member->name);
});

it('does not require current_password or send admin notice for non-admin role changes', function () {
    Notification::fake();

    $admin = staffMember(StaffRole::Admin);
    $member = staffMember(StaffRole::Contributor);

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$member->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($member->fresh()->role)->toBe(StaffRole::Manager);
    Notification::assertNothingSent();
});

it('re-checks actor ManageStaff inside the row lock when actor lost admin concurrently', function () {
    $adminA = staffMember(StaffRole::Admin);
    $staleAdminB = staffMember(StaffRole::Admin);

    // Prime the cached role/permission on $staleAdminB, then demote only in the database
    // to simulate Tab 1 committing before Tab 2 acquires lockForUpdate().
    expect($staleAdminB->can(Capability::ManageStaff->value))->toBeTrue();
    DB::table('users')->where('id', $staleAdminB->id)->update(['role' => StaffRole::Manager->value]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->actingAs($staleAdminB, 'staff')
        ->patch("/team/{$adminA->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertForbidden();

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->contains(fn (string $sql) => str_contains(strtolower($sql), 'for update')))->toBeTrue()
        ->and($adminA->fresh()->role)->toBe(StaffRole::Admin);
});

it('rejects demoting the sole remaining admin inside the locked transaction', function () {
    $soleAdmin = staffMember(StaffRole::Admin);

    DB::flushQueryLog();
    DB::enableQueryLog();

    expect(fn () => app(ChangeStaffRole::class)($soleAdmin, StaffRole::Manager))
        ->toThrow(ValidationException::class, 'Mindestens ein Admin muss im Studio bleiben.');

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->contains(fn (string $sql) => str_contains(strtolower($sql), 'for update')))->toBeTrue()
        ->and($soleAdmin->fresh()->role)->toBe(StaffRole::Admin);
});

it('revokes all user tokens on role downgrade', function () {
    $admin = staffMember(StaffRole::Admin);
    $otherAdmin = staffMember(StaffRole::Admin);
    $scopes = [Capability::ManageSettings->value, Capability::ManageContacts->value];

    $mcpBearer = 'Bearer '.$otherAdmin->createToken('mcp', $scopes)->plainTextToken;
    $customBearer = 'Bearer '.$otherAdmin->createToken('custom-api', $scopes)->plainTextToken;

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$otherAdmin->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertRedirect();

    expect($otherAdmin->tokens()->count())->toBe(0);

    useSurface(Surface::API);

    foreach ([$mcpBearer, $customBearer] as $bearer) {
        Auth::forgetGuards();
        $this->withHeader('Authorization', $bearer)->getJson('/api/contacts')->assertUnauthorized();
    }
});

it('records exactly one role_changed audit entry without plaintext emails when downgrading an admin', function () {
    $admin = User::factory()->withMfa()->create([
        'role' => StaffRole::Admin,
        'email' => 'actor-admin@example.test',
    ]);
    $otherAdmin = User::factory()->withMfa()->create([
        'role' => StaffRole::Admin,
        'email' => 'target-admin@example.test',
    ]);

    $this->actingAs($admin, 'staff')
        ->patch("/team/{$otherAdmin->public_id}/rolle", ['role' => StaffRole::Manager->value])
        ->assertRedirect();

    $audit = AuditLog::where('event', 'staff.role_changed')->sole();

    expect($audit->actor_id)->toBe($admin->id)
        ->and($audit->subject)->toBe($otherAdmin->public_id)
        ->and($audit->context)->toEqual([
            'from' => StaffRole::Admin->value,
            'to' => StaffRole::Manager->value,
        ])
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('actor-admin@example.test')
        ->not->toContain('target-admin@example.test');
});
