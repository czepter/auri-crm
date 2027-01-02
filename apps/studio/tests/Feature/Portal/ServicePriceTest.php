<?php

use App\Catalog\Models\Package;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use App\Tax\Enums\TaxCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('prices a portal service with the tax category of each position', function () {
    $this->travelTo('2026-10-15 12:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('portal_offers_enabled', true, null);
    $package = Package::factory()->create(['portal_offered' => true]);
    $package->items()->create(['title' => 'Buch', 'unit_price' => 10_000, 'tax_category' => TaxCategory::Reduced]);
    $package->items()->create(['title' => 'Druck', 'unit_price' => 20_000, 'tax_category' => TaxCategory::Reduced, 'selectable' => true, 'selected' => false]);
    $project = bookedContactProject();
    useSurface(Surface::PORTAL);

    $this->actingAs($project->primaryContact(), 'portal')
        ->get("/leistungen/{$package->public_id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('service.price', 10_700)
            ->where('service.items.1.addOnPrice', 21_400)
            ->where('vatRate', 700));
});
