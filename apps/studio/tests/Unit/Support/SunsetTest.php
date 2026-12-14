<?php

use App\Crm\Support\Sunset;
use Carbon\CarbonImmutable;

// Reference values cross-checked against the NOAA solar calculator equations.
it('computes sunset to the minute', function (string $date, string $expected) {
    expect(Sunset::at(CarbonImmutable::parse($date), 52.52, 13.405)->format('H:i T'))->toBe($expected);
})->with([
    'midsummer Berlin' => ['2026-06-21', '21:33 CEST'],
    'midwinter Berlin' => ['2026-12-21', '15:54 CET'],
]);

it('has no sunset on a polar day', function () {
    expect(Sunset::at(CarbonImmutable::parse('2026-06-21'), 78.22, 15.65))->toBeNull();
});
