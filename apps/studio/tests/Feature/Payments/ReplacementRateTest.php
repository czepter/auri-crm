<?php

use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\CancellationKind;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: eine Korrektur behält den Platz der Rate im Plan.

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Hochzeit', 'quantity' => 1, 'unit_price' => 100_000, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $this->plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    [$this->deposit, $this->rest] = $this->plan->installments()->get()->all();
    $this->deposit->update(['amount' => 35_700]);
    $this->rest->update(['amount' => 83_300]);
});

function auric444dCorrect(Invoice $invoice): Invoice
{
    app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Correction, 'Falscher Empfänger');
    $replacement = $invoice->case->paymentPlan->installments()->where('awaits_invoice', true)->whereNull('invoice_id')->sole();

    return app(IssueInvoice::class)($replacement)->fresh();
}

function auric444dLines(Invoice $invoice): array
{
    return app(InvoiceMergeData::class)->forInvoice($invoice)['invoice']['lines'];
}

it('bills a corrected Anzahlung again while the Restbetrag is open', function () {
    $again = auric444dCorrect(app(IssueInvoice::class)($this->deposit));

    expect($again->was_final)->toBeFalse()
        ->and(auric444dLines($again))->toBe([]);
});

it('keeps a corrected Schlussrate the Schlussrechnung', function () {
    app(IssueInvoice::class)($this->deposit->fresh());

    $again = auric444dCorrect(app(IssueInvoice::class)($this->rest->fresh()));

    expect($again->was_final)->toBeTrue()
        ->and(auric444dLines($again))->not->toBe([]);
});
