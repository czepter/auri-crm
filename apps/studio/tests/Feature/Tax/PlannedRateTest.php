<?php

use App\Enums\StaffRole;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('dates each rate on its own and shows what is planned', function () {
    $this->travelTo('2026-08-20 10:00:00');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $save = fn (array $body) => $this->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_rate_reduced' => 700, ...$body])->assertSessionHasNoErrors();

    $save(['vat_rate' => 2100, 'vat_valid_from' => '2026-10-01']);
    $save(['vat_rate_reduced' => 500, 'vat_valid_from' => '2026-11-01']);

    $at = fn (TaxCategory $category, string $day) => TaxRates::at($category, CarbonImmutable::parse($day));
    expect([$at(TaxCategory::Standard, '2026-12-01'), $at(TaxCategory::Reduced, '2026-10-31'), $at(TaxCategory::Reduced, '2026-11-01')])
        ->toBe([2100, 700, 500]);

    $this->get('/einstellungen/allgemein')->assertInertia(fn (Assert $page) => $page
        ->where('settings.vatRate', 1900)
        ->where('reducedRate', 700)
        ->where('plannedRates', [
            ['category' => 'standard', 'rate' => 2100, 'validFrom' => '2026-10-01'],
            ['category' => 'reduced', 'rate' => 500, 'validFrom' => '2026-11-01'],
        ]));
});
