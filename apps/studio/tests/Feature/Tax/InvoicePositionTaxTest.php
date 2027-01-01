<?php

use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Settings\Actions\UpdateStudioSetting;
use App\Tax\Enums\TaxCategory;
use App\Tax\Models\TaxRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/** @return array<int, int> rate => VAT of the issued invoice, and its lines add up */
function issuedVat(Invoice $invoice): array
{
    $invoice = $invoice->fresh(['items.installment', 'installments', 'case', 'contact']);
    $head = collect(InvoiceFigures::forInvoice($invoice)->rates);
    $lines = $invoice->items->flatMap(fn ($item) => $item->tax_lines ?? []);

    foreach ($head as $line) {
        expect($lines->where('rate', $line['rate'])->sum('vat'))->toBe($line['vat'])
            ->and($lines->where('rate', $line['rate'])->sum('net'))->toBe($line['net']);
    }

    return $head->pluck('vat', 'rate')->all();
}

it('C1 states every rate cumulatively over both rates of a mixed quote', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000, 'reduced' => 10_000], [55_000, 55_000]);

    expect(issuedVat(app(IssueInvoice::class)($first)))->toBe([1900 => 7983, 700 => 327])
        ->and(issuedVat(app(IssueInvoice::class)($second)))->toBe([1900 => 7983, 700 => 327]);
});

it('C2 closes the second rate on the cent', function () {
    [$first, $second] = taxedPlan(['standard' => 10_000], [5_000, 5_000]);

    expect(issuedVat(app(IssueInvoice::class)($first)))->toBe([1900 => 798])
        ->and(issuedVat(app(IssueInvoice::class)($second)))->toBe([1900 => 799]);
});

it('C3 and C4 add up over three rates issued out of order', function () {
    [$first, $second, $third] = taxedPlan(['standard' => 10_000], [3_333, 3_333, 3_334]);

    expect(issuedVat(app(IssueInvoice::class)($second)))->toBe([1900 => 532])
        ->and(issuedVat(app(IssueInvoice::class)($first)))->toBe([1900 => 532])
        ->and(issuedVat(app(IssueInvoice::class)($third)))->toBe([1900 => 533]);
});

it('C5 carries the cent over a second rate', function () {
    [$first, $second] = taxedPlan(['standard' => 120_000], [100_000, 20_000]);

    expect(issuedVat(app(IssueInvoice::class)($first)))->toBe([1900 => 15_966])
        ->and(issuedVat(app(IssueInvoice::class)($second)))->toBe([1900 => 3_194]);
});

it('C13 corrects the deposit when the rate rises before the final invoice', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);

    expect(issuedVat(app(IssueInvoice::class)($first)))->toBe([1900 => 8_782]);

    TaxRate::create(['category' => TaxCategory::Standard, 'rate' => 1900, 'valid_from' => '1970-01-01']);
    TaxRate::create(['category' => TaxCategory::Standard, 'rate' => 2100, 'valid_from' => '2026-08-21']);
    $this->travelTo('2026-08-22 10:00:00');

    expect(issuedVat(app(IssueInvoice::class)($second)))->toBe([2100 => 8_573]);
});

it('keeps the figures of an issued invoice when a rate changes afterwards', function () {
    [$first] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $invoice = app(IssueInvoice::class)($first);
    $head = $invoice->fresh()->tax_lines;

    TaxRate::create(['category' => TaxCategory::Standard, 'rate' => 2100, 'valid_from' => '1970-01-01']);

    expect(issuedVat($invoice))->toBe([1900 => 8_782])
        ->and($invoice->fresh()->tax_lines)->toBe($head);
});
