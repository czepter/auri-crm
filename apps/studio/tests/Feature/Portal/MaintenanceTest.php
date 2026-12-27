<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
});

it('shows the closure message and no project data to an authenticated client while maintenance is on', function () {
    StudioSettings::query()->update([
        'portal_maintenance_enabled' => true,
        'portal_maintenance_message' => 'Wir sind kurz nicht erreichbar.',
    ]);

    $project = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Hochzeit Geheim GmbH']);
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $response = $this->actingAs($contact, 'portal')->get("/projekte/{$project->public_id}")->assertOk();

    $props = $response->viewData('page')['props'];
    expect($props['component'] ?? $response->viewData('page')['component'])->toBe('Maintenance');
    expect($props['message'])->toBe('Wir sind kurz nicht erreichbar.');

    // No project, quote, contract or payment data anywhere in the response.
    expect($response->getContent())
        ->not->toContain('Hochzeit Geheim GmbH')
        ->not->toContain('Lena Meier');
});

it('still reaches the impressum while maintenance is on', function () {
    StudioSettings::query()->update(['portal_maintenance_enabled' => true]);

    $this->get('/impressum')->assertOk();
});

it('leaves the admin surface untouched by the portal maintenance switch', function () {
    StudioSettings::query()->update(['portal_maintenance_enabled' => true]);

    useSurface(Surface::ADMIN);

    $owner = staffMember(StaffRole::Admin);
    $page = $this->actingAs($owner, 'staff')->get('/einstellungen/allgemein')->assertOk()->viewData('page');

    expect($page['component'])->toBe('Settings/Index');
});
