<?php

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\StaffRole;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Tax\Support\TaxCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: die Schlussrechnung weicht vom Angebot ab (Kriterium 14).

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/** @param  list<array{int, ?int}>  $lines  net and VAT rate per position */
function auric444eQuote(ClientCase $project, array $lines): Quote
{
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);

    foreach ($lines as $index => [$net, $rate]) {
        $quote->items()->create(['title' => "Position {$index}", 'quantity' => 1, 'unit_price' => $net, 'vat_rate' => $rate, 'sort_order' => $index]);
    }

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    return $quote->fresh();
}

/** @param  list<int>  $amounts */
function auric444ePlan(ClientCase $project, array $amounts): PaymentPlan
{
    $plan = app(CreatePaymentPlan::class)($project, array_sum($amounts), array_fill(0, count($amounts), '2026-09-01'));

    return auric444eAmounts($plan, $amounts);
}

/** @param  array<int, int>  $amounts  by position among the live rates */
function auric444eAmounts(PaymentPlan $plan, array $amounts): PaymentPlan
{
    $rows = $plan->installments()->get()->reject->isCancelled()->values();
    $payload = $rows->map(fn ($row, int $index) => [
        'public_id' => $row->public_id,
        'amount' => $amounts[$index] ?? (int) $row->amount,
        'due_on' => $row->due_on->toDateString(),
    ])->all();
    $cancelled = $plan->installments()->get()->filter->isCancelled()->map(fn ($row) => [
        'public_id' => $row->public_id, 'amount' => (int) $row->amount, 'due_on' => $row->due_on->toDateString(),
    ])->values()->all();

    return app(UpdatePaymentPlan::class)($plan->fresh(), array_sum(array_column($payload, 'amount')), [...$cancelled, ...$payload]);
}

function auric444eIssue(PaymentPlan $plan, int $position): Invoice
{
    return app(IssueInvoice::class)($plan->installments()->get()->reject->isCancelled()->values()[$position])->fresh();
}

function auric444eMerge(Invoice $invoice): array
{
    return app(InvoiceMergeData::class)->forInvoice($invoice->fresh())['invoice'];
}

/** @return array<int, array{int, int}> rate => [net, vat] */
function auric444eRates(Invoice ...$invoices): array
{
    $sum = [];

    foreach ($invoices as $invoice) {
        foreach (InvoiceFigures::forInvoice($invoice->fresh())->rates as $line) {
            [$net, $vat] = $sum[$line['rate']] ?? [0, 0];
            $sum[$line['rate']] = [$net + $line['net'], $vat + $line['vat']];
        }
    }

    ksort($sum);

    return $sum;
}

/** The hint each live rate carries, in plan order. */
function auric444eHints(PaymentPlan $plan): array
{
    return collect(PaymentPlanData::fromModel($plan->fresh())->installments)
        ->reject(fn ($row) => $row->status === 'cancelled')
        ->map(fn ($row) => $row->deviation)
        ->values()
        ->all();
}

function auric444eSingle(int $difference = 10_000): array
{
    $project = bookedContactProject();
    $quote = auric444eQuote($project, [[100_000, null]]);
    $plan = auric444ePlan($project, [35_700, 83_300]);
    $deposit = auric444eIssue($plan, 0);
    $plan = auric444eAmounts($plan, [35_700, 83_300 + $difference]);

    return [$quote, $plan, $deposit];
}

it('states how far the Schlussrechnung is off the quote', function (int $difference, string $line) {
    [$quote, $plan, $deposit] = auric444eSingle($difference);

    $final = auric444eIssue($plan, 1);
    $merge = auric444eMerge($final);
    $html = app(RenderInvoicePdf::class)->forInvoice($final->fresh());

    expect($merge['deviation'])->toBe($line)
        ->and(str_contains($html, 'Abweichung vom Angebot'))->toBe($line !== '')
        ->and($merge['totalGross'])->toBe(DocumentMergeData::money($quote->gross()))
        ->and($merge['gross'])->toBe(DocumentMergeData::money($quote->gross() + $difference - $deposit->amount()));
})->with([
    'höher' => [10_000, fn () => '+'.DocumentMergeData::money(10_000)],
    'niedriger' => [-10_000, fn () => '−'.DocumentMergeData::money(10_000)],
    'gleich' => [0, ''],
]);

it('splits a mixed quote with its deviation by rate', function () {
    $project = bookedContactProject();
    auric444eQuote($project, [[120_000, null], [50_000, 700]]);
    $plan = auric444ePlan($project, [58_890, 137_410]);
    $deposit = auric444eIssue($plan, 0);
    $plan = auric444eAmounts($plan, [58_890, 157_040]);
    $final = auric444eIssue($plan, 1);

    expect($plan->total)->toBe(215_930)
        ->and(auric444eRates($deposit))->toBe([700 => [15_000, 1_050], 1900 => [36_000, 6_840]])
        ->and(auric444eRates($final))->toBe([700 => [40_000, 2_800], 1900 => [96_000, 18_240]])
        ->and(auric444eRates($deposit, $final))->toBe([700 => [55_000, 3_850], 1900 => [132_000, 25_080]])
        ->and(auric444eMerge($final)['deviation'])->toBe('+'.DocumentMergeData::money(19_630));
});

