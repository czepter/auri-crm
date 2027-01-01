<?php

use App\Documents\Support\DocumentMergeData;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);
});

function offsetSwitch(): void
{
    test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_valid_from' => '2026-01-01'])
        ->assertSessionHasNoErrors();
}

function offsetFresh(Invoice $invoice): Invoice
{
    return $invoice->fresh(['items.installment', 'installments.plan.case', 'case', 'contact', 'creditNotes']);
}

/** @return array{0: int, 1: int, 2: int, 3: int} net, vat, offset, payable */
function offsetSums(Invoice $invoice): array
{
    $figures = InvoiceFigures::forInvoice(offsetFresh($invoice));

    return [$figures->net, $figures->vat, $figures->offset, $figures->gross];
}

it('keeps a § 19 Schlussrechnung as it is without a switch', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    app(IssueInvoice::class)($first);
    $final = app(IssueInvoice::class)($second->fresh());

    expect(offsetSums($final))->toBe([45_000, 0, 0, 45_000]);
});

it('C10 taxes the whole service and takes the § 19 deposit off as payment', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());

    expect(offsetSums($final))->toBe([84_034, 15_966, 55_000, 45_000])
        ->and($final->fresh()->offset_amount)->toBe(55_000)
        ->and($final->fresh()->amount())->toBe(45_000)
        ->and($deposit->fresh()->vat_mode)->toBe('small_business');

    $merge = app(InvoiceMergeData::class)->forInvoice(offsetFresh($final))['invoice'];
    expect($merge['totalGross'])->toBe(DocumentMergeData::money(100_000))
        ->and($merge['offset'])->toBe(DocumentMergeData::money(55_000))
        ->and($merge['gross'])->toBe(DocumentMergeData::money(45_000));
});

it('C11 deducts a taxed interim rate with its VAT and the § 19 deposit without', function () {
    [$first, $second, $third] = taxedPlan(['standard' => 100_000], [55_000, 30_000, 15_000]);
    app(IssueInvoice::class)($first);
    offsetSwitch();
    $interim = app(IssueInvoice::class)($second->fresh());
    $final = app(IssueInvoice::class)($third->fresh());

    expect(offsetSums($interim))->toBe([25_210, 4_790, 0, 30_000])
        ->and(offsetSums($final))->toBe([58_824, 11_176, 55_000, 15_000]);
});

it('refuses a Gutschrift on a deducted § 19 invoice and on the Schlussrechnung over it', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'ref', amount: 55_000);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());
    app(RecordInvoicePayment::class)(offsetFresh($final), SettledVia::Transfer, '2026-08-20', 'ref', amount: 45_000);

    foreach ([$deposit, $final] as $invoice) {
        expect(fn () => app(IssueCreditNote::class)(offsetFresh($invoice), 1_000, 'Kulanz', staffMember()))
            ->toThrow(ValidationException::class, $final->number);
    }
});

it('never stores a deduction on a § 19 invoice', function () {
    [$first] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);

    expect(fn () => DB::table('invoices')->where('id', $deposit->id)->update(['offset_amount' => 100]))
        ->toThrow(QueryException::class);
});

it('shows the deduction in PDF, export and API', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    app(IssueInvoice::class)($first);
    offsetSwitch();
    $final = offsetFresh(app(IssueInvoice::class)($second->fresh()));

    $html = app(RenderInvoicePdf::class)->forInvoice($final);
    expect($html)->toContain('Angerechnet')->toContain('Zahlbetrag')->toContain('ohne USt')->toContain(DocumentMergeData::money(15_966));

    expect(InvoiceDetailData::fromModel($final)->offsetAmount)->toBe(55_000);
});

it('releases the deduction when the Schlussrechnung is cancelled', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());

    app(CancelInvoice::class)(offsetFresh($final), CancellationKind::Correction, 'Fehler');

    expect(InvoiceFigures::offsetDocument(offsetFresh($deposit)))->toBeNull();
});

it('C18 issues with the status in the database, not with a cached one', function () {
    [$first] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    StudioSettings::current();
    DB::table('studio_settings')->update(['vat_mode' => 'standard', 'taxed_since' => '2026-01-01']);

    $invoice = app(IssueInvoice::class)($first->fresh());

    expect($invoice->fresh()->vat_mode)->toBe('standard')
        ->and(InvoiceFigures::forInvoice(offsetFresh($invoice))->vat)->toBe(8_782);
});

it('C16 taxes a § 19 rate and a free position on one invoice alike', function () {
    [$first] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    offsetSwitch();
    $project = $first->plan->case;

    $invoice = app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => '1. Rate', 'installment' => $first->fresh()],
        ['title' => 'Buch', 'quantity' => 1, 'unit_price' => 10_000],
    ], '2026-09-01');

    $figures = InvoiceFigures::forInvoice(offsetFresh($invoice));
    expect($invoice->fresh()->vat_mode)->toBe('standard')
        ->and($figures->smallBusiness)->toBeFalse()
        ->and(array_column($figures->rates, 'rate'))->toBe([1900])
        ->and($figures->vat)->toBe(8_782 + 1_900);
});
