<?php

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Staff\Notifications\StaffOwnershipTransferred;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function owner(): User
{
    return User::factory()->withMfa()->create(['role' => StaffRole::Admin, 'password' => Hash::make('correct-horse')]);
}

it('hands the role over and leaves exactly one owner', function () {
    Notification::fake();

    $owner = owner();
    $nina = staffMember(StaffRole::Contributor);

    $this->actingAs($owner, 'staff')
        ->post("/team/{$nina->public_id}/inhaber", ['current_password' => 'correct-horse'])
        ->assertRedirect();

    expect(User::where('role', StaffRole::Admin)->pluck('id')->all())->toBe([$nina->id])
        ->and($owner->fresh()->role)->toBe(StaffRole::Manager)
        ->and(AuditLog::where('event', 'staff.ownership_transferred')->count())->toBe(1);

    Notification::assertSentTo([$owner, $nina], StaffOwnershipTransferred::class);
});

it('revokes the previous owner\'s mcp tokens', function () {
    Notification::fake();

    $owner = owner();
    $owner->createToken('mcp', ['manage_settings']);
    $nina = staffMember(StaffRole::Contributor);

    $this->actingAs($owner, 'staff')
        ->post("/team/{$nina->public_id}/inhaber", ['current_password' => 'correct-horse'])
        ->assertRedirect();

    expect($owner->tokens()->count())->toBe(0);
});

it('refuses a wrong password', function () {
    $owner = owner();
    $nina = staffMember(StaffRole::Contributor);

    $this->actingAs($owner, 'staff')
        ->post("/team/{$nina->public_id}/inhaber", ['current_password' => 'wrong'])
        ->assertSessionHasErrors('current_password');

    expect($owner->fresh()->role)->toBe(StaffRole::Admin);
});

it('hides the transfer from everybody but the owner, and from the owner to themselves', function () {
    $owner = owner();
    $nina = staffMember(StaffRole::Contributor);

    $this->actingAs($nina, 'staff')
        ->post("/team/{$owner->public_id}/inhaber", ['current_password' => 'x'])
        ->assertNotFound();

    $this->actingAs($owner, 'staff')
        ->post("/team/{$owner->public_id}/inhaber", ['current_password' => 'correct-horse'])
        ->assertNotFound();

    expect($owner->fresh()->role)->toBe(StaffRole::Admin);
});

it('offers the transfer for everybody but the viewer', function () {
    $owner = owner();
    $nina = staffMember(StaffRole::Contributor);

    $staff = $this->actingAs($owner, 'staff')->get('/team')->assertOk()->viewData('page')['props']['staff'];

    expect(collect($staff)->pluck('transferable', 'id')->all())
        ->toEqual([$owner->public_id => false, $nina->public_id => true]);
});

it('tells each side of the transfer something different', function () {
    $owner = owner();
    $nina = staffMember(StaffRole::Contributor);
    $owner->role = StaffRole::Manager;
    $mail = new StaffOwnershipTransferred($owner, $nina);

    expect((string) $mail->toMail($nina)->render())->toContain('hat dir die Inhaberschaft')
        ->and((string) $mail->toMail($owner)->render())->toContain('bist jetzt Manager');
});

it('rejects ownership transfer from non-admin roles including manager and reader', function (StaffRole $role) {
    Notification::fake();

    $owner = owner();
    $caller = staffMember($role);

    $this->actingAs($caller, 'staff')
        ->post("/team/{$owner->public_id}/inhaber", ['current_password' => 'correct-horse'])
        ->assertNotFound();

    expect($owner->fresh()->role)->toBe(StaffRole::Admin)
        ->and($caller->fresh()->role)->toBe($role);
    Notification::assertNothingSent();
})->with([
    StaffRole::Manager,
    StaffRole::Contributor,
    StaffRole::Reader,
]);

it('rejects ownership transfer to a user in another tenant', function () {
    Notification::fake();

    $owner = owner();
    $foreignPublicId = strtolower(Str::random(24));

    DB::table('users')->insert([
        'tenant_id' => (string) Str::uuid(),
        'public_id' => $foreignPublicId,
        'name' => 'Fremder Nutzer',
        'email' => 'fremd-owner@other.test',
        'password' => Hash::make('secret'),
        'role' => StaffRole::Contributor->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($owner, 'staff')
        ->post("/team/{$foreignPublicId}/inhaber", ['current_password' => 'correct-horse'])
        ->assertNotFound();

    expect($owner->fresh()->role)->toBe(StaffRole::Admin)
        ->and(DB::table('users')->where('public_id', $foreignPublicId)->value('role'))
        ->toBe(StaffRole::Contributor->value);
    Notification::assertNothingSent();
});
