<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\MergeDataSnapshot;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** @return array{ClientCase, PaymentPlan} */
function tickConflictPlan(string $vatMode = 'standard'): array
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    $project = bookedContactProject();
    $quoteA = auric444cQuote($project, $vatMode === 'small_business' ? 119_000 : 100_000, $vatMode === 'small_business' ? 0 : 1900);
    $quoteB = auric444cQuote($project, $vatMode === 'small_business' ? 53_500 : 50_000, $vatMode === 'small_business' ? 0 : 700);
    $plan = app(CreatePaymentPlan::class)($project, 172_500, ['2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01']);

    [$r0, $r1, $r2, $r3] = $plan->installments()->get()->all();
    $r0->update(['amount' => 35_700, 'quote_id' => $quoteA->id]);
    $r1->update(['amount' => 40_000, 'quote_id' => $quoteA->id]);
    $r2->update(['amount' => 43_300, 'quote_id' => $quoteA->id]);
    $r3->update(['amount' => 53_500, 'quote_id' => $quoteB->id]);

    return [$project->fresh(), $plan->fresh('installments')];
}

// --- AURIC-801: stale tab payment-date conflict detection --------------------

it('detects stale expected_paid_on on dated and undated ticks across Schlussrechnung, Storno, Teilzahlung, §19/USt and two quotes', function (string $vatMode) {
    [$project, $plan] = tickConflictPlan($vatMode);
    [$rUndated, $rPartial, $rFinal, $rQuoteB] = $plan->installments->all();

    // rUndated: undated legacy tick; rFinal: dated tick on Schlussrechnung; rPartial: Teilzahlung; rQuoteB: Storno.
    $rUndated->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => null, 'paid_amount' => 35_700, 'settled_via' => null]);
    $rFinal->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-10', 'paid_amount' => 43_300, 'settled_via' => null]);

    $invUndated = app(IssueInvoice::class)($rUndated->fresh())->fresh();
    $invPartial = app(IssueInvoice::class)($rPartial->fresh())->fresh();
    $invFinal = app(IssueInvoice::class)($rFinal->fresh())->fresh(); // Schlussrechnung
    $invQuoteB = app(IssueInvoice::class)($rQuoteB->fresh())->fresh();

    app(MarkInstallmentPaid::class)($rPartial->fresh(), SettledVia::Transfer, '2026-08-11', 'PART', amount: 10_000);
    app(CancelInvoice::class)($invQuoteB->fresh(), CancellationKind::Void, 'Entfällt');

    // Freeze PDF + snapshot on Schlussrechnung.
    $pdfPath = "invoices/{$invFinal->tenant_id}/{$invFinal->public_id}.pdf";
    app(RenderInvoicePdf::class)->forInvoice($invFinal->fresh(), snapshotPath: $pdfPath);
    Storage::disk('documents')->put($pdfPath, '%PDF-1.4 frozen-801');
    $invFinal->update(['pdf_path' => $pdfPath, 'sent_at' => now()]);
    $frozenPdf = Storage::disk('documents')->get($pdfPath);
    $frozenSnapshot = Storage::disk('documents')->get(MergeDataSnapshot::pathFor($pdfPath));

    $admin = staffMember(StaffRole::Admin);

    // 1. Undated tick: Tab 1 saves 2026-08-05; stale Tab 2 (expected_paid_on: null) is rejected naming 05.08.2026.
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invUndated->public_id}")
        ->patch("/raten/{$rUndated->public_id}/eingang", ['paid_on' => '2026-08-05', 'expected_paid_on' => null])
        ->assertRedirect("/rechnungen/{$invUndated->public_id}")
        ->assertSessionHasNoErrors();

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invUndated->public_id}")
        ->patch("/raten/{$rUndated->public_id}/eingang", ['paid_on' => '2026-08-06', 'expected_paid_on' => null])
        ->assertRedirect("/rechnungen/{$invUndated->public_id}")
        ->assertSessionHasErrors(['paid_on' => __('payments.tickDateChanged', ['date' => '05.08.2026'])]);

    expect($rUndated->fresh()->paid_on?->toDateString())->toBe('2026-08-05');

    // 2. Dated tick on Schlussrechnung: Tab 1 changes 2026-08-10 -> 2026-08-07; stale Tab 2 is rejected naming 07.08.2026.
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invFinal->public_id}")
        ->patch("/raten/{$rFinal->public_id}/eingang", ['paid_on' => '2026-08-07', 'expected_paid_on' => '2026-08-10'])
        ->assertRedirect("/rechnungen/{$invFinal->public_id}")
        ->assertSessionHasNoErrors();

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invFinal->public_id}")
        ->patch("/raten/{$rFinal->public_id}/eingang", ['paid_on' => '2026-08-09', 'expected_paid_on' => '2026-08-10'])
        ->assertRedirect("/rechnungen/{$invFinal->public_id}")
        ->assertSessionHasErrors(['paid_on' => __('payments.tickDateChanged', ['date' => '07.08.2026'])]);

    expect($rFinal->fresh()->paid_on?->toDateString())->toBe('2026-08-07')
        ->and($invFinal->was_final)->toBeTrue()
        ->and(Storage::disk('documents')->get($pdfPath))->toBe($frozenPdf)
        ->and(Storage::disk('documents')->get(MergeDataSnapshot::pathFor($pdfPath)))->toBe($frozenSnapshot);

    // Portal and saved state agree.
    $portal = PortalPaymentPlanData::forCase($project->fresh());
    expect($portal->paidTotal)->toBe(89_000)
        ->and($portal->openTotal)->toBe(30_000);
})->with(['standard', 'small_business']);

