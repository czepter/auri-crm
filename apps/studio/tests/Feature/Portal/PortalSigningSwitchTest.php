<?php

use App\Crm\Models\Contact;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
});

it('keeps the signing switch across a reload', function () {
    useSurface(Surface::ADMIN);

    $contact = Contact::factory()->create();
    $staff = staffMember();

    test()->actingAs($staff, 'staff')
        ->patch("/kontakte/{$contact->public_id}/portal", ['sign_contracts' => false])
        ->assertSessionHasNoErrors();

    $props = test()->actingAs($staff, 'staff')
        ->get("/kontakte/{$contact->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($contact->fresh()->portal_overrides)->toBe(['sign_contracts' => false])
        ->and((array) $props['portalOverrides'])->toBe(['sign_contracts' => false]);
});
