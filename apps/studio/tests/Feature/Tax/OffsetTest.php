<?php

use App\Documents\Support\DocumentMergeData;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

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

/** @return array{0: Invoice, 1: Invoice} § 19 deposit of 550 € and its Schlussrechnung over 450 €, both paid */
function paidOffsetPair(SettledVia $via = SettledVia::Transfer): array
{
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    app(RecordInvoicePayment::class)(offsetFresh($deposit), $via, '2026-08-20', 'dep', amount: 55_000);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());
    app(RecordInvoicePayment::class)(offsetFresh($final), $via, '2026-08-20', 'fin', amount: 45_000);

    return [offsetFresh($deposit), offsetFresh($final)];
}

it('C12 corrects 71,85 and 87,81 when 450 and then 550 are credited', function () {
    [$deposit, $final] = paidOffsetPair();

    $onFinal = app(IssueCreditNote::class)($final, 45_000, 'Absage', staffMember());
    $onDeposit = app(IssueCreditNote::class)($deposit, 55_000, 'Absage', staffMember());

    expect($onFinal->tax_lines)->toBe([['rate' => 1900, 'net' => 37_815, 'vat' => 7_185]])
        ->and($onDeposit->tax_lines)->toBe([['rate' => 1900, 'net' => 46_219, 'vat' => 8_781]])
        ->and(InvoiceFigures::forCreditNote($onDeposit->fresh())->vat)->toBe(8_781)
        ->and(offsetFresh($deposit)->refundableAmount())->toBe(0)
        ->and(offsetFresh($final)->refundableAmount())->toBe(0)
        // The issued documents stay as they were.
        ->and(InvoiceFigures::forInvoice(offsetFresh($deposit))->vat)->toBe(0)
        ->and(InvoiceFigures::forInvoice(offsetFresh($final))->vat)->toBe(15_966);
});

it('corrects the share of a partial Gutschrift on the deducted § 19 invoice', function () {
    [$deposit] = paidOffsetPair();

    $first = app(IssueCreditNote::class)($deposit, 20_000, 'Kulanz', staffMember());
    $rest = app(IssueCreditNote::class)(offsetFresh($deposit), 35_000, 'Rest', staffMember());

    expect($first->tax_lines[0]['vat'] + $rest->tax_lines[0]['vat'])->toBe(8_781);
});

it('never refunds more than was paid on either invoice of an offset', function () {
    [$deposit, $final] = paidOffsetPair();

    expect(fn () => app(IssueCreditNote::class)($deposit, 55_001, 'zu viel', staffMember()))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(IssueCreditNote::class)($final, 45_001, 'zu viel', staffMember()))
        ->toThrow(ValidationException::class);
});

it('settles an order with refunds across the § 19 deposit and the Schlussrechnung', function () {
    [$deposit, $final] = paidOffsetPair();
    $plan = $deposit->installments->first()->plan;
    $decisions = $plan->installments()->get()->mapWithKeys(fn ($rate) => [$rate->public_id => ['action' => 'credit', 'amount' => (int) $rate->paid_amount]])->all();

    app(SettlePaymentPlan::class)($plan, $decisions, staffMember());

    $notes = CreditNote::query()->get();
    expect($plan->fresh()->isSettled())->toBeTrue()
        ->and((int) $notes->sum('refund_amount'))->toBe(100_000)
        ->and((int) $notes->flatMap(fn (CreditNote $note) => $note->tax_lines)->sum('vat'))->toBe(15_966);
});

it('refunds both sides of an offset through Stripe in test mode', function () {
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_offset',
    ]);
    [$deposit, $final] = paidOffsetPair();

    foreach ([$deposit, $final] as $index => $invoice) {
        $rate = $invoice->installments->first();
        $rate->update(['settled_via' => SettledVia::Stripe, 'payment_reference' => "pi_{$index}"]);
        StripeCheckoutSettlement::create([
            'session_id' => "cs_test_{$index}",
            'payment_installment_id' => $rate->id,
            'payment_intent_id' => "pi_{$index}",
            'amount' => $rate->paid_amount,
            'applied' => true,
        ]);
    }

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_1', 'object' => 'refund', 'amount' => 45_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_2', 'object' => 'refund', 'amount' => 55_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    app(IssueCreditNote::class)(offsetFresh($final), 45_000, 'Absage', staffMember());
    app(IssueCreditNote::class)(offsetFresh($deposit), 55_000, 'Absage', staffMember());

    expect($fake->requests)->toHaveCount(2)
        ->and((int) StripeCheckoutSettlement::query()->sum('refunded_amount'))->toBe(100_000)
        ->and((int) CreditNote::query()->get()->flatMap(fn (CreditNote $note) => $note->tax_lines)->sum('vat'))->toBe(15_966);
});

