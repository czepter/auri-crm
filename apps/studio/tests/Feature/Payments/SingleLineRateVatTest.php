<?php

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: ein Angebot mit nur einem Positionssatz, der nicht der des Angebots ist.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/** @return array{ClientCase, PaymentPlan} one position of 500,00 € at 7 %, billed in two rates */
function auric444vPlan(): array
{
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 700, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $gross = $quote->fresh()->gross();
    $deposit = intdiv($gross * 3, 10);
    $plan = app(CreatePaymentPlan::class)($project, $gross, ['2026-09-01', '2026-09-01']);
    $payload = $plan->installments()->get()->values()->map(fn ($row, int $index) => [
        'public_id' => $row->public_id,
        'amount' => [$deposit, $gross - $deposit][$index],
        'due_on' => $row->due_on->toDateString(),
    ])->all();

    return [$project, app(UpdatePaymentPlan::class)($plan->fresh(), $gross, $payload)];
}

function auric444vIssue(PaymentPlan $plan, int $position): Invoice
{
    return app(IssueInvoice::class)($plan->installments()->get()->reject->isCancelled()->values()[$position])->fresh();
}

function auric444vMerge(Invoice $invoice): array
{
    return app(InvoiceMergeData::class)->forInvoice($invoice->fresh())['invoice'];
}

/** @return array{list<array{int, int, int}>, string} rate, net and VAT per line, and the printed rate */
function auric444vTax(Invoice $invoice): array
{
    return [
        array_map(fn (array $line) => [$line['rate'], $line['net'], $line['vat']], InvoiceFigures::forInvoice($invoice->fresh())->rates),
        auric444vMerge($invoice)['vatRate'],
    ];
}

it('taxes a single 7 % position at 7 % on the rate and the Schlussrechnung', function () {
    [, $plan] = auric444vPlan();
    $deposit = auric444vIssue($plan, 0);
    $final = auric444vIssue($plan, 1);

    expect([$deposit->amount(), $final->amount()])->toBe([16_050, 37_450])
        ->and(auric444vTax($deposit))->toBe([[[700, 15_000, 1_050]], '7 %'])
        ->and(auric444vTax($final))->toBe([[[700, 35_000, 2_450]], '7 %']);
});

it('states no VAT on a 7 % position under § 19', function () {
    $note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.';
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', $note, null);
    [, $plan] = auric444vPlan();
    $deposit = auric444vIssue($plan, 0);
    $final = auric444vIssue($plan, 1);

    expect(auric444vTax($deposit))->toBe([[[0, 15_000, 0]], '0 %'])
        ->and(auric444vTax($final))->toBe([[[0, 35_000, 0]], '0 %'])
        ->and(auric444vMerge($deposit)['vatNote'])->toBe($note)
        ->and(auric444vMerge($final)['vatNote'])->toBe($note);
});

it('credits part of a 7 % rate at 7 %', function () {
    [, $plan] = auric444vPlan();
    $deposit = auric444vIssue($plan, 0);
    app(MarkInstallmentPaid::class)($deposit->installments->sole(), SettledVia::Transfer, '2026-08-20', 'Überweisung');
    $creditNote = app(IssueCreditNote::class)($deposit->fresh(), 5_350, 'Nachlass');
    $merge = app(InvoiceMergeData::class)->forInvoice($deposit->fresh(), $creditNote)['creditNote'];

    expect([$merge['vatRate'], $merge['net'], $merge['vat']])
        ->toBe(['7 %', DocumentMergeData::money(5_000), DocumentMergeData::money(350)]);
});

it('keeps 7 % on the replacement rate after a Korrektur', function () {
    [, $plan] = auric444vPlan();
    app(CancelInvoice::class)(auric444vIssue($plan, 0), CancellationKind::Correction, 'Falscher Empfänger');
    $again = auric444vIssue($plan, 0);

    expect($again->amount())->toBe(16_050)
        ->and(auric444vTax($again))->toBe([[[700, 15_000, 1_050]], '7 %']);
});

// Der Stand, wie er ist: die Rate von vor dem Update bleibt bei 19 % und wird als 19 % abgezogen.
it('nets a 19 % rate from before the update against 7 % in the transition', function () {
    [, $plan] = auric444vPlan();
    $deposit = auric444vIssue($plan, 0);
    DB::table('invoices')->where('id', $deposit->id)->update(['was_final' => null, 'tax_lines' => null]);
    $final = auric444vIssue($plan, 1);
    $merge = auric444vMerge($final);
    $html = app(RenderInvoicePdf::class)->forInvoice($final->fresh());

    expect(auric444vTax($deposit))->toBe([[[1900, 13_487, 2_563]], '19 %'])
        ->and(auric444vTax($final))->toBe([[[700, 50_000, 3_500], [1900, -13_487, -2_563]], '19 %'])
        ->and([$merge['net'], $merge['vat'], $merge['gross']])->toBe(array_map(DocumentMergeData::money(...), [36_513, 937, 37_450]))
        ->and($merge['totalGross'])->toBe(DocumentMergeData::money(53_500))
        ->and(array_map(fn (array $row) => [$row['net'], $row['vat'], $row['gross']], $merge['deposits']))
        ->toBe([array_map(DocumentMergeData::money(...), [13_487, 2_563, 16_050])])
        ->and($merge['deviation'])->toBe('')
        ->and($html)->toContain('davon USt', 'Restbetrag');

});
