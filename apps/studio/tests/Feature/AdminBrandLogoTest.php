<?php

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
    Storage::fake('documents');
    StudioSettings::current()->update(['onboarding_completed_at' => now()]);
    StudioSettings::forgetCurrent();
});

it('shares brandLogo as null when the studio has no logo', function () {
    $staff = staffMember(StaffRole::Admin);

    $this->actingAs($staff, 'staff')
        ->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('brandLogo', null));

    $this->actingAs($staff, 'staff')
        ->get('/einstellungen/logo')
        ->assertNotFound();
});

it('shares brandLogo and serves the logo to any authenticated staff member when configured', function (string $role) {
    Storage::disk('documents')->put('logos/studio.png', 'our-logo-bytes');
    StudioSettings::current()->update(['logo_path' => 'logos/studio.png']);
    StudioSettings::forgetCurrent();

    $staff = staffMember(StaffRole::from($role));

    $this->actingAs($staff, 'staff')
        ->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('brandLogo', '/einstellungen/logo'));

    $response = $this->actingAs($staff, 'staff')->get('/einstellungen/logo');
    $response->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->streamedContent())->toBe('our-logo-bytes');
})->with([StaffRole::Admin->value, StaffRole::Contributor->value, StaffRole::Reader->value]);

it('does not share or serve another tenant logo', function () {
    $otherTenant = '00000000-0000-4000-8000-00000000dead';
    Storage::disk('documents')->put('logos/other.png', 'other-tenant-bytes');

    DB::table('studio_settings')->insert([
        'tenant_id' => $otherTenant,
        'public_id' => strtolower(Str::random(24)),
        'display_name' => 'Fremdes Studio',
        'logo_path' => 'logos/other.png',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    StudioSettings::forgetCurrent();

    $staff = staffMember(StaffRole::Admin);

    $this->actingAs($staff, 'staff')
        ->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('brandLogo', null));

    $this->actingAs($staff, 'staff')
        ->get('/einstellungen/logo')
        ->assertNotFound();

    // Even when our tenant also has a logo, only our tenant's file is served.
    Storage::disk('documents')->put('logos/ours.png', 'our-tenant-bytes');
    StudioSettings::current()->update(['logo_path' => 'logos/ours.png']);
    StudioSettings::forgetCurrent();

    $response = $this->actingAs($staff, 'staff')->get('/einstellungen/logo');
    $response->assertOk();
    expect($response->streamedContent())->toBe('our-tenant-bytes');
});

it('omits brandLogo for unauthenticated visitors', function () {
    staffMember(StaffRole::Admin);
    Storage::disk('documents')->put('logos/studio.png', 'our-logo-bytes');
    StudioSettings::current()->update(['logo_path' => 'logos/studio.png']);
    StudioSettings::forgetCurrent();

    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('brandLogo', null));

    $this->get('/einstellungen/logo')->assertRedirect('/login');
});