it('reports when a dated tick was reverted to undated between tabs', function () {
    [, $plan] = tickConflictPlan();
    $rate = $plan->installments->first();
    $rate->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => null, 'paid_amount' => 35_700, 'settled_via' => null]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->from('/')
        ->patch("/raten/{$rate->public_id}/eingang", ['paid_on' => '2026-08-08', 'expected_paid_on' => '2026-08-10'])
        ->assertRedirect('/')
        ->assertSessionHasErrors(['paid_on' => __('payments.tickDateChangedToUndated')]);

    expect($rate->fresh()->paid_on)->toBeNull();
});

// --- AURIC-803: clean validation error instead of raw 422 on stale date save -

it('returns clean German installment error on stale date save after Storno on Schlussrechnung, undone payment and deleted rate', function () {
    [$project, $plan] = tickConflictPlan();
    [$rDeposit, $rSecond, $rFinal] = $plan->installments->all();

    $rDeposit->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-10', 'paid_amount' => 35_700, 'settled_via' => null]);
    $rSecond->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-10', 'paid_amount' => 40_000, 'settled_via' => null]);
    $rFinal->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-10', 'paid_amount' => 43_300, 'settled_via' => null]);

    $invDeposit = app(IssueInvoice::class)($rDeposit->fresh())->fresh();
    $invSecond = app(IssueInvoice::class)($rSecond->fresh())->fresh();
    $invFinal = app(IssueInvoice::class)($rFinal->fresh())->fresh(); // Schlussrechnung

    $pdfPath = "invoices/{$invFinal->tenant_id}/{$invFinal->public_id}.pdf";
    app(RenderInvoicePdf::class)->forInvoice($invFinal->fresh(), snapshotPath: $pdfPath);
    Storage::disk('documents')->put($pdfPath, '%PDF-1.4 frozen-803');
    $invFinal->update(['pdf_path' => $pdfPath, 'sent_at' => now()]);
    $frozenPdf = Storage::disk('documents')->get($pdfPath);

    $admin = staffMember(StaffRole::Admin);

    // 1. Storno on Schlussrechnung -> clean redirect back with tickDateCancelled, not raw 422.
    app(UndoInstallmentPayment::class)($rFinal->fresh());
    app(CancelInvoice::class)($invFinal->fresh(), CancellationKind::Void, 'Entfällt');

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invFinal->public_id}")
        ->patch("/raten/{$rFinal->public_id}/eingang", ['paid_on' => '2026-08-05', 'expected_paid_on' => '2026-08-10'])
        ->assertRedirect("/rechnungen/{$invFinal->public_id}")
        ->assertSessionHasErrors(['installment' => __('payments.tickDateCancelled')]);

    expect($rFinal->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled)
        ->and($rFinal->fresh()->paid_on)->toBeNull()
        ->and(Storage::disk('documents')->get($pdfPath))->toBe($frozenPdf);

    // 2. Payment undone / replaced by partial payment -> clean redirect back with tickDateNotEditable.
    app(UndoInstallmentPayment::class)($rSecond->fresh());
    app(MarkInstallmentPaid::class)($rSecond->fresh(), SettledVia::Transfer, '2026-08-12', 'PART-803', amount: 10_000);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invSecond->public_id}")
        ->patch("/raten/{$rSecond->public_id}/eingang", ['paid_on' => '2026-08-05', 'expected_paid_on' => '2026-08-10'])
        ->assertRedirect("/rechnungen/{$invSecond->public_id}")
        ->assertSessionHasErrors(['installment' => __('payments.tickDateNotEditable')]);

    expect($rSecond->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $rSecond->fresh()->paid_amount)->toBe(10_000)
        ->and($rSecond->fresh()->paid_on?->toDateString())->toBe('2026-08-12');

    // 3. Rate deleted concurrently between load and lock -> clean redirect back with tickDateMissing.
    $rUnissued = $plan->installments()->create([
        'amount' => 10_000,
        'due_on' => '2026-12-15',
        'sort_order' => 5,
        'status' => PaymentInstallmentStatus::Paid,
        'paid_on' => '2026-08-10',
        'paid_amount' => 10_000,
        'settled_via' => null,
    ]);
    $plan->increment('total', 10_000);

    $deleted = false;
    Event::listen('eloquent.retrieved: '.PaymentInstallment::class, function (PaymentInstallment $loaded) use ($rUnissued, &$deleted) {
        if ($deleted || $loaded->id !== $rUnissued->id) {
            return;
        }
        $deleted = true;
        DB::table('payment_installments')->where('id', $rUnissued->id)->delete();
    });

    $this->actingAs($admin, 'staff')
        ->from("/auftraege/{$project->public_id}")
        ->patch("/raten/{$rUnissued->public_id}/eingang", ['paid_on' => '2026-08-05', 'expected_paid_on' => '2026-08-10'])
        ->assertRedirect("/auftraege/{$project->public_id}")
        ->assertSessionHasErrors(['installment' => __('payments.tickDateMissing')]);

    expect($deleted)->toBeTrue()
        ->and(PaymentInstallment::find($rUnissued->id))->toBeNull();

    // Portal and Studio invoice view remain consistent and reload cleanly.
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invFinal->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.row.status', 'cancelled')
            ->where('invoice.editableTicks', []));

    expect(PortalPaymentPlanData::forCase($project->fresh())->paidTotal)->toBe(45_700);
});