it('keeps the Schlussrechnung once its § 19 deposit has been corrected with VAT', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'dep', amount: 55_000);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());
    app(IssueCreditNote::class)(offsetFresh($deposit), 10_000, 'Kulanz', staffMember());

    expect(fn () => app(CancelInvoice::class)(offsetFresh($final), CancellationKind::Correction, 'Fehler', staffMember()))
        ->toThrow(ValidationException::class);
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

it('refuses the storno of a deducted § 19 invoice while the Schlussrechnung stands', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());

    expect(fn () => app(CancelInvoice::class)(offsetFresh($deposit), CancellationKind::Correction, 'x'))
        ->toThrow(ValidationException::class, __('payments.cancelOffsetDeducted', ['number' => $final->number]));

    app(CancelInvoice::class)(offsetFresh($final), CancellationKind::Correction, 'x');
    app(CancelInvoice::class)(offsetFresh($deposit), CancellationKind::Correction, 'x');

    expect($deposit->fresh()->cancelled_at)->not->toBeNull();
});

it('settles an unpaid order by voiding the Schlussrechnung before its § 19 deposit', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());

    app(SettlePaymentPlan::class)($first->plan->fresh(), [], staffMember(StaffRole::Admin));

    expect($final->fresh()->cancelled_at)->not->toBeNull()
        ->and($deposit->fresh()->cancelled_at)->not->toBeNull();
});

it('offers the payable of a Schlussrechnung with a § 19 deduction for its Gutschrift', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    app(IssueInvoice::class)($first);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());
    app(RecordInvoicePayment::class)(offsetFresh($final), SettledVia::Transfer, '2026-08-20', 'final', amount: 45_000);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/rechnungen/{$final->public_id}/gutschrift/neu")
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('creditGrosses', [45_000]));

    $this->postJson("/rechnungen/{$final->public_id}/gutschrift/berechnen", ['positions' => [1]])
        ->assertOk()->assertJsonPath('amount', 45_000)->assertJsonPath('over', false);
});

it('splits a § 19 deposit without moving the rates of a mixed quote', function () {
    [$first, $second, $third] = taxedPlan(['standard' => 60_000, 'reduced' => 40_000], [30_000, 30_000, 40_000]);
    app(IssueInvoice::class)($first);
    offsetSwitch();
    $middle = offsetFresh(app(IssueInvoice::class)($second->fresh()));
    $final = offsetFresh(app(IssueInvoice::class)($third->fresh()));
    $vat = fn (Invoice $invoice) => array_column(InvoiceFigures::forInvoice($invoice)->rates, 'vat', 'rate');

    expect($vat($middle))->toBe([1900 => 2_874, 700 => 785])
        ->and($vat($final))->toBe([1900 => 6_706, 700 => 1_832])
        ->and(InvoiceFigures::forInvoice($final)->offset)->toBe(30_000);
});

it('settles nothing while the deducted § 19 invoice of a paid Schlussrechnung is open', function (int $paid, string $action) {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());
    app(RecordInvoicePayment::class)(offsetFresh($final), SettledVia::Transfer, '2026-08-20', 'fin', amount: $paid);
    $plan = $first->plan->fresh();
    $decisions = [$second->public_id => ['action' => $action, 'amount' => $action === 'credit' ? $paid : null]];
    $message = __('payments.settleOffsetDepositOpen', ['number' => $deposit->number, 'final' => $final->number]);

    expect(fn () => app(SettlePaymentPlan::class)($plan, $decisions, staffMember()))->toThrow(ValidationException::class, $message)
        ->and(CreditNote::query()->count())->toBe(0)
        ->and($plan->fresh()->isSettled())->toBeFalse()
        ->and($deposit->fresh()->isCancelled())->toBeFalse()
        ->and($final->fresh()->isCancelled())->toBeFalse();

    // The way out the message names.
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'dep', amount: 55_000);
    app(SettlePaymentPlan::class)($plan->fresh(), [], staffMember());

    expect($plan->fresh()->isSettled())->toBeTrue();
})->with([[45_000, 'keep'], [45_000, 'credit'], [10_000, 'keep']]);

