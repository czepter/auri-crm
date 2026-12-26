<?php

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Models\Quote;
use App\Quotes\Screens\ReadQuoteList;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: offene Raten im Dialog ändern.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** @return array{ClientCase, Quote, PaymentPlan} 1.190,00 € in 357,00 / 357,00 / 476,00 */
function auric444dPlan(array $amounts = [35_700, 35_700, 47_600]): array
{
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, array_sum($amounts), array_fill(0, count($amounts), '2026-09-01'));

    foreach ($plan->installments()->get() as $index => $row) {
        $row->update(['amount' => $amounts[$index], 'quote_id' => $quote->id]);
    }

    return [$project, $quote, $plan->fresh()];
}

/** @return array{ClientCase, Quote, Quote, PaymentPlan} A with two rates, B with one */
function auric444dTwo(): array
{
    [$project, $a, $plan] = auric444dPlan([35_700, 83_300]);
    $b = auric444cQuote($project, 50_000, 700);
    $plan->update(['total' => 172_500]);
    $plan->installments()->create(['amount' => 53_500, 'due_on' => '2026-09-01', 'sort_order' => 2, 'quote_id' => $b->id]);

    return [$project, $a, $b, $plan->fresh()];
}

function auric444dRow(PaymentPlan $plan, int $position): PaymentInstallment
{
    return $plan->installments()->get()[$position];
}

/** The payload the dialog sends for the plan as it stands. */
function auric444dPayload(PaymentPlan $plan): array
{
    return $plan->installments()->get()->map(fn (PaymentInstallment $row) => [
        'public_id' => $row->public_id,
        'amount' => (int) $row->amount,
        'due_on' => $row->due_on->toDateString(),
        'status' => $row->isInvoiced() ? null : ($row->status->value === 'paid' ? 'paid' : 'scheduled'),
    ])->all();
}

function auric444dSave(PaymentPlan $plan, array $rows, ?int $total = null)
{
    $live = $plan->installments()->get()->filter->isCancelled()->pluck('public_id');
    $total ??= collect($rows)->reject(fn ($row) => $live->contains($row['public_id'] ?? null))->sum('amount');

    return test()->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->patch("/zahlungsplaene/{$plan->public_id}", ['total' => $total, 'installments' => array_values($rows)]);
}

function auric444dApi(PaymentPlan $plan, array $rows)
{
    useSurface(Surface::API);

    return test()->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
        ->withHeader('Idempotency-Key', 'auric444d')
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => array_sum(array_column($rows, 'amount')),
            'installments' => array_map(fn ($row) => ['amount' => $row['amount'], 'due_on' => $row['due_on'], 'status' => 'scheduled'], $rows),
        ]);
}

function auric444dNewRow(array $rows): array
{
    $rows[1]['amount'] -= 10_000;

    return [...$rows, ['amount' => 10_000, 'due_on' => '2026-10-01', 'status' => 'scheduled']];
}

function auric444dState(PaymentPlan $plan): array
{
    return [
        $plan->fresh()->total,
        $plan->installments()->get()->map->only(['public_id', 'amount', 'quote_id', 'sort_order', 'status', 'paid_amount'])->all(),
    ];
}

it('changes, removes and shifts open rates around an issued deposit', function () {
    [, , $plan] = auric444dPlan();
    $invoice = app(IssueInvoice::class)(auric444dRow($plan, 0))->fresh();
    $invoice->forceFill(['pdf_path' => 'invoices/deposit.pdf'])->save();
    $frozen = fn () => [
        Invoice::query()->findOrFail($invoice->id)->getAttributes(),
        $invoice->items()->get()->map->getAttributes()->all(),
        auric444dRow($plan, 0)->only(['public_id', 'amount', 'due_on', 'invoice_id', 'quote_id', 'status']),
    ];
    $before = $frozen();

    $rows = auric444dPayload($plan);
    $rows[2]['amount'] = 83_300;
    unset($rows[1]);

    auric444dSave($plan, $rows)->assertSessionHasNoErrors();

    expect($plan->installments()->pluck('amount')->all())->toBe([35_700, 83_300])
        ->and($frozen())->toEqual($before);
});

it('keeps every rate with its quote', function () {
    [, $a, $b, $plan] = auric444dTwo();
    $rows = auric444dPayload($plan);
    $rows[0]['amount'] = 40_000;
    $rows[1]['amount'] = 79_000;

    auric444dSave($plan, $rows)->assertSessionHasNoErrors();

    expect($plan->installments()->pluck('quote_id')->all())->toBe([$a->id, $a->id, $b->id]);
});

it('keeps an unclear rate unclear', function () {
    [, , , $plan] = auric444dTwo();
    $plan->installments()->update(['quote_id' => null]);

    auric444dSave($plan, auric444dPayload($plan))->assertSessionHasNoErrors();

    expect($plan->installments()->pluck('quote_id')->all())->toBe([null, null, null]);
});

it('refuses a new rate on a plan of several quotes in the studio', function (bool $unclear) {
    [, , , $plan] = auric444dTwo();
    if ($unclear) {
        $plan->installments()->update(['quote_id' => null]);
    }
    $before = auric444dState($plan);

    auric444dSave($plan, auric444dNewRow(auric444dPayload($plan)))
        ->assertSessionHasErrors(['installments' => __('payments.newRateNeedsQuote')]);

    expect(auric444dState($plan))->toBe($before)
        ->and(PaymentPlanData::fromModel($plan->fresh())->takesNewRates)->toBeFalse();
})->with(['two quotes' => false, 'unclear' => true]);

