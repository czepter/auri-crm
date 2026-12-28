<?php

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the no-permission Inertia state for roles without ManageSettings while keeping write guards strict (818-D3)', function (StaffRole $role) {
    $user = staffMember($role);
    $beforeDays = StudioSettings::current()->payment_term_days;

    foreach (['/einstellungen', '/einstellungen/zahlung', '/einstellungen/portal', '/einstellungen/nummernkreise', '/einstellungen/studio-loeschen'] as $path) {
        $response = $this->actingAs($user, 'staff')->get($path)->assertNotFound();
        $page = $response->viewData('page');

        expect($page['component'])->toBe('Error')
            ->and($page['props']['forbidden'])->toBeTrue()
            ->and($page['props']['area'])->toBe('settings')
            ->and($page['props'])->not->toHaveKeys(['settings', 'areas', 'missing', 'ranges', 'counts']);
    }

    $teamResponse = $this->actingAs($user, 'staff')->get('/team')->assertForbidden();
    $teamPage = $teamResponse->viewData('page');

    expect($teamPage['component'])->toBe('Error')
        ->and($teamPage['props']['forbidden'])->toBeTrue()
        ->and($teamPage['props']['area'])->toBe('team')
        ->and($teamPage['props'])->not->toHaveKeys(['staff', 'invitations']);

    $this->actingAs($user, 'staff')
        ->patch('/einstellungen/zahlung', ['payment_term_days' => 99, 'deposit_percentage' => 50])
        ->assertNotFound();

    $this->actingAs($user, 'staff')
        ->post('/einstellungen/studio-loeschen', ['code' => '123456'])
        ->assertNotFound();

    StudioSettings::forgetCurrent();
    expect(StudioSettings::current()->payment_term_days)->toBe($beforeDays)
        ->and(StudioSettings::current()->deletion_requested_at)->toBeNull();
})->with([
    StaffRole::Manager,
    StaffRole::Contributor,
    StaffRole::Reader,
]);

it('marks a genuine missing admin resource for an admin as not-found rather than forbidden', function () {
    $admin = staffMember(StaffRole::Admin);

    $page = $this->actingAs($admin, 'staff')
        ->get('/kontakte/nicht-vorhanden')
        ->assertNotFound()
        ->viewData('page');

    expect($page['component'])->toBe('Error')
        ->and($page['props']['forbidden'])->toBeFalse();

    $this->actingAs($admin, 'staff')
        ->get('/einstellungen/gibts-nicht')
        ->assertNotFound();
});