it('writes nothing when settling could not void the open Schlussrechnung', function (int $paid, string $action, SettledVia $via) {
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_offset',
    ]);
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'dep', amount: $paid);
    if ($via === SettledVia::Stripe) {
        $first->fresh()->update(['settled_via' => SettledVia::Stripe, 'payment_reference' => 'pi_0']);
        StripeCheckoutSettlement::create(['session_id' => 'cs_test_0', 'payment_installment_id' => $first->id, 'payment_intent_id' => 'pi_0', 'amount' => $paid, 'applied' => true]);
    }
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());
    $fake = new FakeStripeHttpClient([['status' => 200, 'body' => ['id' => 're_1', 'object' => 'refund', 'amount' => $paid, 'status' => 'succeeded']]]);
    ApiRequestor::setHttpClient($fake);
    $plan = $first->plan->fresh();
    $decisions = [$first->public_id => ['action' => $action, 'amount' => $action === 'credit' ? $paid : null]];

    expect(fn () => app(SettlePaymentPlan::class)($plan, $decisions, staffMember()))
        ->toThrow(ValidationException::class, __('payments.settleOffsetFinalOpen', ['number' => $final->number]))
        ->and($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->count())->toBe(0)
        ->and(CreditNoteRefundAttempt::query()->count())->toBe(0)
        ->and($plan->fresh()->isSettled())->toBeFalse()
        ->and($final->fresh()->isCancelled())->toBeFalse();

    // The way out the message names.
    app(CancelInvoice::class)(offsetFresh($final), CancellationKind::Void, 'x');
    app(SettlePaymentPlan::class)($plan->fresh(), $decisions, staffMember());

    expect($plan->fresh()->isSettled())->toBeTrue();
})->with([[55_000, 'credit'], [20_000, 'keep'], [20_000, 'credit']])->with([SettledVia::Transfer, SettledVia::Stripe]);

it('writes nothing when the § 19 deposit of an open Schlussrechnung is already credited', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'dep', amount: 55_000);
    offsetSwitch();
    app(IssueInvoice::class)($second->fresh());
    app(IssueCreditNote::class)(offsetFresh($deposit), 10_000, 'Kulanz', staffMember());
    $decisions = [$first->public_id => ['action' => 'credit', 'amount' => 55_000]];

    expect(fn () => app(SettlePaymentPlan::class)($first->plan->fresh(), $decisions, staffMember()))
        ->toThrow(ValidationException::class, __('payments.cancelOffsetCredited'))
        ->and(CreditNote::query()->count())->toBe(1);
});

it('writes nothing when an open rate on a paid § 19 invoice would need a Gutschrift', function () {
    [$first, $second, $third] = taxedPlan(['standard' => 100_000], [40_000, 30_000, 30_000]);
    $project = $first->plan->case;
    $deposit = app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => '1. Rate', 'installment' => $first->fresh()],
        ['title' => '2. Rate', 'installment' => $second->fresh()],
    ], '2026-09-01');
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'dep', amount: 40_000);
    offsetSwitch();
    $final = app(IssueInvoice::class)($third->fresh());
    $plan = $first->plan->fresh();

    expect(fn () => app(SettlePaymentPlan::class)($plan, [], staffMember()))
        ->toThrow(ValidationException::class, __('payments.settleOffsetFinalOpen', ['number' => $final->number]))
        ->and(CreditNote::query()->count())->toBe(0);

    app(CancelInvoice::class)(offsetFresh($final), CancellationKind::Void, 'x');
    app(SettlePaymentPlan::class)($plan->fresh(), [], staffMember());

    expect($plan->fresh()->isSettled())->toBeTrue();
});

it('books no pending Stripe refund onto the § 19 deposit of an open Schlussrechnung', function () {
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_offset',
    ]);
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'dep', amount: 55_000);
    offsetSwitch();
    $final = app(IssueInvoice::class)($second->fresh());
    CreditNoteRefundAttempt::create([
        'invoice_id' => $deposit->id, 'refund_installment_id' => $first->id, 'request_token' => 'hanging', 'amount' => 10_000, 'refund_amount' => 10_000, 'status' => 'pending',
        'steps' => [['step_key' => 'hanging:0', 'payment_intent_id' => 'pi_0', 'amount' => 10_000, 'status' => 'succeeded', 'stripe_refund_id' => 're_0']],
    ]);

    expect(fn () => app(SettlePaymentPlan::class)($first->plan->fresh(), [], staffMember()))
        ->toThrow(ValidationException::class, __('payments.settleOffsetFinalOpen', ['number' => $final->number]))
        ->and(CreditNote::query()->count())->toBe(0);
});