it('refuses to replace the rates of several quotes over the API', function () {
    [, , , $plan] = auric444dTwo();
    $before = auric444dState($plan);

    auric444dApi($plan, auric444dPayload($plan))->assertUnprocessable()->assertJsonValidationErrors('installments');

    expect(auric444dState($plan))->toBe($before);
});

it('takes a new rate with one quote', function () {
    [, $quote, $plan] = auric444dPlan();

    auric444dSave($plan, auric444dNewRow(auric444dPayload($plan)))->assertSessionHasNoErrors();

    expect($plan->installments()->pluck('quote_id')->unique()->all())->toBe([$quote->id])
        ->and($plan->installments()->count())->toBe(4)
        ->and(PaymentPlanData::fromModel($plan->fresh())->takesNewRates)->toBeTrue();
});

it('lets the Schlussrechnung go once the middle rate is gone', function () {
    [, , $plan] = auric444dPlan();
    app(IssueInvoice::class)(auric444dRow($plan, 0));
    $rows = auric444dPayload($plan);
    $rows[2]['amount'] = 83_300;
    unset($rows[1]);
    auric444dSave($plan, $rows)->assertSessionHasNoErrors();

    $final = app(IssueInvoice::class)(auric444dRow($plan, 1))->fresh();

    expect($final->was_final)->toBeTrue();
});

it('states the deviation after the last rate was raised', function () {
    [, , $plan] = auric444dPlan([35_700, 83_300]);
    app(IssueInvoice::class)(auric444dRow($plan, 0));
    $rows = auric444dPayload($plan);
    $rows[1]['amount'] = 95_200;
    auric444dSave($plan, $rows)->assertSessionHasNoErrors();

    $hint = PaymentPlanData::fromModel($plan->fresh())->installments[1]->deviation;
    $final = app(IssueInvoice::class)(auric444dRow($plan, 1))->fresh();

    expect($hint['difference'])->toBe(11_900)
        ->and(app(InvoiceMergeData::class)->forInvoice($final)['invoice']['deviation'])->toBe('+'.DocumentMergeData::money(11_900));
});

it('leaves a deposit a deposit once the last open rate is removed', function () {
    [, , $plan] = auric444dPlan([35_700, 83_300]);
    $deposit = app(IssueInvoice::class)(auric444dRow($plan, 0))->fresh();
    $rows = auric444dPayload($plan);
    unset($rows[1]);

    auric444dSave($plan, $rows)->assertSessionHasNoErrors();

    expect($deposit->fresh()->was_final)->toBeFalse()
        ->and(PaymentPlanData::fromModel($plan->fresh())->installments[0]->deviation)->toBeNull();
});

it('saves a plan that carries a cancelled rate', function () {
    [, , $plan] = auric444dPlan([35_700, 83_300]);
    $invoice = app(IssueInvoice::class)(auric444dRow($plan, 0))->fresh();
    app(CancelInvoice::class)($invoice, CancellationKind::Correction, 'Fehler');
    $rows = auric444dPayload($plan->fresh());
    $rows[2]['amount'] = 80_000;
    $rows[1]['amount'] = 39_000;

    auric444dSave($plan, $rows)->assertSessionHasNoErrors();

    expect($plan->installments()->count())->toBe(3)
        ->and($plan->installments()->get()->reject->isCancelled()->pluck('amount')->all())->toBe([39_000, 80_000]);
});

it('keeps a rate with a recorded payment', function (string $change) {
    [, , $plan] = auric444dPlan([35_700, 83_300]);
    app(MarkInstallmentPaid::class)(auric444dRow($plan, 0), SettledVia::Transfer, '2026-08-20', null);
    $before = auric444dState($plan);
    $rows = auric444dPayload($plan->fresh());

    if ($change === 'remove') {
        unset($rows[0]);
        $rows[1]['amount'] = 119_000;
    } else {
        $rows[0]['status'] = 'scheduled';
    }

    auric444dSave($plan, $rows)->assertSessionHasErrors(['installments' => __('payments.paidRateKept')]);

    expect(auric444dState($plan))->toBe($before);
})->with(['remove', 'reset']);

it('words a wrong sum in German with euro amounts', function () {
    [, , $plan] = auric444dPlan([35_700, 83_300]);

    auric444dSave($plan, auric444dPayload($plan), 120_000)
        ->assertSessionHasErrors(['installments' => 'Deine Raten ergeben '.DocumentMergeData::money(119_000).', der Gesamtbetrag ist '.DocumentMergeData::money(120_000).'.']);
});

it('hands the quote tab the plan and each rate its quote', function () {
    [$project, $quote, $plan] = auric444dPlan();

    $payments = app(ReadQuoteList::class)($project->fresh())['payments'];

    expect($payments['plan']->id)->toBe($plan->public_id)
        ->and($payments['rows'][0]['quoteNumber'])->toBe($quote->number)
        ->and($payments['rows'][0]['unclear'])->toBeFalse();
});
