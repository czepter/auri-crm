<?php

use App\Models\StudioSettings;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/** Rates of a 19 % quote, a 7 % position on top of the first invoice. */
function settlementCase(int $count): array
{
    $rates = taxedPlan(['standard' => 100_000], $count === 1 ? [55_000, 45_000] : [30_000, 30_000, 40_000]);
    $project = $rates[0]->plan->case;

    $invoices = [app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => '1. Rate', 'installment' => $rates[0]],
        ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
    ], '2026-09-01')];

    if ($count === 2) {
        $invoices[] = app(IssueInvoice::class)($rates[1]->fresh());
    }

    return [$rates, $invoices];
}

function payInvoices(array $invoices, string $paid, SettledVia $via): void
{
    if ($paid === 'unpaid') {
        return;
    }

    foreach ($invoices as $index => $invoice) {
        $invoice = $invoice->fresh(['installments']);
        $amount = $paid === 'partial' && $index === 0 ? 20_000 : $invoice->amount();

        app(RecordInvoicePayment::class)($invoice, $via === SettledVia::Stripe ? SettledVia::Transfer : $via, '2026-08-20', 'ref', amount: $amount);

        if ($via === SettledVia::Stripe) {
            foreach ($invoice->installments()->get() as $row) {
                $row->update(['settled_via' => SettledVia::Stripe, 'payment_reference' => "pi_{$row->id}"]);
            }
        }
    }
}

function stripeTestMode(): void
{
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient(array_map(
        fn (int $i) => ['status' => 200, 'body' => ['id' => "re_{$i}", 'object' => 'refund', 'amount' => 1, 'status' => 'succeeded']],
        range(1, 12),
    )));
}

it('accepts the suggested amounts when a plan with a 7 % extra position is closed', function (int $count, string $paid, SettledVia $via, bool $refundedBefore) {
    if ($via === SettledVia::Stripe) {
        stripeTestMode();
    }

    [$rates, $invoices] = settlementCase($count);
    payInvoices($invoices, $paid, $via);

    // Before that, no Gutschrift is possible at all.
    if ($refundedBefore && $paid === 'paid') {
        app(IssueCreditNote::class)($invoices[0]->fresh(), 5_000, 'Kulanz', staffMember());
    }

    $suggested = [];
    $decisions = [];

    foreach (array_slice($rates, 0, $count) as $rate) {
        $rate = $rate->fresh(['invoice', 'plan']);
        $suggested[$rate->public_id] = app(IssueCreditNote::class)->maxSettlementCreditable($rate);

        if ($suggested[$rate->public_id] > 0 && $rate->status === PaymentInstallmentStatus::Paid) {
            $decisions[$rate->public_id] = ['action' => 'credit', 'amount' => $suggested[$rate->public_id]];
        }
    }

    app(SettlePaymentPlan::class)($rates[0]->plan->fresh(), $decisions, staffMember());

    expect($rates[0]->plan->fresh()->settled_at)->not->toBeNull();

    foreach (Invoice::with(['creditNotes', 'installments.plan.case', 'items'])->get() as $invoice) {
        $invoiced = collect(InvoiceFigures::forInvoice($invoice)->rates)->pluck('vat', 'rate');
        $credited = $invoice->creditNotes->flatMap(fn (CreditNote $note) => InvoiceFigures::forCreditNote($note)->rates)->groupBy('rate');

        expect((int) $invoice->creditNotes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount()))
            ->toBeLessThanOrEqual($invoice->paidAmount());

        foreach ($credited as $rate => $lines) {
            expect($lines->sum('vat'))->toBeLessThanOrEqual($invoiced[$rate] ?? 0);
        }
    }
})->with([1, 2])->with(['unpaid', 'partial', 'paid'])->with([SettledVia::Transfer, SettledVia::Stripe])->with([false, true]);

