<?php

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Settings\Actions\UpdateStudioSetting;
use App\Tax\Enums\TaxCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
});

function zeroRateInvoice(): Invoice
{
    $project = anotherBookedProject();

    return app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000],
        ['title' => 'Druck', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ['title' => 'Gutschein', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 0],
    ], '2026-09-01');
}

it('refuses a 0 % position without an exemption reason', function () {
    expect(fn () => zeroRateInvoice())->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0);
});

it('prints the three rates and keeps the reason it was issued with', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'zero_rate_note' => 'Steuerfrei nach Vorgabe.'])
        ->assertSessionHasNoErrors();
    $invoice = zeroRateInvoice()->fresh(['items', 'installments', 'case', 'contact']);
    app(UpdateStudioSetting::class)('zero_rate_note', 'Neu.', null);

    expect(array_column(InvoiceFigures::forInvoice($invoice)->rates, 'rate'))->toBe([1900, 700, 0])
        ->and(app(InvoiceMergeData::class)->forInvoice($invoice)['invoice']['vatNote'])->toBe('Steuerfrei nach Vorgabe.')
        ->and(StudioSettings::current()->zero_rate_note)->toBe('Neu.');
});

it('needs no reason under § 19', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);

    expect(zeroRateInvoice()->zero_rate_note)->toBeNull();
});

it('offers 0 % on a quote position', function () {
    $quote = Quote::factory()->create(['case_id' => anotherBookedProject()->id, 'status' => QuoteStatus::Draft]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/angebote/{$quote->public_id}", ['items' => [
            ['title' => 'Gutschein', 'quantity' => 1, 'unit_price' => 5_000, 'tax_category' => 'zero'],
        ]])
        ->assertSessionHasNoErrors();

    expect(QuoteItem::query()->sole()->tax_category)->toBe(TaxCategory::Zero);
});
