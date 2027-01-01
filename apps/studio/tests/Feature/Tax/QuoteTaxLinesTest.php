<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function taxLinesQuote(array $items, array $attributes = []): Quote
{
    $quote = Quote::factory()->create(['case_id' => ClientCase::factory()->booked()->create()->id, 'status' => QuoteStatus::Draft, ...$attributes]);
    foreach ($items as $index => [$price, $rate]) {
        $quote->items()->create(['title' => "P{$index}", 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => $rate, 'sort_order' => $index]);
    }
    $quote->recalculateTotal();

    return $quote->fresh();
}

it('freezes the lines per category when the quote is sent', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $sent = app(MarkQuoteSent::class)(taxLinesQuote([[100_000, null], [10_000, 700]]), 'email');

    expect($sent->fresh()->tax_lines)->toEqual([
        ['category' => 'standard', 'rate' => 1900, 'net' => 100_000, 'vat' => 19_000],
        ['category' => 'reduced', 'rate' => 700, 'net' => 10_000, 'vat' => 700],
    ]);
});

it('freezes § 19 lines without VAT', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);

    $sent = app(MarkQuoteSent::class)(taxLinesQuote([[100_000, null], [10_000, 700]]), 'email');

    expect($sent->fresh()->tax_lines)->toEqual([
        ['category' => 'standard', 'rate' => 0, 'net' => 100_000, 'vat' => 0],
        ['category' => 'reduced', 'rate' => 0, 'net' => 10_000, 'vat' => 0],
    ]);
});

it('freezes the chosen amount when a configurable quote is accepted', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    $quote = taxLinesQuote([[100_000, null]], ['pricing_mode' => PricingMode::Choice]);
    $extra = $quote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 20_000, 'sort_order' => 1, 'selectable' => true, 'selected' => false]);
    $quote->recalculateTotal();
    $sent = app(MarkQuoteSent::class)($quote->fresh(), 'email');

    app(AcceptQuote::class)($sent->fresh(), Contact::factory()->create(), null, selectedItemIds: [$extra->public_id]);

    expect($sent->fresh()->tax_lines)->toEqual([['category' => 'standard', 'rate' => 1900, 'net' => 120_000, 'vat' => 22_800]]);
});