it('C9 closes two paid rates with the suggested amounts', function (string $layout, SettledVia $via) {
    if ($via === SettledVia::Stripe) {
        stripeTestMode();
    }

    $rates = taxedPlan(['standard' => 100_000, 'reduced' => 10_000], [55_000, 55_000]);
    $project = $rates[0]->plan->case;
    $extra = ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700];
    $picked = [['title' => '1. Rate', 'installment' => $rates[0]], ['title' => '2. Rate', 'installment' => $rates[1]]];
    $issue = app(IssueInvoice::class);

    $invoices = match ($layout) {
        'separate' => [$issue($rates[0]), $issue($rates[1]->fresh())],
        'one invoice' => [$issue(collect($rates))],
        'extra on the first' => [$issue->positions($project->primaryContact(), $project, [$picked[0], $extra], '2026-09-01'), $issue($rates[1]->fresh())],
    };
    payInvoices($invoices, 'paid', $via);

    $decisions = [];
    foreach ($rates as $rate) {
        $rate = $rate->fresh(['invoice', 'plan']);
        $decisions[$rate->public_id] = ['action' => 'credit', 'amount' => app(IssueCreditNote::class)->maxSettlementCreditable($rate)];
    }

    expect(array_column($decisions, 'amount'))->toBe([55_000, 55_000]);

    app(SettlePaymentPlan::class)($rates[0]->plan->fresh(), $decisions, staffMember());

    $lines = CreditNote::all()->flatMap(fn (CreditNote $note) => InvoiceFigures::forCreditNote($note)->rates)->groupBy('rate');

    expect($lines[1900]->sum('vat'))->toBe(15_966)
        ->and($lines[700]->sum('vat'))->toBe(654);
})->with(['separate', 'one invoice', 'extra on the first'])->with([SettledVia::Transfer, SettledVia::Stripe]);

/** The first of two paid 550,00 rates over 1.000,00 at 19 % and 100,00 at 7 %. */
function paidMixedRate(): Invoice
{
    $rates = taxedPlan(['standard' => 100_000, 'reduced' => 10_000], [55_000, 55_000]);
    $invoice = app(IssueInvoice::class)($rates[0]);
    payInvoices([$invoice], 'paid', SettledVia::Transfer);

    return $invoice->fresh();
}

/** @return array<int, array{int, int}> rate => [gross, VAT] */
function creditLines(CreditNote $note): array
{
    return collect(InvoiceFigures::forCreditNote($note->fresh())->rates)
        ->mapWithKeys(fn (array $line) => [$line['rate'] => [$line['net'] + $line['vat'], $line['vat']]])->all();
}

it('C7 credits a whole rate with exactly its VAT', function () {
    $note = app(IssueCreditNote::class)(paidMixedRate(), 55_000, 'Kulanz', staffMember());

    expect(creditLines($note))->toBe([1900 => [50_000, 7_983], 700 => [5_000, 327]]);
});

it('C8 credits a mixed rate in two parts', function () {
    $invoice = paidMixedRate();
    $first = app(IssueCreditNote::class)($invoice, 20_000, 'Kulanz', staffMember());
    $second = app(IssueCreditNote::class)($invoice->fresh(), 35_000, 'Kulanz', staffMember());

    expect(creditLines($first))->toBe([1900 => [18_182, 2_903], 700 => [1_818, 119]])
        ->and(creditLines($second))->toBe([1900 => [31_818, 5_080], 700 => [3_182, 208]]);
});

it('C17 writes one credit note and one refund for a repeated request', function () {
    $invoice = paidMixedRate();

    foreach ([1, 2] as $click) {
        app(IssueCreditNote::class)($invoice->fresh(), 20_000, 'Kulanz', staffMember(), idempotencyKey: 'tab-1');
    }

    expect(CreditNote::count())->toBe(1)
        ->and((int) CreditNote::sum('refund_amount'))->toBeLessThanOrEqual($invoice->fresh()->paidAmount());
});

it('never credits or refunds more than was paid over mixed parts', function () {
    $invoice = paidMixedRate();
    app(IssueCreditNote::class)($invoice, 50_000, 'Kulanz', staffMember());

    expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 5_001, 'Kulanz', staffMember()))
        ->toThrow(ValidationException::class);
});
