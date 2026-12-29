<?php

use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\DetectOverdueInstallments;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

function stornoableInstallment(): PaymentInstallment
{
    Storage::fake('documents');
    Bus::fake();

    $installment = invoiceablePlan();
    app(IssueInvoice::class)($installment);

    return $installment->fresh();
}

it('hands a corrected amount back to the plan as a fresh scheduled rate, total untouched', function () {
    $installment = stornoableInstallment();
    $plan = $installment->plan;
    $amount = $installment->amount;

    app(CancelInvoice::class)($installment->invoice, CancellationKind::Correction, 'Falscher Empfänger');

    $plan->refresh()->load('installments');

    expect($plan->total)->toBe(150_000)
        ->and($plan->installments)->toHaveCount(3);

    $replacement = $plan->installments->firstWhere('awaits_invoice', true);

    expect($replacement->amount)->toBe($amount)
        ->and($replacement->status)->toBe(PaymentInstallmentStatus::Scheduled)
        ->and($replacement->invoice_id)->toBeNull()
        ->and($replacement->due_on->format('Y-m-d'))->toBe('2026-09-01');
});

it('lowers the plan total when the work itself falls away', function () {
    $installment = stornoableInstallment();
    $plan = $installment->plan;

    app(CancelInvoice::class)($installment->invoice, CancellationKind::Void, 'Termin abgesagt');

    $plan->refresh()->load('installments');

    expect($plan->total)->toBe(150_000 - $installment->amount)
        ->and($plan->installments)->toHaveCount(2)
        ->and($plan->installments->reject->isCancelled())->toHaveCount(1);
});

it('keeps the number, the date and the document on the cancelled invoice', function () {
    $installment = stornoableInstallment();
    $invoice = $installment->invoice;

    app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Termin abgesagt');

    $invoice->refresh();

    expect($invoice->number)->toStartWith('RE-')
        ->and($invoice->issued_at)->not->toBeNull()
        ->and($invoice->status())->toBe('cancelled')
        ->and($invoice->cancellation_kind)->toBe(CancellationKind::Void)
        ->and($invoice->cancellation_reason)->toBe('Termin abgesagt')
        ->and($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled)
        ->and($installment->fresh()->invoice_id)->toBe($invoice->id);
});

// #480: the whole document goes, every rate on it.
it('retires every rate an invoice carries', function () {
    Storage::fake('documents');
    Bus::fake();

    $rates = invoiceablePlan()->plan->installments()->orderBy('sort_order')->get();
    $invoice = app(IssueInvoice::class)($rates);

    app(CancelInvoice::class)($invoice, CancellationKind::Correction, 'Falscher Empfänger');

    $plan = $rates->first()->plan->fresh()->load('installments');

    expect($rates->map->fresh()->pluck('status')->unique()->all())->toBe([PaymentInstallmentStatus::Cancelled])
        ->and($plan->total)->toBe(150_000)
        ->and($plan->installments->reject->isCancelled())->toHaveCount(2);
});

it('refuses a paid rate — that is a Gutschrift, not a Storno', function () {
    $installment = stornoableInstallment();
    $installment->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => $installment->amount]);

    expect(fn () => app(CancelInvoice::class)($installment->invoice, CancellationKind::Void, 'Zu viel berechnet'))
        ->toThrow(ValidationException::class);

    expect($installment->fresh()->cancelled_at)->toBeNull();
});