it('adds up to the cent with crooked amounts', function () {
    $project = bookedContactProject();
    $quote = auric444eQuote($project, [[33_333, null], [4_990, 700]]);
    $gross = $quote->gross();
    $first = intdiv($gross, 3);
    $amounts = [$first, $first, $gross - 2 * $first];
    $plan = auric444ePlan($project, $amounts);
    $invoices = [auric444eIssue($plan, 0), auric444eIssue($plan, 1)];
    $plan = auric444eAmounts($plan, [$first, $first, $amounts[2] + 1_234]);
    $invoices[] = auric444eIssue($plan, 2);

    $expected = [];
    foreach ((new TaxCalculator)->grossShares($quote->vatLines(), $gross + 1_234) as $rate => $share) {
        $line = (new TaxCalculator)->splitGross($share, $rate);
        $expected[$rate] = [$line['net'], $line['vat']];
    }
    ksort($expected);

    expect(auric444eRates(...$invoices))->toBe($expected);
});

it('stays silent once confirmed until the difference changes', function () {
    [, $plan] = auric444eSingle();

    expect(auric444eHints($plan)[1])->toMatchArray(['billed' => 129_000, 'gross' => 119_000, 'difference' => 10_000, 'invoiceId' => null]);

    $final = auric444eIssue($plan, 1);

    expect(auric444eHints($plan)[1])->toMatchArray(['difference' => 10_000, 'invoiceId' => $final->public_id]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/rechnungen/{$final->public_id}/abweichung")
        ->assertRedirect();

    expect($final->fresh()->confirmed_deviation)->toBe(10_000)
        ->and(auric444eHints($plan))->toBe([null, null]);

    app(CancelInvoice::class)($final->fresh(), CancellationKind::Correction, 'Falscher Empfänger');

    expect(auric444eHints($plan))->toBe([null, null]);

    $again = auric444eIssue($plan, 1);

    expect(auric444eHints($plan))->toBe([null, null]);

    app(CancelInvoice::class)($again->fresh(), CancellationKind::Correction, 'Falscher Betrag');
    $plan = auric444eAmounts($plan, [35_700, 100_000]);

    expect(auric444eHints($plan)[1])->toMatchArray(['difference' => 16_700, 'invoiceId' => null]);
});

it('speaks up again after a Gutschrift', function () {
    [, $plan] = auric444eSingle();
    $final = auric444eIssue($plan, 1);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/rechnungen/{$final->public_id}/abweichung");

    app(MarkInstallmentPaid::class)($final->installments->sole(), SettledVia::Transfer, '2026-08-20', 'Überweisung');
    app(IssueCreditNote::class)($final->fresh(), 2_000, 'Nachlass');

    expect(auric444eHints($plan)[1])->toMatchArray(['difference' => 8_000, 'invoiceId' => $final->public_id]);
});

it('keeps an earlier Anzahlung an Anzahlung after a Wegfall of the last rate', function () {
    $project = bookedContactProject();
    auric444eQuote($project, [[100_000, null]]);
    $plan = auric444ePlan($project, [35_700, 83_300]);
    $deposit = auric444eIssue($plan, 0);

    app(CancelInvoice::class)(auric444eIssue($plan, 1), CancellationKind::Void, 'Leistung entfallen');

    expect($deposit->fresh()->was_final)->toBeFalse()
        ->and(auric444eMerge($deposit)['lines'])->toBe([])
        ->and(auric444eMerge($deposit)['deviation'])->toBe('')
        ->and(auric444eHints($plan))->toBe([null]);
});

it('says nothing about an invoice issued before the update', function () {
    [, $plan] = auric444eSingle();
    $final = auric444eIssue($plan, 1);
    DB::table('invoices')->where('id', $final->id)->update(['was_final' => null]);

    expect(auric444eMerge($final)['deviation'])->toBe('')
        ->and(auric444eHints($plan))->toBe([null, null]);
});

it('says nothing while several quotes could be meant', function () {
    $project = bookedContactProject();
    auric444eQuote($project, [[100_000, null]]);
    $plan = auric444ePlan($project, [35_700, 100_000]);
    $plan->installments()->update(['quote_id' => null]);
    auric444eIssue($plan, 0);
    $final = auric444eIssue($plan, 1);
    auric444eQuote($project, [[50_000, null]]);

    expect(auric444eMerge($final)['deviation'])->toBe('')
        ->and(auric444eHints($plan))->toBe([null, null]);
});

it('closes a quote taxed before AURIC-409 without a deviation', function () {
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);
    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'hourly_rate' => 20_000,
        'min_hours' => 4,
        'max_hours' => 10,
        'hours' => 6,
        'items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'tax_category' => 'reduced']],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    DB::table('quotes')->where('id', $quote->id)->update(['vat_amount' => 11_900, 'vat_covers_time' => false]);
    app(AcceptQuote::class)($quote->fresh(['items', 'case']), $project->primaryContact(), '127.0.0.1', hours: 6);

    $plan = auric444ePlan($project, [90_950, 90_950]);
    $deposit = auric444eIssue($plan, 0);
    $final = auric444eIssue($plan, 1);
    $merge = auric444eMerge($final);

    expect($merge['totalGross'])->toBe(DocumentMergeData::money(181_900))
        ->and($merge['deviation'])->toBe('')
        ->and(auric444eRates($deposit))->toBe([700 => [85_000, 5_950]])
        ->and(auric444eRates($deposit, $final))->toBe([700 => [170_000, 11_900]])
        ->and(auric444eHints($plan))->toBe([null, null]);
});