it('F2 gives the editor the figures of the document it previews', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    app(IssueInvoice::class)($first);
    offsetSwitch();
    $rate = $second->fresh();

    $figures = $this->actingAs(staffMember(StaffRole::Admin), 'staff')->postJson('/rechnungen/vorschau', [
        'case_id' => $rate->plan->case->public_id, 'format' => 'figures',
        'items' => [['installment_id' => $rate->public_id]],
    ])->assertOk()->json('figures');

    expect([$figures['net'], $figures['vatAmount'], $figures['total'], $figures['offset'], $figures['gross']])
        ->toBe([84_034, 15_966, 100_000, 55_000, 45_000]);
});

it('F2 splits a mixed rate in the editor by category', function () {
    offsetSwitch();
    [$first] = taxedPlan(['standard' => 60_000, 'reduced' => 40_000], [55_000, 45_000]);

    $figures = $this->actingAs(staffMember(StaffRole::Admin), 'staff')->postJson('/rechnungen/vorschau', [
        'case_id' => $first->plan->case->public_id, 'format' => 'figures',
        'items' => [['installment_id' => $first->public_id]],
    ])->assertOk()->json('figures');
    $issued = InvoiceFigures::forInvoice(offsetFresh(app(IssueInvoice::class)($first->fresh())));

    expect($figures['vatLines'])->toHaveCount(2)->toEqual($issued->rates)
        ->and($figures['gross'])->toBe(55_000);
});

it('F3 F4 prints the category rates and no § 19 note on a Schlussrechnung taxed after the switch', function (array $amounts) {
    [$first, $second] = taxedPlan(['standard' => 60_000, 'reduced' => 40_000], $amounts);
    offsetSwitch();
    app(IssueInvoice::class)($first->fresh());
    $rate = $second->fresh();
    $preview = $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen/vorschau', [
        'case_id' => $rate->plan->case->public_id, 'items' => [['installment_id' => $rate->public_id]],
    ])->assertOk()->getContent();
    $final = offsetFresh(app(IssueInvoice::class)($rate));
    $merge = app(InvoiceMergeData::class)->forInvoice($final)['invoice'];

    expect($preview)->not->toContain('§ 19 UStG')
        ->and(array_column($merge['lines'], 'vatRate', 'title'))->toBe(['standard' => '19 %', 'reduced' => '7 %'])
        ->and($merge['totalGross'])->toBe(DocumentMergeData::money(100_000))
        ->and($merge['totalVat'])->toBe(DocumentMergeData::money(9_580 + 2_617));
})->with([[[55_000, 45_000]]]);

it('deducts every earlier invoice from the whole Leistung once', function () {
    [$first, $second, $third] = taxedPlan(['standard' => 100_000], [55_000, 30_000, 15_000]);
    app(IssueInvoice::class)($first);
    offsetSwitch();
    app(IssueInvoice::class)($second->fresh());
    $final = offsetFresh(app(IssueInvoice::class)($third->fresh()));

    expect(app(InvoiceMergeData::class)->forInvoice($final)['invoice']['totalGross'])->toBe(DocumentMergeData::money(100_000));
});

it('says that the Leistung total under net positions includes VAT', function () {
    offsetSwitch();
    app(UpdateStudioSetting::class)('prices_include_vat', false, null);
    [$first, $second] = taxedPlan(['standard' => 119_000], [59_500, 59_500]);
    app(IssueInvoice::class)($first);
    $final = offsetFresh(app(IssueInvoice::class)($second->fresh()));

    expect(app(RenderInvoicePdf::class)->forInvoice($final))->toContain('Gesamtbetrag der Leistung inkl. USt');
});

it('asks for no storno when an earlier run already credited more than this one would', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    app(RecordInvoicePayment::class)(offsetFresh($deposit), SettledVia::Transfer, '2026-08-20', 'dep', amount: 55_000);
    $plan = $first->plan->fresh();
    $key = "settle:{$plan->public_id}:{$first->public_id}";
    app(IssueCreditNote::class)(offsetFresh($deposit), 10_000, 'x', staffMember(), idempotencyKey: $key, settlementKey: $key, refundInstallment: $first->fresh(), skipStripeRefund: true, refundAmount: 10_000);
    offsetSwitch();
    app(IssueInvoice::class)($second->fresh());

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [], staffMember()))
        ->toThrow(ValidationException::class, __('payments.settleAlreadyExceedsAmount', ['refunded' => 100]));
});