it('refuses when a payment lands after the invoice was loaded', function () {
    $installment = stornoableInstallment();
    $invoice = $installment->invoice->load('installments');

    PaymentInstallment::whereKey($installment->id)->update([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_amount' => $installment->amount,
    ]);

    expect(fn () => app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Zu viel berechnet'))
        ->toThrow(ValidationException::class);

    expect($invoice->fresh()->isCancelled())->toBeFalse()
        ->and($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
});

it('refuses an invoice that is already cancelled', function () {
    $installment = stornoableInstallment();
    app(CancelInvoice::class)($installment->invoice, CancellationKind::Void, 'Vertippt');

    expect(fn () => app(CancelInvoice::class)($installment->invoice->fresh(), CancellationKind::Void, 'Vertippt'))
        ->toThrow(ValidationException::class);
});

it('leaves a cancelled rate out of overdue detection', function () {
    $installment = stornoableInstallment();
    $installment->plan->installments()->where('id', '!=', $installment->id)->update(['due_on' => now()->addMonth()]);
    $installment->update(['due_on' => now()->subMonth()]);

    app(CancelInvoice::class)($installment->invoice, CancellationKind::Void, 'Termin abgesagt');

    expect(app(DetectOverdueInstallments::class)())->toBe(0)
        ->and($installment->fresh()->overdue_notified_at)->toBeNull();
});

it('refuses to issue a second invoice for a cancelled rate', function () {
    $installment = stornoableInstallment();

    app(CancelInvoice::class)($installment->invoice, CancellationKind::Correction, 'Falscher Betrag');

    expect(fn () => app(IssueInvoice::class)($installment->fresh()))
        ->toThrow(ValidationException::class);
});

function replacementRate(PaymentInstallment $installment): PaymentInstallment
{
    return $installment->plan->installments()->whereNull('invoice_id')->where('awaits_invoice', true)->sole();
}

it('does not flag a replacement rate as late until it has an invoice again', function () {
    $installment = stornoableInstallment();
    app(CancelInvoice::class)($installment->invoice, CancellationKind::Correction, 'Falscher Empfänger');
    $replacement = replacementRate($installment);
    $replacement->update(['due_on' => today()->subDays(3)]);

    expect($replacement->fresh()->isLate())->toBeFalse()
        ->and(PaymentInstallment::query()->whereKey($replacement->id)->overdue()->exists())->toBeFalse();

    app(DetectOverdueInstallments::class)();

    // AURIC-326: the studio hears that the invoice is missing.
    expect($replacement->fresh()->isLate())->toBeFalse()
        ->and($replacement->fresh()->overdue_notified_at)->not->toBeNull();

    // AURIC-341: issued after its date, it is payable within the studio's term.
    app(IssueInvoice::class)($replacement->fresh());
    expect($replacement->fresh()->isLate())->toBeFalse();

    $this->travelTo($replacement->fresh()->payableOn()->addDay()->setTime(10, 0));
    app(DetectOverdueInstallments::class)();

    expect($replacement->fresh()->isLate())->toBeTrue()
        ->and($replacement->fresh()->overdue_notified_at)->not->toBeNull();
});

it('refuses Storno on a dated tick without paid_amount without pointing to a rejected Gutschrift', function () {
    $installment = stornoableInstallment();
    $installment->update([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_on' => '2026-07-01',
        'paid_amount' => 0,
        'settled_via' => null,
    ]);
    $invoice = $installment->invoice->fresh();

    expect(fn () => app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Fehler'))
        ->toThrow(ValidationException::class, __('payments.cancelAmountlessUndoRefused'));
    expect(__('payments.cancelAmountlessUndoRefused'))->not->toContain('Gutschrift')
        ->and(__('payments.cancelAmountlessUndoRefused'))->toContain('Rückgängig');

    // On a settled plan, Rückgängig is unavailable too, so the message names no unavailable path.
    $installment->plan->forceFill(['settled_at' => now()])->save();
    expect(fn () => app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Void, 'Fehler'))
        ->toThrow(ValidationException::class, __('payments.cancelAmountlessRefused'));
    expect(__('payments.cancelAmountlessRefused'))->not->toContain('Gutschrift')
        ->and(__('payments.cancelAmountlessRefused'))->not->toContain('Rückgängig');

    // Unsettle and take the real path shown in the UI: Rückgängig, then Storno succeeds.
    $installment->plan->forceFill(['settled_at' => null])->save();
    app(UndoInstallmentPayment::class)($installment->fresh());
    app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Void, 'Fehler');

    expect($invoice->fresh()->isCancelled())->toBeTrue();
});

it('refuses a stale second Storno under lock without duplicating replacement rates or decrementing plan total twice', function () {
    $installment = stornoableInstallment();
    $plan = $installment->plan;
    $stale = $installment->invoice->fresh(['installments']);

    app(CancelInvoice::class)($installment->invoice->fresh(), CancellationKind::Correction, 'Erster Storno');
    $countAfterFirst = $plan->installments()->count();
    $totalAfterFirst = (int) $plan->fresh()->total;

    expect(fn () => app(CancelInvoice::class)($stale, CancellationKind::Correction, 'Zweiter Storno'))
        ->toThrow(ValidationException::class, __('payments.cancelNotInvoiced'));

    expect($plan->installments()->count())->toBe($countAfterFirst)
        ->and((int) $plan->fresh()->total)->toBe($totalAfterFirst);
});

it('requires every amountless paid rate on a multi-rate invoice to be undoable before recommending Rückgängig', function () {
    Storage::fake('documents');
    Bus::fake();

    $rates = invoiceablePlan()->plan->installments()->orderBy('sort_order')->get();
    $invoice = app(IssueInvoice::class)($rates);
    [$first, $second] = $rates->map->fresh()->all();

    // First is undoable (settled_via = null), second is genuine Stripe Checkout (not undoable).
    $first->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-07-01', 'paid_amount' => 0, 'settled_via' => null]);
    $second->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-07-02', 'paid_amount' => 0, 'settled_via' => SettledVia::Stripe]);
    $second->stripeCheckoutSettlements()->create(['session_id' => 'cs_storno_amountless']);

    expect(fn () => app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Void, 'Fehler'))
        ->toThrow(ValidationException::class, __('payments.cancelAmountlessRefused'));
});
