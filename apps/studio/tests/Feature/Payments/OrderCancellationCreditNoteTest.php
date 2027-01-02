<?php

use App\Automation\Actions\SendFirstPaymentReminder;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Documents\Actions\SeedStarterTemplates;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\CreditNoteSent;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Reporting\Support\CashFlowForecast;
use App\Settings\Actions\UpdateStudioSetting;
use App\Staff\Screens\ReadStartOfDay;
use App\Support\Surface;
use App\Tax\Support\TaxCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake([RenderInvoiceJob::class, RenderCreditNoteJob::class]);
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/**
 * @return array{0: ClientCase, 1: PaymentPlan, 2: PaymentInstallment, 3: Invoice}
 */
function cancelledOrderRateSetup(
    User $admin,
    int $amount = 50_000,
    bool $mixedVat = false,
    bool $cancelShoot = true,
    ?int $partialPaid = null,
    bool $stripe = false,
): array {
    $contact = Contact::factory()->create([
        'name' => 'Storno Kunde',
        'email' => 'storno.'.uniqid().'@example.test',
    ]);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $shoot = Shoot::factory()->for($project, 'case')->create([
        'is_primary' => true,
        'cancelled_at' => $cancelShoot ? now() : null,
    ]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-ST-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    if ($mixedVat) {
        $quote->items()->createMany([
            ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 25_210, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 18_692, 'vat_rate' => 700, 'sort_order' => 1],
        ]);
    } else {
        $quote->items()->create([
            'title' => 'Fotografie',
            'quantity' => 1,
            'unit_price' => 42_017,
            'vat_rate' => 1900,
            'sort_order' => 0,
        ]);
    }

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, $amount, [today()->subDays(10)->toDateString()]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin)->fresh(['installments', 'items', 'creditNotes']);

    if ($partialPaid !== null && $partialPaid > 0) {
        if ($stripe) {
            $status = $partialPaid >= $amount ? PaymentInstallmentStatus::Paid : PaymentInstallmentStatus::Partial;
            $rate->update([
                'status' => $status,
                'settled_via' => SettledVia::Stripe,
                'paid_on' => today()->subDays(5)->toDateString(),
                'paid_amount' => $partialPaid,
                'payment_reference' => 'pi_st_'.$rate->id,
            ]);
            StripeCheckoutSettlement::create([
                'session_id' => 'cs_test_st_'.$rate->id,
                'payment_installment_id' => $rate->id,
                'payment_intent_id' => 'pi_st_'.$rate->id,
                'amount' => $partialPaid,
                'applied' => true,
            ]);
        } else {
            app(MarkInstallmentPaid::class)(
                $rate->fresh(),
                SettledVia::Transfer,
                today()->subDays(5)->toDateString(),
                'UEB-ST-'.$rate->id,
                $admin,
                amount: $partialPaid >= $amount ? null : $partialPaid,
            );
        }
    }

    return [$project->fresh(), $plan->fresh(), $rate->fresh(), $invoice->fresh(['installments', 'items', 'creditNotes'])];
}

it('ST-01: SettlePaymentPlan on open partial rate cancels unpaid share, refunds chosen amount (manual/Stripe/skip), leaves 0 open and keeps Einbehalt refundable afterwards', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st01',
    ]);

    // A) Keep (Behalten) 200 € of 500 € partial rate: 300 € unpaid cancelled as GS (refund_amount = 0), 0 Stripe calls, 0 € open, 200 € still refundable afterwards
    [$projA, $planA, $rateA, $invA] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: true);

    $fakeEmpty = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeEmpty);

    try {
        $planDataA = PaymentPlanData::fromModel($planA->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
        expect($planDataA->installments[0]->settleCreditable)->toBe(20_000);

        app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'keep']], $admin);

        $invAFresh = $invA->fresh(['installments', 'creditNotes']);
        $noteA = $invAFresh->creditNotes->sole();

        expect($fakeEmpty->requests)->toHaveCount(0)
            ->and($planA->fresh()->isSettled())->toBeTrue()
            ->and((int) $noteA->amount)->toBe(30_000)
            ->and((int) $noteA->refund_amount)->toBe(0)
            ->and($invAFresh->openAmount())->toBe(0)
            ->and($invAFresh->refundableAmount())->toBe(20_000)
            ->and(PortalPaymentPlanData::forCase($projA->fresh())->openTotal)->toBe(0)
            ->and(CashFlowForecast::build()['overdue'])->toBe(0);

        // No reminder possible on 0 € open
        expect(fn () => app(SendFirstPaymentReminder::class)($invAFresh, $admin, 'Erinnerung', 'Text', $rateA->public_id))
            ->toThrow(ValidationException::class);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // B) Partial refund (120 € refund, 80 € Einbehalt) via Stripe on 200/500 € rate: GS = 420 €, Stripe refund = 120 € (NOT 420 €!), 0 € open, GoBD = 80 €, 80 € still refundable
    [$projB, $planB, $rateB, $invB] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: true);

    $fakeB = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_st01_b', 'object' => 'refund', 'amount' => 12_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeB);

    try {
        $this->actingAs($admin, 'staff')
            ->post("/zahlungsplaene/{$planB->public_id}/abwickeln", [
                'decisions' => [$rateB->public_id => ['action' => 'credit', 'amount' => 12_000]],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $invBFresh = $invB->fresh(['installments', 'creditNotes']);
        $noteB = $invBFresh->creditNotes->sole();

        expect($fakeB->requests)->toHaveCount(1)
            ->and((int) $noteB->amount)->toBe(42_000)
            ->and((int) $noteB->refund_amount)->toBe(12_000)
            ->and($noteB->stripe_refund_id)->toBe('re_st01_b')
            ->and($invBFresh->openAmount())->toBe(0)
            ->and($invBFresh->amount() - $invBFresh->creditedAmount())->toBe(8_000)
            ->and($invBFresh->refundableAmount())->toBe(8_000);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // C) Full refund (200 €) with without_stripe_refund = true: GS = 500 €, refund_amount = 200 €, 0 Stripe calls, skipped marker set, 0 € refundable
    [, $planC, $rateC, $invC] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: true);

    $fakeC = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeC);

    try {
        $this->actingAs($admin, 'staff')
            ->post("/zahlungsplaene/{$planC->public_id}/abwickeln", [
                'decisions' => [$rateC->public_id => ['action' => 'credit', 'amount' => 20_000, 'without_stripe_refund' => true]],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $invCFresh = $invC->fresh(['installments', 'creditNotes']);
        $noteC = $invCFresh->creditNotes->sole();

        expect($fakeC->requests)->toHaveCount(0)
            ->and((int) $noteC->amount)->toBe(50_000)
            ->and((int) $noteC->refund_amount)->toBe(20_000)
            ->and($noteC->stripe_refund_skipped_at)->not->toBeNull()
            ->and($invCFresh->openAmount())->toBe(0)
            ->and($invCFresh->refundableAmount())->toBe(0);
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('ST-02: mixed-VAT partial cancellation splits tax lines cent-exact pro-rata and allows refunding remaining Einbehalt after settlement', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    [$proj, $plan, $rate, $inv] = cancelledOrderRateSetup($admin, 50_000, mixedVat: true, partialPaid: 20_000, stripe: false);
    $origFigures = InvoiceFigures::forInvoice($inv);
    expect(count($origFigures->rates))->toBe(2);

    // 1) Settle with 120 € refund (80 € Einbehalt) -> GS-1 = 420 € (300 € unpaid + 120 € refund), cent-exact pro-rata across 19 % & 7 %
    app(SettlePaymentPlan::class)($plan->fresh(), [$rate->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    $invFresh = $inv->fresh(['installments', 'creditNotes', 'items']);
    $gs1 = $invFresh->creditNotes->sole();
    $gs1Sum = array_sum(array_map(fn (array $line) => $line['net'] + $line['vat'], $gs1->tax_lines ?? []));

    expect((int) $gs1->amount)->toBe(42_000)
        ->and((int) $gs1->refund_amount)->toBe(12_000)
        ->and($gs1->tax_lines)->toHaveCount(2)
        ->and($gs1Sum)->toBe(42_000)
        ->and($invFresh->openAmount())->toBe(0)
        ->and($invFresh->refundableAmount())->toBe(8_000);

    // 2) AFTER settlement: refund 30 € of remaining 80 € Einbehalt via Studio UI, then remaining 50 € via REST API/MCP
    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('ownCreditBlockedMessage', null)
            ->where('isOrderCancelled', true)
            ->where('creditable', 8_000));

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$inv->public_id}/gutschrift", [
            'amount' => 3_000,
            'refund_amount' => 3_000,
            'reason' => 'Teilerstattung Einbehalt',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st02-rest-50')
        ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
            'amount' => 5_000,
            'reason' => 'Rest Einbehalt erstattet',
        ])
        ->assertCreated();

    // Exact cent-level conservation across all 3 credit notes vs original mixed-VAT invoice
    $allNotes = $inv->fresh(['creditNotes'])->creditNotes;
    expect($allNotes)->toHaveCount(3)
        ->and($inv->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(0);

    foreach ($origFigures->rates as $origLine) {
        $sumNet = (int) $allNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $allNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }

    // Further credit attempt rejected with 422
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st02-over')
        ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
            'amount' => 100,
            'reason' => 'Zu viel',
        ])
        ->assertUnprocessable();
});

it('ST-03: allows partial and full cancellation credits BEFORE settlement via UI, preview, and API/MCP for partial and full payments across single and mixed VAT', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st03',
    ]);

    // A) Partial payment (200/500 €) on cancelled mixed-VAT order BEFORE settlement via UI preview + submit (Stripe)
    [$projA, , , $invA] = cancelledOrderRateSetup($admin, 50_000, mixedVat: true, cancelShoot: true, partialPaid: 20_000, stripe: true);

    $fakeA = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_st03_a', 'object' => 'refund', 'amount' => 12_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeA);

    try {
        useSurface(Surface::ADMIN);
        $this->actingAs($admin, 'staff')
            ->get("/rechnungen/{$invA->public_id}/gutschrift/neu")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ownCreditBlockedMessage', null)
                ->where('isOrderCancelled', true)
                ->where('unpaidPartialAmount', 30_000)
                ->where('creditable', 20_000));

        $this->actingAs($admin, 'staff')
            ->postJson("/rechnungen/{$invA->public_id}/gutschrift/vorschau", [
                'amount' => 42_000,
                'refund_amount' => 12_000,
                'reason' => 'Auftragsstorno',
                'format' => 'mail',
            ])
            ->assertOk();

        $this->actingAs($admin, 'staff')
            ->post("/rechnungen/{$invA->public_id}/gutschrift", [
                'amount' => 42_000,
                'refund_amount' => 12_000,
                'reason' => 'Auftragsstorno',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $invAFresh = $invA->fresh(['installments', 'creditNotes']);
        expect($fakeA->requests)->toHaveCount(1)
            ->and((int) $invAFresh->creditNotes->sole()->amount)->toBe(42_000)
            ->and((int) $invAFresh->creditNotes->sole()->refund_amount)->toBe(12_000)
            ->and($invAFresh->openAmount())->toBe(0)
            ->and($invAFresh->refundableAmount())->toBe(8_000)
            ->and(PortalPaymentPlanData::forCase($projA->fresh())->openTotal)->toBe(0);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // B) Partial payment (200/500 €) on cancelled single-VAT order BEFORE settlement via REST API/MCP with refund_amount + without_stripe_refund
    [, , , $invB] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000, stripe: true);
    $fakeB = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeB);

    try {
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', 'st03-b-skip')
            ->postJson("/api/invoices/{$invB->public_id}/credit-notes", [
                'refund_amount' => 12_000,
                'reason' => 'Storno außerhalb erstattet',
                'without_stripe_refund' => true,
            ])
            ->assertCreated();

        $invBFresh = $invB->fresh(['installments', 'creditNotes']);
        expect($fakeB->requests)->toHaveCount(0)
            ->and((int) $invBFresh->creditNotes->sole()->amount)->toBe(42_000)
            ->and((int) $invBFresh->creditNotes->sole()->refund_amount)->toBe(12_000)
            ->and($invBFresh->creditNotes->sole()->stripe_refund_skipped_at)->not->toBeNull()
            ->and($invBFresh->openAmount())->toBe(0);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // C) Full payment (500/500 €) on cancelled mixed-VAT order BEFORE settlement: partial 150 € refund (350 € Einbehalt) via API succeeds
    [, , , $invC] = cancelledOrderRateSetup($admin, 50_000, mixedVat: true, cancelShoot: true, partialPaid: 50_000, stripe: false);
    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st03-c-partial')
        ->postJson("/api/invoices/{$invC->public_id}/credit-notes", [
            'amount' => 15_000,
            'reason' => 'Storno Teilerstattung',
        ])
        ->assertCreated();

    $invCFresh = $invC->fresh(['installments', 'creditNotes']);
    expect((int) $invCFresh->creditNotes->sole()->amount)->toBe(15_000)
        ->and($invCFresh->creditNotes->sole()->tax_lines)->toHaveCount(2)
        ->and($invCFresh->openAmount())->toBe(0)
        ->and($invCFresh->refundableAmount())->toBe(35_000);
});

it('ST-04: keeps 422 on non-cancelled open partial rates', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    // Active (non-cancelled) order with open partial plan rate -> still 422
    [, , , $invActive] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: false, partialPaid: 20_000, stripe: false);
    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st04-active')
        ->postJson("/api/invoices/{$invActive->public_id}/credit-notes", [
            'amount' => 20_000,
            'reason' => 'Aktiver Auftrag',
        ])
        ->assertUnprocessable();
    expect(CreditNote::query()->where('invoice_id', $invActive->id)->count())->toBe(0);
});

it('ST-05: handles partial Stripe failure on cancellation credit idempotently without double-refunding or double-cancelling unpaid share', function () {
    Cache::store('redis')->flush();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st05',
    ]);

    [, $plan, $rate, $inv] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000, stripe: true);

    // Split 200 € partial Stripe payment across two settlements: 80 € + 120 €
    StripeCheckoutSettlement::query()->where('payment_installment_id', $rate->id)->delete();
    StripeCheckoutSettlement::create([
        'session_id' => 'cs_test_st05_1',
        'payment_installment_id' => $rate->id,
        'payment_intent_id' => 'pi_st05_1',
        'amount' => 8_000,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::create([
        'session_id' => 'cs_test_st05_2',
        'payment_installment_id' => $rate->id,
        'payment_intent_id' => 'pi_st05_2',
        'amount' => 12_000,
        'applied' => true,
    ]);

    // First attempt for 120 € refund (total GS 420 € = 300 € unpaid + 120 € refund):
    // Settlement 1 (80 €) succeeds, Settlement 2 (40 €) fails at Stripe!
    $fake1 = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_st05_1', 'object' => 'refund', 'amount' => 8_000, 'status' => 'succeeded']],
        ['status' => 400, 'body' => ['error' => ['type' => 'invalid_request_error', 'message' => 'temporary error']]],
    ]);
    ApiRequestor::setHttpClient($fake1);

    try {
        expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
            $rate->public_id => ['action' => 'credit', 'amount' => 12_000],
        ], $admin))->toThrow(ValidationException::class);

        // Partial note captured 300 € unpaid + 80 € refunded = 380 € (refund_amount = 80 €); plan still open
        $invMid = $inv->fresh(['installments', 'creditNotes']);
        expect($plan->fresh()->isSettled())->toBeFalse()
            ->and($invMid->openAmount())->toBe(0)
            ->and($invMid->creditedAmount())->toBe(38_000)
            ->and($invMid->refundedAmount())->toBe(8_000);

        // Retry with same confirmed 120 € refund: reconciles Stripe, refunds ONLY remaining 40 € (never 80 € again, never 300 € unpaid again!)
        $fake2 = new FakeStripeHttpClient([
            ['status' => 200, 'body' => ['id' => 're_st05_2', 'object' => 'refund', 'amount' => 4_000, 'status' => 'succeeded']],
        ]);
        ApiRequestor::setHttpClient($fake2);

        app(SettlePaymentPlan::class)($plan->fresh(), [
            $rate->public_id => ['action' => 'credit', 'amount' => 12_000],
        ], $admin);

        $invFinal = $inv->fresh(['installments', 'creditNotes']);
        expect($plan->fresh()->isSettled())->toBeTrue()
            ->and($fake2->requests)->toHaveCount(1)
            ->and($invFinal->creditedAmount())->toBe(42_000)
            ->and($invFinal->refundedAmount())->toBe(12_000)
            ->and($invFinal->openAmount())->toBe(0)
            ->and($invFinal->refundableAmount())->toBe(8_000);
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('ST-06 (Malte #1): PDF, mail, portal and API state only refund_amount as Erstattung when amount != refund_amount, and omit refund wording at 0', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    app(SeedStarterTemplates::class)(['credit-note'], $admin, 'formal');

    // A) 420 € credit note with 120 € refund (300 € unpaid cancelled + 120 € refunded)
    [$projA, $planA, $rateA, $invA] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: false);
    app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);
    $noteA = $invA->fresh(['creditNotes'])->creditNotes->sole();

    $pdfA = app(RenderInvoicePdf::class)->forCreditNote($noteA->fresh(['invoice.items', 'invoice.installments', 'invoice.case', 'invoice.contact', 'template']));
    expect($pdfA)
        ->toContain('420,00')
        ->toContain('Erstattung: 120,00')
        ->not->toContain('Der Betrag wird auf das uns bekannte Konto erstattet.');

    $mailA = (new CreditNoteSent($noteA->fresh(['invoice.contact', 'invoice.case'])))->toMail($invA->contact);
    $mailAHtml = (string) $mailA->render();
    expect($mailAHtml)
        ->toContain('120,00')
        ->not->toContain('420,00');

    // Portal invoice page + payment plan expose refundAmount = 12000 alongside amount = 42000
    StudioSettings::query()->update(['portal_payment_status_enabled' => true]);
    Cache::store('redis')->flush();
    useSurface(Surface::PORTAL);
    $this->actingAs($invA->contact, 'portal')
        ->get("/projekte/{$projA->public_id}/zahlungen/{$invA->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.creditNotes.0.amount', 42_000)
            ->where('invoice.creditNotes.0.refundAmount', 12_000));

    $portalPlanA = PortalPaymentPlanData::forCase($projA->fresh());
    expect($portalPlanA->installments[0]->creditNotes[0]['amount'])->toBe(42_000)
        ->and($portalPlanA->installments[0]->creditNotes[0]['refundAmount'])->toBe(12_000);

    // API exposes refundAmount = 12000
    useSurface(Surface::API);
    $apiA = $this->withHeader('Authorization', "Bearer {$plain}")
        ->getJson('/api/credit-notes')
        ->assertOk()
        ->json('data');
    $rowA = collect($apiA)->firstWhere('id', $noteA->public_id);
    expect($rowA['amount'])->toBe(42_000)
        ->and($rowA['refundAmount'])->toBe(12_000);

    // B) 300 € credit note with 0 € refund (Behalten of 200 € partial payment)
    [$projB, $planB, $rateB, $invB] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: false);
    app(SettlePaymentPlan::class)($planB->fresh(), [$rateB->public_id => ['action' => 'keep']], $admin);
    $noteB = $invB->fresh(['creditNotes'])->creditNotes->sole();

    $pdfB = app(RenderInvoicePdf::class)->forCreditNote($noteB->fresh(['invoice.items', 'invoice.installments', 'invoice.case', 'invoice.contact', 'template']));
    expect($pdfB)
        ->toContain('300,00')
        ->not->toContain('erstattet')
        ->not->toContain('Erstattung');

    $mailB = (new CreditNoteSent($noteB->fresh(['invoice.contact', 'invoice.case'])))->toMail($invB->contact);
    $mailBHtml = (string) $mailB->render();
    expect($mailBHtml)
        ->not->toContain('erstattet')
        ->not->toContain('Erstattung');

    useSurface(Surface::API);
    $apiB = $this->withHeader('Authorization', "Bearer {$plain}")
        ->getJson('/api/credit-notes')
        ->assertOk()
        ->json('data');
    $rowB = collect($apiB)->firstWhere('id', $noteB->public_id);
    expect($rowB['amount'])->toBe(30_000)
        ->and($rowB['refundAmount'])->toBe(0);
});

it('ST-07 (Malte #2 & #3): KPI receivedThisMonth, payment summary, liquidity, DSGVO export use refundedAmount and legacy NULL never yields negative balances', function () {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(10, 0));
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // Project A: 200 € paid this month, Behalten -> GS = 300 €, refund_amount = 0 €
    [$projA, $planA, $rateA, $invA] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: false);
    $projA->shoots()->update(['date' => today()->toDateString()]);
    app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'keep']], $admin);

    // Project B: 200 € paid this month, Teil-Erstattung 120 € -> GS = 420 €, refund_amount = 120 €
    [$projB, $planB, $rateB, $invB] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: false);
    app(SettlePaymentPlan::class)($planB->fresh(), [$rateB->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    // Project C (Malte #3): Legacy credit note with refund_amount = NULL exceeding paid amount (unpaid 0 € and partial 200 € with 300 € legacy credit)
    [, , , $invLegacyUnpaid] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 0, stripe: false);
    CreditNote::query()->forceCreate([
        'invoice_id' => $invLegacyUnpaid->id,
        'number' => 'GS-LEG-UNPAID',
        'issued_at' => now(),
        'amount' => 30_000,
        'refund_amount' => null,
        'reason' => 'Alt-Gutschrift auf Unbezahlt',
    ]);
    [, , , $invLegacyPartial] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000, stripe: false);
    CreditNote::query()->forceCreate([
        'invoice_id' => $invLegacyPartial->id,
        'number' => 'GS-LEG-PARTIAL',
        'issued_at' => now(),
        'amount' => 30_000,
        'refund_amount' => null,
        'reason' => 'Alt-Gutschrift auf Teilzahlung',
    ]);

    $legacyUnpaidFresh = $invLegacyUnpaid->fresh(['installments', 'creditNotes']);
    $legacyPartialFresh = $invLegacyPartial->fresh(['installments', 'creditNotes']);

    // Malte #3: paid - refunded never negative, refundableAmount never < 0
    expect($legacyUnpaidFresh->paidAmount() - $legacyUnpaidFresh->refundedAmount())->toBeGreaterThanOrEqual(0)
        ->and($legacyUnpaidFresh->refundableAmount())->toBe(0)
        ->and($legacyPartialFresh->paidAmount() - $legacyPartialFresh->refundedAmount())->toBeGreaterThanOrEqual(0)
        ->and($legacyPartialFresh->refundableAmount())->toBe(0);

    // Malte #2: KPI receivedThisMonth (paid = 200 + 200 + 200 = 600 €, refunded = 0 + 120 + 0 + 200 = 320 € -> net 280 €)
    useSurface(Surface::ADMIN);
    $props = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    expect($props['kpis']['creditedThisMonth'])->toBe(32_000)
        ->and($props['kpis']['receivedThisMonth'])->toBe(28_000);

    // Liquidity: no cancelled unpaid shares remain overdue/due
    expect(CashFlowForecast::build()['overdue'])->toBe(0);

    // DSGVO export includes exact refund_amount alongside document amount
    $dsgvoA = app(ExportContactDsgvoData::class)($invA->contact->fresh());
    $dsgvoB = app(ExportContactDsgvoData::class)($invB->contact->fresh());

    expect($dsgvoA['invoices'][0]['credit_notes'][0]['amount'])->toBe(30_000)
        ->and($dsgvoA['invoices'][0]['credit_notes'][0]['refund_amount'])->toBe(0)
        ->and($dsgvoB['invoices'][0]['credit_notes'][0]['amount'])->toBe(42_000)
        ->and($dsgvoB['invoices'][0]['credit_notes'][0]['refund_amount'])->toBe(12_000);
});

it('ST-08 (Malte #4): double-click / repeated call on SettlePaymentPlan and Builder yields exactly one credit note and one refund', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st08',
    ]);

    // A) SettlePaymentPlan repeated call on cancelled partial rate
    [, $planA, $rateA, $invA] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, partialPaid: 20_000, stripe: true);
    $fakeA = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_st08_a', 'object' => 'refund', 'amount' => 12_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeA);

    try {
        app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

        expect(fn () => app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin))
            ->toThrow(ValidationException::class);

        expect($fakeA->requests)->toHaveCount(1)
            ->and(CreditNote::query()->where('invoice_id', $invA->id)->count())->toBe(1);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // B) Studio Builder double-click with identical refund_token on cancelled partial rate
    [, , , $invB] = cancelledOrderRateSetup($admin, 50_000, mixedVat: true, cancelShoot: true, partialPaid: 20_000, stripe: true);
    $fakeB = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_st08_b', 'object' => 'refund', 'amount' => 12_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeB);

    try {
        useSurface(Surface::ADMIN);
        $token = 'st08-builder-token-1';

        $this->actingAs($admin, 'staff')
            ->post("/rechnungen/{$invB->public_id}/gutschrift", [
                'amount' => 42_000,
                'refund_amount' => 12_000,
                'reason' => 'Doppelklick Test',
                'refund_token' => $token,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($admin, 'staff')
            ->post("/rechnungen/{$invB->public_id}/gutschrift", [
                'amount' => 42_000,
                'refund_amount' => 12_000,
                'reason' => 'Doppelklick Test',
                'refund_token' => $token,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect($fakeB->requests)->toHaveCount(1)
            ->and(CreditNote::query()->where('invoice_id', $invB->id)->count())->toBe(1);
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('ST-09 (Malte #5): API and MCP without refund_amount on partially paid rate during Auftragsstorno fail with 422 instead of silently refunding', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st09',
    ]);

    [, , , $inv] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000, stripe: true);
    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_st09_explicit', 'object' => 'refund', 'amount' => 12_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    try {
        // 1) REST API with amount only (no refund_amount) -> MUST return 422, 0 CreditNotes, 0 Stripe refunds
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', 'st09-rest-no-refund-amount')
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 42_000,
                'reason' => 'Unklarer API-Aufruf ohne refund_amount',
            ])
            ->assertUnprocessable();

        expect(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(0)
            ->and($fake->requests)->toHaveCount(0);

        // 2) MCP issue_credit_note without refund_amount -> MUST fail (isError / 422), 0 CreditNotes, 0 Stripe refunds
        $mcpError = $this->withHeader('Authorization', "Bearer {$plain}")
            ->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'st09-mcp-1',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'issue_credit_note',
                    'arguments' => [
                        'invoice' => $inv->public_id,
                        'amount' => 42_000,
                        'reason' => 'MCP ohne refund_amount',
                    ],
                ],
            ])
            ->assertOk()
            ->json('result');

        expect($mcpError['isError'] ?? false)->toBeTrue()
            ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(0)
            ->and($fake->requests)->toHaveCount(0);

        // 3) MCP issue_credit_note WITH explicit refund_amount = 12000 -> succeeds and refunds exactly 120 €
        $mcpOk = $this->withHeader('Authorization', "Bearer {$plain}")
            ->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'st09-mcp-2',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'issue_credit_note',
                    'arguments' => [
                        'invoice' => $inv->public_id,
                        'refund_amount' => 12_000,
                        'reason' => 'MCP mit explizitem refund_amount',
                    ],
                ],
            ])
            ->assertOk()
            ->json('result');

        expect($mcpOk['isError'] ?? false)->toBeFalse()
            ->and($fake->requests)->toHaveCount(1)
            ->and((int) $inv->fresh(['creditNotes'])->creditNotes->sole()->amount)->toBe(42_000)
            ->and((int) $inv->fresh(['creditNotes'])->creditNotes->sole()->refund_amount)->toBe(12_000);
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('ST-10 (Fund 1): enforces amount === openPartialUnpaid + refund_amount even when openPartialUnpaid is 0 and blocks shrinking refund_amount on active orders', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st10',
    ]);

    // A) Cancelled fully-paid order (500 €, openPartialUnpaid = 0): amount=50000 with refund_amount=12000 MUST fail 422
    [, , , $invCancelled] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 50_000, stripe: true);
    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_st10_ok', 'object' => 'refund', 'amount' => 12_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    try {
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', 'st10-cancelled-mismatch')
            ->postJson("/api/invoices/{$invCancelled->public_id}/credit-notes", [
                'amount' => 50_000,
                'refund_amount' => 12_000,
                'reason' => 'Versuch Einbehalt wegzustornieren',
            ])
            ->assertUnprocessable();

        expect(CreditNote::query()->where('invoice_id', $invCancelled->id)->count())->toBe(0)
            ->and($fake->requests)->toHaveCount(0)
            ->and($invCancelled->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(50_000);

        // Matching amount === refund_amount (120 €) succeeds and leaves 380 € Einbehalt taxable & refundable
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', 'st10-cancelled-exact')
            ->postJson("/api/invoices/{$invCancelled->public_id}/credit-notes", [
                'amount' => 12_000,
                'refund_amount' => 12_000,
                'reason' => 'Teil-Erstattung 120 €',
            ])
            ->assertCreated();

        $invCancelledFresh = $invCancelled->fresh(['installments', 'creditNotes']);
        expect($fake->requests)->toHaveCount(1)
            ->and($invCancelledFresh->creditedAmount())->toBe(12_000)
            ->and($invCancelledFresh->refundedAmount())->toBe(12_000)
            ->and($invCancelledFresh->amount() - $invCancelledFresh->creditedAmount())->toBe(38_000)
            ->and($invCancelledFresh->refundableAmount())->toBe(38_000);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // B) Active (non-cancelled) Stripe-paid order (500 €): refund_amount=0 MUST fail 422 (cannot bypass Stripe or skip marker)
    [, , , $invActive] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: false, partialPaid: 50_000, stripe: true);
    $fakeActive = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeActive);

    try {
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', 'st10-active-bypass')
            ->postJson("/api/invoices/{$invActive->public_id}/credit-notes", [
                'amount' => 50_000,
                'refund_amount' => 0,
                'reason' => 'Bypass Versuch',
            ])
            ->assertUnprocessable();

        expect(CreditNote::query()->where('invoice_id', $invActive->id)->count())->toBe(0)
            ->and($fakeActive->requests)->toHaveCount(0);

        // Explicit without_stripe_refund: true still works and sets stripe_refund_skipped_at
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', 'st10-active-skip-ok')
            ->postJson("/api/invoices/{$invActive->public_id}/credit-notes", [
                'amount' => 50_000,
                'reason' => 'Extern erstattet',
                'without_stripe_refund' => true,
            ])
            ->assertCreated();

        $noteActive = $invActive->fresh(['creditNotes'])->creditNotes->sole();
        expect($fakeActive->requests)->toHaveCount(0)
            ->and($noteActive->stripe_refund_skipped_at)->not->toBeNull()
            ->and($noteActive->effectiveRefundAmount())->toBe(50_000);
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('ST-11 (Fund 2): refuses direct cancellation credit on multi-rate combi invoice with 422 pointing to plan settlement, while SettlePaymentPlan and post-settlement Einbehalt refund work cleanly', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    foreach (['single' => false, 'mixed' => true] as $label => $mixedVat) {
        $contact = Contact::factory()->create([
            'name' => "Kombi Kunde {$label}",
            'email' => "kombi.{$label}.".uniqid().'@example.test',
        ]);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create([
            'is_primary' => true,
            'cancelled_at' => now(),
        ]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => "AN-ST11-{$label}-".uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);

        if ($mixedVat) {
            $quote->items()->createMany([
                ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 42_017, 'vat_rate' => 1900, 'sort_order' => 0],
                ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 28_037, 'vat_rate' => 700, 'sort_order' => 1],
            ]);
        } else {
            $quote->items()->create([
                'title' => 'Fotografie',
                'quantity' => 1,
                'unit_price' => 67_227,
                'vat_rate' => 1900,
                'sort_order' => 0,
            ]);
        }

        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        // Combi invoice: Rate 1 = 500 € (200 € paid, 300 € open partial) + Rate 2 = 300 € (300 € fully paid)
        $plan = app(CreatePaymentPlan::class)($project, 80_000, [
            today()->subDays(20)->toDateString(),
            today()->subDays(10)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 50_000]);
        $rates[1]->update(['amount' => 30_000]);
        $inv = app(IssueInvoice::class)([$rates[0], $rates[1]], $admin)->fresh(['installments', 'items', 'creditNotes']);
        $origFigures = InvoiceFigures::forInvoice($inv);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), "K1-{$label}", $admin, amount: 20_000);
        app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, today()->subDays(12)->toDateString(), "K2-{$label}", $admin);

        // 1) Direct UI form shows blocked message; preview, POST, REST API and MCP all fail with 422 before settlement
        useSurface(Surface::ADMIN);
        $this->actingAs($admin, 'staff')
            ->get("/rechnungen/{$inv->public_id}/gutschrift/neu")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ownCreditBlockedMessage', fn ($msg) => is_string($msg) && str_contains($msg, 'Zahlungsplan')));

        $this->actingAs($admin, 'staff')
            ->postJson("/rechnungen/{$inv->public_id}/gutschrift/vorschau", [
                'amount' => 42_000,
                'refund_amount' => 12_000,
                'reason' => 'Direkt-Vorschau Kombi',
            ])
            ->assertUnprocessable();

        $this->actingAs($admin, 'staff')
            ->post("/rechnungen/{$inv->public_id}/gutschrift", [
                'amount' => 42_000,
                'refund_amount' => 12_000,
                'reason' => 'Direkt-POST Kombi',
            ])
            ->assertSessionHasErrors();

        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st11-api-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 42_000,
                'refund_amount' => 12_000,
                'reason' => 'Direkt-API Kombi',
            ])
            ->assertUnprocessable();

        $mcpErr = $this->withHeader('Authorization', "Bearer {$plain}")
            ->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'id' => "st11-mcp-{$label}",
                'method' => 'tools/call',
                'params' => [
                    'name' => 'issue_credit_note',
                    'arguments' => [
                        'invoice' => $inv->public_id,
                        'amount' => 42_000,
                        'refund_amount' => 12_000,
                        'reason' => 'Direkt-MCP Kombi',
                    ],
                ],
            ])
            ->assertOk()
            ->json('result');

        expect($mcpErr['isError'] ?? false)->toBeTrue()
            ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(0);

        // 2) SettlePaymentPlan handles Rate 1 (120 € refund / 80 € Einbehalt) + Rate 2 (keep 300 €) with 0 € open and zero double-storno
        app(SettlePaymentPlan::class)($plan->fresh(), [
            $rates[0]->public_id => ['action' => 'credit', 'amount' => 12_000],
            $rates[1]->public_id => ['action' => 'keep'],
        ], $admin);

        $invSettled = $inv->fresh(['installments', 'creditNotes', 'items']);
        expect($plan->fresh()->isSettled())->toBeTrue()
            ->and($invSettled->openAmount())->toBe(0)
            ->and(PortalPaymentPlanData::forCase($project->fresh())->openTotal)->toBe(0)
            ->and($invSettled->creditedAmount())->toBe(42_000)
            ->and($invSettled->refundedAmount())->toBe(12_000)
            ->and($invSettled->refundableAmount())->toBe(38_000);

        // 3) Post-settlement Einbehalt refund (80 € then 300 €) works cleanly with exact VAT conservation
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st11-post-1-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 8_000,
                'reason' => 'Einbehalt Rate 1 erstattet',
            ])
            ->assertCreated();

        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st11-post-2-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 30_000,
                'reason' => 'Einbehalt Rate 2 erstattet',
            ])
            ->assertCreated();

        $invFinal = $inv->fresh(['installments', 'creditNotes', 'items']);
        expect($invFinal->openAmount())->toBe(0)
            ->and($invFinal->creditedAmount())->toBe(80_000)
            ->and($invFinal->refundedAmount())->toBe(50_000)
            ->and($invFinal->refundableAmount())->toBe(0);

        foreach ($origFigures->rates as $origLine) {
            $sumNet = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
            $sumVat = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
            expect($sumNet)->toBe($origLine['net'])
                ->and($sumVat)->toBe($origLine['vat']);
        }
    }
});

it('ST-12 (Fund 3): rejects mismatched or missing refund_amount on pending reconcile and completed token replay with 422 without overwriting executed Stripe refund', function () {
    Cache::store('redis')->flush();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st12',
    ]);

    // A) Pending attempt (300 € / 300 €) already refunded at Stripe -> retry with refundAmount=100 € MUST fail 422 while booking truthful 300 € CreditNote
    [, , $rateA, $invA] = cancelledOrderRateSetup($admin, 30_000, mixedVat: false, cancelShoot: true, partialPaid: 30_000, stripe: true);
    $settlementA = StripeCheckoutSettlement::query()->where('payment_installment_id', $rateA->id)->sole();
    $stepKey = hash('sha256', "tok-st12-a|{$settlementA->id}|0");

    CreditNoteRefundAttempt::create([
        'invoice_id' => $invA->id,
        'request_token' => 'tok-st12-a',
        'amount' => 30_000,
        'refund_amount' => 30_000,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $settlementA->id,
            'payment_intent_id' => $settlementA->payment_intent_id,
            'session_id' => $settlementA->session_id,
            'amount' => 30_000,
            'step_key' => $stepKey,
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    $fakeA = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'has_more' => false, 'data' => [
            ['id' => 're_st12_300', 'object' => 'refund', 'amount' => 30_000, 'status' => 'succeeded', 'metadata' => ['auri_refund_key' => $stepKey]],
        ]]],
    ]);
    ApiRequestor::setHttpClient($fakeA);

    try {
        $threwValidation = false;

        try {
            app(IssueCreditNote::class)(
                $invA->fresh(),
                30_000,
                'Abweichender Retry',
                $admin,
                idempotencyKey: 'tok-st12-a',
                refundAmount: 10_000,
            );
        } catch (ValidationException) {
            $threwValidation = true;
        }

        expect($threwValidation)->toBeTrue();

        $reconciledNote = CreditNote::query()->where('invoice_id', $invA->id)->sole();
        expect((int) $reconciledNote->amount)->toBe(30_000)
            ->and((int) $reconciledNote->refund_amount)->toBe(30_000)
            ->and((int) $settlementA->fresh()->refunded_amount)->toBe(30_000);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // B) Completed replay (420 € / 120 €): replaying same token with missing (null) or wrong (100 €) refundAmount MUST fail 422, exact 120 € replays idempotently
    [, , , $invB] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000, stripe: false);
    $firstNote = app(IssueCreditNote::class)(
        $invB->fresh(),
        42_000,
        'Storno 420/120',
        $admin,
        idempotencyKey: 'tok-st12-b',
        refundAmount: 12_000,
    );

    expect(fn () => app(IssueCreditNote::class)(
        $invB->fresh(),
        42_000,
        'Replay ohne refundAmount',
        $admin,
        idempotencyKey: 'tok-st12-b',
        refundAmount: null,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(IssueCreditNote::class)(
        $invB->fresh(),
        42_000,
        'Replay falsches refundAmount',
        $admin,
        idempotencyKey: 'tok-st12-b',
        refundAmount: 10_000,
    ))->toThrow(ValidationException::class);

    $exactReplay = app(IssueCreditNote::class)(
        $invB->fresh(),
        42_000,
        'Replay exakt',
        $admin,
        idempotencyKey: 'tok-st12-b',
        refundAmount: 12_000,
    );
    expect($exactReplay->id)->toBe($firstNote->id)
        ->and(CreditNote::query()->where('invoice_id', $invB->id)->count())->toBe(1);
});

it('ST-13 (Fund 5 / Greta A): settles an uninvoiced partial rate by waiving its unpaid share with 0 open in Studio, Portal, and CashFlowForecast and no credit note', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create([
        'name' => 'Ohne Rechnung Kunde',
        'email' => 'uninvoiced.'.uniqid().'@example.test',
    ]);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $shoot = Shoot::factory()->for($project, 'case')->create([
        'is_primary' => true,
        'cancelled_at' => now(),
    ]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-ST13-'.uniqid(),
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 50_000, [today()->subDays(10)->toDateString()]);
    $rate = $plan->installments()->sole();

    // Partial payment (200 € of 500 €) WITHOUT issuing an invoice
    app(MarkInstallmentPaid::class)(
        $rate->fresh(),
        SettledVia::Transfer,
        today()->subDays(5)->toDateString(),
        'UEB-UNINV-1',
        $admin,
        amount: 20_000,
    );

    expect($rate->fresh()->invoice_id)->toBeNull()
        ->and($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and($rate->fresh()->remaining())->toBe(30_000);

    app(SettlePaymentPlan::class)($plan->fresh(), [], $admin);

    $freshPlan = $plan->fresh(['installments']);
    $freshRate = $rate->fresh();
    $studioPlan = PaymentPlanData::fromModel($freshPlan);
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    $forecast = CashFlowForecast::build();

    expect($freshPlan->isSettled())->toBeTrue()
        ->and((int) $freshPlan->total)->toBe(20_000)
        ->and((int) $freshRate->amount)->toBe(20_000)
        ->and((int) $freshRate->paid_amount)->toBe(20_000)
        ->and($freshRate->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($freshRate->remaining())->toBe(0)
        ->and($freshRate->isLate())->toBeFalse()
        ->and(CreditNote::count())->toBe(0)
        ->and($studioPlan->openTotal)->toBe(0)
        ->and($studioPlan->total)->toBe(20_000)
        ->and($portalPlan->openTotal)->toBe(0)
        ->and($portalPlan->paidTotal)->toBe(20_000)
        ->and($forecast['overdue'])->toBe(0)
        ->and(collect($forecast['months'])->sum('due'))->toBe(0);
});

it('ST-14 (Fund 1): announces open free positions in PaymentPlanData and lets the studio credit them without refunding plan-rate money after settlement (single & mixed VAT, both orders, 0 € Einbehalt)', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    $makeFreeCombi = function (bool $mixedVat, int $ratePaid = 20_000) use ($admin): array {
        $contact = Contact::factory()->create([
            'name' => 'Freie Pos Kunde',
            'email' => 'free.combi.'.uniqid().'@example.test',
        ]);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create([
            'is_primary' => true,
            'cancelled_at' => now(),
        ]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-ST14-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);

        if ($mixedVat) {
            $quote->items()->createMany([
                ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 50_420, 'vat_rate' => 1900, 'sort_order' => 0],
                ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 37_383, 'vat_rate' => 700, 'sort_order' => 1],
            ]);
        } else {
            $quote->items()->create([
                'title' => 'Fotografie',
                'quantity' => 1,
                'unit_price' => 84_034,
                'vat_rate' => 1900,
                'sort_order' => 0,
            ]);
        }

        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 100_000, [
            today()->subDays(20)->toDateString(),
            today()->addDays(20)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 50_000]);
        $rates[1]->update(['amount' => 50_000]);
        $rate = $rates[0];

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Anzahlung', 'installment' => $rate],
                ['title' => 'Anfahrtspauschale', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items', 'creditNotes']);

        app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, today()->subDays(12)->toDateString(), 'F1-'.uniqid(), $admin, amount: $ratePaid);

        return [$project->fresh(), $plan->fresh(['installments.invoice.installments', 'installments.invoice.creditNotes', 'installments.invoice.items']), $rate->fresh(), $inv->fresh(['installments', 'items', 'creditNotes'])];
    };

    // Case A (single + mixed VAT): free position credited FIRST (0 € refund), then 80 € Einbehalt refunded
    foreach (['single' => false, 'mixed' => true] as $label => $mixedVat) {
        [$project, $plan, $rate, $inv] = $makeFreeCombi($mixedVat, 20_000);
        $origFigures = InvoiceFigures::forInvoice($inv);

        // Before settlement: PaymentPlanData announces the open 119 € free position on this invoice
        $planDataBefore = PaymentPlanData::fromModel($plan);
        expect($planDataBefore->openFreeInvoices)->toBe([
            ['invoiceNumber' => $inv->number, 'amount' => 11_900],
        ]);

        // Settle plan: Rate 1 gets 120 € refund (80 € Einbehalt), free position 119 € is NOT silently cancelled
        app(SettlePaymentPlan::class)($plan->fresh(), [
            $rate->public_id => ['action' => 'credit', 'amount' => 12_000],
        ], $admin);

        $invAfterSettle = $inv->fresh(['installments', 'items', 'creditNotes']);
        expect($plan->fresh()->isSettled())->toBeTrue()
            ->and($invAfterSettle->openAmount())->toBe(11_900)
            ->and($invAfterSettle->refundableAmount())->toBe(8_000)
            ->and($invAfterSettle->canIssueCreditNote())->toBeTrue();

        // Attempting to refund cash from Rate 1 while crediting the unpaid free position MUST fail 422
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st14-bad-refund-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'positions' => [2],
                'refund_amount' => 5_000,
                'reason' => 'Unzulässige Erstattung aus Rate 1',
            ])
            ->assertUnprocessable();

        // Credit unpaid free position (119 € / 0 € refund) via API (positions: [2] on single, scalar 11_900 / 0 on mixed)
        $payload = $mixedVat
            ? ['amount' => 11_900, 'refund_amount' => 0, 'reason' => 'Anfahrt entfällt']
            : ['positions' => [2], 'refund_amount' => 0, 'reason' => 'Anfahrt entfällt'];

        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st14-free-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", $payload)
            ->assertCreated();

        $invAfterFree = $inv->fresh(['installments', 'items', 'creditNotes']);
        expect($invAfterFree->openAmount())->toBe(0)
            ->and($invAfterFree->status())->toBe('paid')
            ->and($invAfterFree->refundedAmount())->toBe(12_000)
            ->and($invAfterFree->refundableAmount())->toBe(8_000)
            ->and(PortalPaymentPlanData::forCase($project->fresh())->openTotal)->toBe(0);

        // Refund remaining 80 € Einbehalt -> exact cent-level VAT conservation
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st14-einbehalt-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 8_000,
                'reason' => 'Einbehalt erstattet',
            ])
            ->assertCreated();

        $invFinal = $inv->fresh(['installments', 'items', 'creditNotes']);
        expect($invFinal->openAmount())->toBe(0)
            ->and($invFinal->creditedAmount())->toBe(61_900)
            ->and($invFinal->refundedAmount())->toBe(20_000)
            ->and($invFinal->refundableAmount())->toBe(0);

        foreach ($origFigures->rates as $origLine) {
            $sumNet = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
            $sumVat = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
            expect($sumNet)->toBe($origLine['net'])
                ->and($sumVat)->toBe($origLine['vat']);
        }
    }

    // Case B (mixed VAT, reverse order): Einbehalt 80 € refunded FIRST, then unpaid free position 119 € credited (with 0 € Einbehalt remaining!)
    [$projectRev, $planRev, $rateRev, $invRev] = $makeFreeCombi(mixedVat: true, ratePaid: 20_000);
    $origRev = InvoiceFigures::forInvoice($invRev);
    app(SettlePaymentPlan::class)($planRev->fresh(), [$rateRev->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st14-rev-einbehalt')
        ->postJson("/api/invoices/{$invRev->public_id}/credit-notes", [
            'amount' => 8_000,
            'reason' => 'Einbehalt zuerst erstattet',
        ])
        ->assertCreated();

    // Now refundableAmount === 0, yet the 119 € free position is open: creditNoteForm MUST return 200 OK (not 404)
    $invRevMid = $invRev->fresh(['installments', 'items', 'creditNotes']);
    expect($invRevMid->refundableAmount())->toBe(0)
        ->and($invRevMid->canIssueCreditNote())->toBeTrue();

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invRev->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('creditable', 0)
            ->where('unpaidFreeAmount', 11_900)
            ->where('ownCreditBlockedMessage', null));

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invRev->public_id}/gutschrift", [
            'amount' => 11_900,
            'refund_amount' => 0,
            'reason' => 'Anfahrt nach Einbehalt gutgeschrieben',
        ])
        ->assertRedirect("/rechnungen/{$invRev->public_id}");

    $invRevFinal = $invRev->fresh(['installments', 'items', 'creditNotes']);
    expect($invRevFinal->openAmount())->toBe(0)
        ->and($invRevFinal->creditedAmount())->toBe(61_900)
        ->and($invRevFinal->refundedAmount())->toBe(20_000);

    foreach ($origRev->rates as $origLine) {
        $sumNet = (int) $invRevFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $invRevFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }
});

it('ST-15 (Fund 2): SettlePaymentPlan issues a 0 € refund correction credit note for an unpaid second plan rate on a multi-rate invoice', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    foreach (['single' => false, 'mixed' => true] as $label => $mixedVat) {
        $contact = Contact::factory()->create([
            'name' => "Kombi Unbezahlt {$label}",
            'email' => "kombi.unpaid.{$label}.".uniqid().'@example.test',
        ]);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create([
            'is_primary' => true,
            'cancelled_at' => now(),
        ]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => "AN-ST15-{$label}-".uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);

        if ($mixedVat) {
            $quote->items()->createMany([
                ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 42_017, 'vat_rate' => 1900, 'sort_order' => 0],
                ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 28_037, 'vat_rate' => 700, 'sort_order' => 1],
            ]);
        } else {
            $quote->items()->create([
                'title' => 'Fotografie',
                'quantity' => 1,
                'unit_price' => 67_227,
                'vat_rate' => 1900,
                'sort_order' => 0,
            ]);
        }

        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        // 800 € combi invoice: Rate 1 = 500 € (200 € partial paid) + Rate 2 = 300 € (0 € unpaid)
        $plan = app(CreatePaymentPlan::class)($project, 80_000, [
            today()->subDays(20)->toDateString(),
            today()->addDays(15)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 50_000]);
        $rates[1]->update(['amount' => 30_000]);
        $inv = app(IssueInvoice::class)([$rates[0], $rates[1]], $admin)->fresh(['installments', 'items', 'creditNotes']);
        $origFigures = InvoiceFigures::forInvoice($inv);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), "U1-{$label}", $admin, amount: 20_000);

        app(SettlePaymentPlan::class)($plan->fresh(), [
            $rates[0]->public_id => ['action' => 'credit', 'amount' => 12_000],
        ], $admin);

        $invSettled = $inv->fresh(['installments', 'items', 'creditNotes']);
        $rate2Item = $invSettled->items->firstWhere('payment_installment_id', $rates[1]->id);
        $rate2Note = $invSettled->creditNotes->first(fn (CreditNote $n) => $n->credited_item_ids === [(int) $rate2Item->id]);

        expect($rate2Note)->not->toBeNull()
            ->and((int) $rate2Note->amount)->toBe(30_000)
            ->and($rate2Note->effectiveRefundAmount())->toBe(0)
            ->and($rates[1]->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled)
            ->and($invSettled->openAmount())->toBe(0)
            ->and($invSettled->creditedAmount())->toBe(72_000)
            ->and($invSettled->refundedAmount())->toBe(12_000)
            ->and($invSettled->refundableAmount())->toBe(8_000)
            ->and((int) $plan->fresh()->total)->toBe(50_000);

        // Refund remaining 80 € Einbehalt -> full 800 € invoice is completely balanced in gross, net and VAT
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st15-einbehalt-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 8_000,
                'reason' => 'Einbehalt erstattet',
            ])
            ->assertCreated();

        $invFinal = $inv->fresh(['installments', 'items', 'creditNotes']);
        expect($invFinal->amount())->toBe(80_000)
            ->and($invFinal->creditedAmount())->toBe(80_000)
            ->and($invFinal->refundedAmount())->toBe(20_000)
            ->and($invFinal->refundableAmount())->toBe(0)
            ->and($invFinal->openAmount())->toBe(0);

        foreach ($origFigures->rates as $origLine) {
            $sumNet = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
            $sumVat = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
            expect($sumNet)->toBe($origLine['net'])
                ->and($sumVat)->toBe($origLine['vat']);
        }
    }
});

it('ST-16 (Fund 3): replays identical refund_amount-only calls (without amount, including refund_amount 0) across Admin, API (>24h), MCP and action while rejecting mismatched refund_amount', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    // 1) Admin POST double-submit with refund_amount=12_000 and no amount
    [, , , $invAdmin] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000);
    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invAdmin->public_id}/gutschrift", [
            'refund_amount' => 12_000,
            'reason' => 'Admin Replay',
            'refund_token' => 'st16-admin-1',
        ])
        ->assertRedirect("/rechnungen/{$invAdmin->public_id}");

    $firstAdminNote = $invAdmin->fresh(['creditNotes'])->creditNotes->sole();

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invAdmin->public_id}/gutschrift", [
            'refund_amount' => 12_000,
            'reason' => 'Admin Replay',
            'refund_token' => 'st16-admin-1',
        ])
        ->assertRedirect("/rechnungen/{$invAdmin->public_id}")
        ->assertSessionHasNoErrors();

    expect($invAdmin->fresh(['creditNotes'])->creditNotes)->toHaveCount(1)
        ->and($invAdmin->fresh(['creditNotes'])->creditNotes->sole()->id)->toBe($firstAdminNote->id);

    // Mismatched refund_amount on same token MUST still fail 422
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invAdmin->public_id}/gutschrift", [
            'refund_amount' => 10_000,
            'reason' => 'Admin Replay',
            'refund_token' => 'st16-admin-1',
        ])
        ->assertSessionHasErrors();

    // 2) REST API replay after >24h with refund_amount=12_000 and no amount
    [, , , $invApi] = cancelledOrderRateSetup($admin, 50_000, mixedVat: true, cancelShoot: true, partialPaid: 20_000);
    useSurface(Surface::API);
    $res1 = $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st16-api-24h')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'refund_amount' => 12_000,
            'reason' => 'API Replay',
        ])
        ->assertCreated();

    $this->travel(25)->hours();
    $res2 = $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st16-api-24h')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'refund_amount' => 12_000,
            'reason' => 'API Replay',
        ])
        ->assertCreated()
        ->assertHeader('X-Idempotent-Replay', '1');

    expect($res2->json('data.id'))->toBe($res1->json('data.id'))
        ->and($invApi->fresh(['creditNotes'])->creditNotes)->toHaveCount(1);

    // 3) MCP replay after >24h with refund_amount=12_000 and no amount
    [, , , $invMcp] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000);
    $mcp1 = $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'st16-mcp-1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'issue_credit_note',
                'arguments' => [
                    'invoice' => $invMcp->public_id,
                    'refund_amount' => 12_000,
                    'reason' => 'MCP Replay',
                    'request_token' => 'st16-mcp-tok',
                ],
            ],
        ])
        ->assertOk()
        ->json('result');

    $this->travel(25)->hours();
    $mcp2 = $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'st16-mcp-2',
            'method' => 'tools/call',
            'params' => [
                'name' => 'issue_credit_note',
                'arguments' => [
                    'invoice' => $invMcp->public_id,
                    'refund_amount' => 12_000,
                    'reason' => 'MCP Replay',
                    'request_token' => 'st16-mcp-tok',
                ],
            ],
        ])
        ->assertOk()
        ->json('result');

    expect($mcp1['isError'] ?? false)->toBeFalse()
        ->and($mcp2['isError'] ?? false)->toBeFalse()
        ->and($mcp2['structuredContent']['created'])->toBeFalse()
        ->and($mcp2['structuredContent']['creditNote']['id'])->toBe($mcp1['structuredContent']['creditNote']['id'])
        ->and($invMcp->fresh(['creditNotes'])->creditNotes)->toHaveCount(1);

    // 4) refund_amount=0 without amount (action + API >24h) returns first 300 €/0 € CreditNote idempotently
    [, , , $invZero] = cancelledOrderRateSetup($admin, 50_000, mixedVat: false, cancelShoot: true, partialPaid: 20_000);
    $z1 = app(IssueCreditNote::class)($invZero->fresh(), null, 'Nur Rest storniert', $admin, idempotencyKey: 'st16-zero-tok', refundAmount: 0);
    $z2 = app(IssueCreditNote::class)($invZero->fresh(), null, 'Nur Rest storniert', $admin, idempotencyKey: 'st16-zero-tok', refundAmount: 0);

    expect($z2->id)->toBe($z1->id)
        ->and((int) $z2->amount)->toBe(30_000)
        ->and($z2->effectiveRefundAmount())->toBe(0)
        ->and($invZero->fresh(['creditNotes'])->creditNotes)->toHaveCount(1);
});

it('ST-17 (Fund 1): keeps pure 19% VAT, closes openAmount to 0, and blocks repeated 0 € over-credits on mixed-VAT combi free position after partial or full Einbehalt refund', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    $makeMixedCombi = function (int $ratePaid = 20_000) use ($admin): array {
        $contact = Contact::factory()->create(['name' => 'Mix Kombi', 'email' => 'mix.f1.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-ST17-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->createMany([
            ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 50_420, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 37_383, 'vat_rate' => 700, 'sort_order' => 1],
        ]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 50_000]);
        $rates[1]->update(['amount' => 50_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Anzahlung', 'installment' => $rates[0]],
                ['title' => 'Anfahrtspauschale', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items', 'creditNotes']);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(12)->toDateString(), 'F17-'.uniqid(), $admin, amount: $ratePaid);

        return [$project->fresh(), $plan->fresh(), $rates[0]->fresh(), $inv->fresh(['installments', 'items', 'creditNotes'])];
    };

    // Case A: partial Einbehalt refund (30 € of 80 €) BEFORE crediting free position (119 € @ 19 %)
    [$projectA, $planA, $rateA, $invA] = $makeMixedCombi(20_000);
    $origA = InvoiceFigures::forInvoice($invA);
    $freeItemA = $invA->items->whereNull('payment_installment_id')->sole();

    app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    useSurface(Surface::ADMIN);
    // 1) Partial Einbehalt refund (30 €) -> 50 € Einbehalt left
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invA->public_id}/gutschrift", [
            'amount' => 3_000,
            'refund_amount' => 3_000,
            'reason' => 'Teil-Kulanz Einbehalt',
        ])
        ->assertRedirect("/rechnungen/{$invA->public_id}");

    // 2) Credit unpaid 119 € free position (0 € refund) -> MUST get pure 19% VAT, credited_item_ids=[freeItemA], openAmount=0
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invA->public_id}/gutschrift", [
            'amount' => 11_900,
            'refund_amount' => 0,
            'reason' => 'Anfahrt entfällt',
        ])
        ->assertRedirect("/rechnungen/{$invA->public_id}");

    $invAMid = $invA->fresh(['installments', 'items', 'creditNotes']);
    $freeNoteA = $invAMid->creditNotes->sortBy('id')->last();
    $freeNoteRates = collect($freeNoteA->tax_lines)->pluck('rate')->all();

    expect($freeNoteA->credited_item_ids)->toBe([(int) $freeItemA->id])
        ->and($freeNoteRates)->toBe([1900])
        ->and($invAMid->openAmount())->toBe(0)
        ->and($invAMid->openFreeUnpaidAmount())->toBe(0)
        ->and($invAMid->refundableAmount())->toBe(5_000)
        ->and(PortalPaymentPlanData::forCase($projectA->fresh())->openTotal)->toBe(0)
        ->and(app(ReadStartOfDay::class)($admin)['kpis']['open'])->toBe(0);

    // 3) Repeat 119 €/0 € attempt with new key MUST fail 422 (cannot over-credit paid Rate 1 money!)
    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st17-repeat-overcredit')
        ->postJson("/api/invoices/{$invA->public_id}/credit-notes", [
            'amount' => 11_900,
            'refund_amount' => 0,
            'reason' => 'Über-Gutschrift Versuch',
        ])
        ->assertUnprocessable();

    expect($invA->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(5_000);

    // 4) Refund remaining 50 € Einbehalt -> exact cent-level VAT conservation
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st17-final-einbehalt')
        ->postJson("/api/invoices/{$invA->public_id}/credit-notes", [
            'amount' => 5_000,
            'reason' => 'Rest-Einbehalt erstattet',
        ])
        ->assertCreated();

    $invAFinal = $invA->fresh(['installments', 'items', 'creditNotes']);
    expect($invAFinal->creditedAmount())->toBe(61_900)
        ->and($invAFinal->refundedAmount())->toBe(20_000)
        ->and($invAFinal->openAmount())->toBe(0);

    foreach ($origA->rates as $origLine) {
        $sumNet = (int) $invAFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $invAFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }

    // Case B: full Einbehalt (80 €) refunded FIRST, then 119 € free position -> free note MUST still carry pure 19% VAT (no 7% distortion!)
    [, $planB, $rateB, $invB] = $makeMixedCombi(20_000);
    app(SettlePaymentPlan::class)($planB->fresh(), [$rateB->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st17-b-einbehalt')
        ->postJson("/api/invoices/{$invB->public_id}/credit-notes", ['amount' => 8_000, 'reason' => 'Voll-Einbehalt'])
        ->assertCreated();

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st17-b-free')
        ->postJson("/api/invoices/{$invB->public_id}/credit-notes", ['amount' => 11_900, 'refund_amount' => 0, 'reason' => 'Anfahrt'])
        ->assertCreated();

    $freeNoteB = $invB->fresh(['creditNotes'])->creditNotes->sortBy('id')->last();
    expect(collect($freeNoteB->tax_lines)->pluck('rate')->all())->toBe([1900]);
});

it('ST-18 (Fund 2): SettlePaymentPlan issues the 0 € correction credit note even when the unpaid rate precedes the paid rate in sort_order', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    foreach (['single' => false, 'mixed' => true] as $label => $mixedVat) {
        $contact = Contact::factory()->create(['name' => "Reverse {$label}", 'email' => "rev.{$label}.".uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => "AN-ST18-{$label}-".uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);

        if ($mixedVat) {
            $quote->items()->createMany([
                ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 42_017, 'vat_rate' => 1900, 'sort_order' => 0],
                ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 28_037, 'vat_rate' => 700, 'sort_order' => 1],
            ]);
        } else {
            $quote->items()->create([
                'title' => 'Fotografie',
                'quantity' => 1,
                'unit_price' => 67_227,
                'vat_rate' => 1900,
                'sort_order' => 0,
            ]);
        }

        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        // Rate 1 (sort_order=0) = 300 € UNPAID; Rate 2 (sort_order=1) = 500 € with 200 € PARTIAL payment
        $plan = app(CreatePaymentPlan::class)($project, 80_000, [
            today()->subDays(20)->toDateString(),
            today()->subDays(10)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 30_000]);
        $rates[1]->update(['amount' => 50_000]);

        $inv = app(IssueInvoice::class)([$rates[0], $rates[1]], $admin)->fresh(['installments', 'items', 'creditNotes']);
        $origFigures = InvoiceFigures::forInvoice($inv);

        app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), "REV-{$label}", $admin, amount: 20_000);

        app(SettlePaymentPlan::class)($plan->fresh(), [
            $rates[1]->public_id => ['action' => 'credit', 'amount' => 12_000],
        ], $admin);

        $invSettled = $inv->fresh(['installments', 'items', 'creditNotes']);
        $rate1Item = $invSettled->items->firstWhere('payment_installment_id', $rates[0]->id);
        $rate1Note = $invSettled->creditNotes->first(fn (CreditNote $n) => $n->credited_item_ids === [(int) $rate1Item->id]);

        expect($rate1Note)->not->toBeNull()
            ->and((int) $rate1Note->amount)->toBe(30_000)
            ->and($rate1Note->effectiveRefundAmount())->toBe(0)
            ->and($invSettled->creditedAmount())->toBe(72_000)
            ->and($invSettled->openAmount())->toBe(0);

        // Refund remaining 80 € Einbehalt -> full 800 € balanced in gross, net and VAT
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', "st18-einbehalt-{$label}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", ['amount' => 8_000, 'reason' => 'Einbehalt'])
            ->assertCreated();

        $invFinal = $inv->fresh(['installments', 'items', 'creditNotes']);
        expect($invFinal->creditedAmount())->toBe(80_000)
            ->and($invFinal->refundedAmount())->toBe(20_000)
            ->and($invFinal->openAmount())->toBe(0);

        foreach ($origFigures->rates as $origLine) {
            $sumNet = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
            $sumVat = (int) $invFinal->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
            expect($sumNet)->toBe($origLine['net'])
                ->and($sumVat)->toBe($origLine['vat']);
        }
    }
});

it('ST-19 (Fund 3): credits the unpaid remainder of a partially-paid free position via UI preview/POST, REST API and MCP without melting plan money or allowing over-credit', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    $makePartialFree = function (bool $mixedVat) use ($admin): array {
        $contact = Contact::factory()->create(['name' => 'Partial Free', 'email' => 'pfree.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-ST19-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);

        if ($mixedVat) {
            $quote->items()->createMany([
                ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 50_420, 'vat_rate' => 1900, 'sort_order' => 0],
                ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 37_383, 'vat_rate' => 700, 'sort_order' => 1],
            ]);
        } else {
            $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
        }

        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 50_000]);
        $rates[1]->update(['amount' => 50_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Anzahlung', 'installment' => $rates[0]],
                ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items', 'creditNotes']);

        // 550 € payment via RecordInvoicePayment -> Rate 1 Paid (500 €), Free pos 2 Partial (50/119 €, 69 € open)
        app(RecordInvoicePayment::class)($inv->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'PF-'.uniqid(), $admin, amount: 55_000);
        app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'keep']], $admin);

        return [$project->fresh(), $inv->fresh(['installments', 'items', 'creditNotes'])];
    };

    // A) UI preview + POST with { positions: [2], amount: 6_900, refund_amount: 0 } on mixed VAT
    [$projectUi, $invUi] = $makePartialFree(mixedVat: true);
    $freeItemUi = $invUi->items->whereNull('payment_installment_id')->sole();

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invUi->public_id}/gutschrift/vorschau", [
            'positions' => [2],
            'amount' => 6_900,
            'refund_amount' => 0,
            'reason' => 'Vorschau Teil-Frei',
        ])
        ->assertOk();

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invUi->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 6_900,
            'refund_amount' => 0,
            'reason' => 'Rest Anfahrt entfällt',
            'refund_token' => 'st19-ui-tok',
        ])
        ->assertRedirect("/rechnungen/{$invUi->public_id}")
        ->assertSessionHasNoErrors();

    $invUiAfter = $invUi->fresh(['installments', 'items', 'creditNotes']);
    $noteUi = $invUiAfter->creditNotes->sole();

    expect($noteUi->credited_item_ids)->toBe([(int) $freeItemUi->id])
        ->and((int) $noteUi->amount)->toBe(6_900)
        ->and($noteUi->effectiveRefundAmount())->toBe(0)
        ->and(collect($noteUi->tax_lines)->pluck('rate')->all())->toBe([1900])
        ->and($invUiAfter->openAmount())->toBe(0)
        ->and($invUiAfter->refundableAmount())->toBe(55_000)
        ->and(PortalPaymentPlanData::forCase($projectUi->fresh())->openTotal)->toBe(0);

    // B) API scalar { amount: 6_900, refund_amount: 0 } -> attributes to freeItem, closes openAmount=0, blocks repeat (422), replays same key
    [, $invApi] = $makePartialFree(mixedVat: false);
    $freeItemApi = $invApi->items->whereNull('payment_installment_id')->sole();

    useSurface(Surface::API);
    // Over-cap 0 € credit (70 € > 69 € open) MUST fail 422
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st19-overcap')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'amount' => 7_000,
            'refund_amount' => 0,
            'reason' => 'Zu hoch',
        ])
        ->assertUnprocessable();

    $firstRes = $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st19-api-1')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'amount' => 6_900,
            'refund_amount' => 0,
            'reason' => 'Rest Anfahrt entfällt',
        ])
        ->assertCreated();

    $invApiAfter = $invApi->fresh(['installments', 'items', 'creditNotes']);
    expect($invApiAfter->openAmount())->toBe(0)
        ->and($invApiAfter->refundableAmount())->toBe(55_000)
        ->and($invApiAfter->creditNotes->sole()->credited_item_ids)->toBe([(int) $freeItemApi->id]);

    // Repeat with NEW Idempotency-Key MUST fail 422 (never melts Rate 1's 500 €!)
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st19-api-2-should-fail')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'amount' => 6_900,
            'refund_amount' => 0,
            'reason' => 'Zweiter Versuch',
        ])
        ->assertUnprocessable();

    expect($invApi->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(55_000);

    // Replay with SAME Idempotency-Key after >24h returns first note idempotently
    $this->travel(25)->hours();
    $replayRes = $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st19-api-1')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'amount' => 6_900,
            'refund_amount' => 0,
            'reason' => 'Rest Anfahrt entfällt',
        ])
        ->assertCreated()
        ->assertHeader('X-Idempotent-Replay', '1');

    expect($replayRes->json('data.id'))->toBe($firstRes->json('data.id'));
});

it('ST-20 (Fund 4): /rechnungen creditNoteDrafts shows the open free position amount when a draft is saved in freeOnlyActive mode', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'Draft Kunde', 'email' => 'draft.f4.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-ST20-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Anzahlung', 'installment' => $rates[0]],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'D4-1', $admin, amount: 20_000);
    app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->put("/rechnungen/{$inv->public_id}/gutschrift/entwurf", [
            'credit_free_only' => true,
            'positions' => [2],
            'refund_amount' => 0,
            'reason' => 'Anfahrt Entwurf',
        ])
        ->assertRedirect();

    $drafts = $this->actingAs($admin, 'staff')
        ->get('/rechnungen')
        ->assertOk()
        ->viewData('page')['props']['creditNoteDrafts'];

    $entry = collect($drafts)->firstWhere('invoiceId', $inv->public_id);
    expect($entry)->not->toBeNull()
        ->and($entry['amount'])->toBe(11_900);
});

it('ST-21 (PO Nachtrag): hides credit button on active order with fully refunded plan rate and unpaid free position while every surface shows exact 119 € open, then allows crediting upon cancellation', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    $contact = Contact::factory()->create(['name' => 'Aktiv Frei', 'email' => 'aktiv.frei.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => null]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-ST21-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Anzahlung', 'installment' => $rates[0]],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    // Rate 1 paid 500 € and fully refunded 500 € (position 1); Free pos 2 (119 €) stays unpaid on ACTIVE order
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'A21-1', $admin);
    $rate1Item = $inv->items->firstWhere('payment_installment_id', $rates[0]->id);
    app(IssueCreditNote::class)($inv->fresh(), null, 'Anzahlung erstattet', $admin, itemIds: [$rate1Item->id]);

    // 1) While active: no credit button, and EVERY surface shows exact 119,00 € open
    $invActive = $inv->fresh(['installments', 'items', 'creditNotes', 'case.primaryShoot', 'contact', 'views']);
    $row = InvoiceRowData::fromModel($invActive);
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());

    expect($invActive->canIssueCreditNote())->toBeFalse()
        ->and($row->canIssueCreditNote)->toBeFalse()
        ->and($row->openAmount)->toBe(11_900)
        ->and($row->refundable)->toBe(0)
        ->and($portalPlan->openTotal)->toBe(11_900);

    useSurface(Surface::ADMIN);
    $reminder = $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$inv->public_id}/erinnerung")
        ->assertOk()
        ->json();
    expect($reminder['openAmount'])->toBe(11_900)
        ->and($reminder['message'])->toContain('119,00');

    $doc = InvoiceDocument::forInvoice($invActive, app(InvoiceMergeData::class)->forInvoice($invActive))->page();
    expect($doc['gross'])->toBe(DocumentMergeData::money(61_900));

    useSurface(Surface::API);
    $apiInv = $this->withHeader('Authorization', "Bearer {$plain}")
        ->getJson("/api/invoices/{$inv->public_id}")
        ->assertOk()
        ->json('data');
    expect($apiInv['row']['openAmount'])->toBe(11_900);

    $mcpInv = $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'st21-mcp',
            'method' => 'tools/call',
            'params' => ['name' => 'get_invoice', 'arguments' => ['invoice' => $inv->public_id]],
        ])
        ->assertOk()
        ->json('result.structuredContent.invoice');
    expect($mcpInv['row']['openAmount'])->toBe(11_900);

    // 2) Once the order IS cancelled, the unpaid 119 € free position becomes creditable and drops openAmount to 0
    $shoot->forceFill(['cancelled_at' => now()])->save();
    $invCancelled = $inv->fresh(['installments', 'items', 'creditNotes', 'case.primaryShoot']);
    expect($invCancelled->canIssueCreditNote())->toBeTrue();

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st21-cancel-free')
        ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
            'amount' => 11_900,
            'refund_amount' => 0,
            'reason' => 'Anfahrt nach Storno',
        ])
        ->assertCreated();

    expect($inv->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0);
});

it('ST-22 (Fund 1 & Fund 5): replays position-bound 0 € free credit notes idempotently across UI, REST (>24h), and MCP (>24h) for both unpaid and partially-paid free positions', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    $makeCancelledCombi = function (int $paidTotal) use ($admin) {
        $contact = Contact::factory()->create(['name' => 'ST22 Kunde', 'email' => 'st22.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);
        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-ST22-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 50_000]);
        $rates[1]->update(['amount' => 50_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Anzahlung', 'installment' => $rates[0]],
                ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);

        app(RecordInvoicePayment::class)($inv->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'ST22-'.uniqid(), $admin, amount: $paidTotal);

        return $inv->fresh(['installments', 'items', 'creditNotes']);
    };

    // 1) UI double-click replay on partially-paid free position (50/119 € -> 69 € open) AND unpaid free position (0/119 € -> 119 € open)
    foreach ([[55_000, 6_900, 'tok-ui-partial'], [50_000, 11_900, 'tok-ui-unpaid']] as [$paidTotal, $openFree, $token]) {
        $invUi = $makeCancelledCombi($paidTotal);
        useSurface(Surface::ADMIN);

        $this->actingAs($admin, 'staff')
            ->post("/rechnungen/{$invUi->public_id}/gutschrift", [
                'positions' => [2],
                'amount' => $openFree,
                'refund_amount' => 0,
                'reason' => 'UI Erstaufruf',
                'refund_token' => $token,
            ])
            ->assertRedirect("/rechnungen/{$invUi->public_id}")
            ->assertSessionHasNoErrors();

        $this->actingAs($admin, 'staff')
            ->post("/rechnungen/{$invUi->public_id}/gutschrift", [
                'positions' => [2],
                'amount' => $openFree,
                'refund_amount' => 0,
                'reason' => 'UI Doppelklick',
                'refund_token' => $token,
            ])
            ->assertRedirect("/rechnungen/{$invUi->public_id}")
            ->assertSessionHasNoErrors();

        expect($invUi->fresh('creditNotes')->creditNotes)->toHaveCount(1);
    }

    // 2) REST replay > 24h with positions: [2] on partially-paid free position
    $invApi = $makeCancelledCombi(55_000);
    useSurface(Surface::API);

    $firstApi = $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st22-api-pos-replay')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'positions' => [2],
            'amount' => 6_900,
            'refund_amount' => 0,
            'reason' => 'API Position',
        ])
        ->assertCreated();

    $this->travel(25)->hours();

    $replayApi = $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'st22-api-pos-replay')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'positions' => [2],
            'amount' => 6_900,
            'refund_amount' => 0,
            'reason' => 'API Position',
        ])
        ->assertCreated()
        ->assertHeader('X-Idempotent-Replay', '1');

    expect($replayApi->json('data.id'))->toBe($firstApi->json('data.id'))
        ->and($invApi->fresh('creditNotes')->creditNotes)->toHaveCount(1);

    // 3) Fund 5 + Fund 1: MCP issue_credit_note on partially-paid free position (with positions + replay > 24h, AND scalar)
    $invMcpPos = $makeCancelledCombi(55_000);
    $mcpCall = fn (array $args, string $id) => $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'tools/call',
            'params' => ['name' => 'issue_credit_note', 'arguments' => $args],
        ])
        ->assertOk()
        ->json('result');

    $firstMcp = $mcpCall([
        'invoice' => $invMcpPos->public_id,
        'positions' => [2],
        'amount' => 6_900,
        'refund_amount' => 0,
        'reason' => 'MCP Teil-Frei Position',
        'request_token' => 'st22-mcp-pos-token',
    ], 'st22-mcp-1');

    expect($firstMcp['isError'] ?? false)->toBeFalse()
        ->and($invMcpPos->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0)
        ->and($invMcpPos->fresh(['installments', 'items', 'creditNotes'])->refundableAmount())->toBe(55_000);

    $this->travel(25)->hours();

    $replayMcp = $mcpCall([
        'invoice' => $invMcpPos->public_id,
        'positions' => [2],
        'amount' => 6_900,
        'refund_amount' => 0,
        'reason' => 'MCP Teil-Frei Position',
        'request_token' => 'st22-mcp-pos-token',
    ], 'st22-mcp-2');

    expect($replayMcp['isError'] ?? false)->toBeFalse()
        ->and($replayMcp['structuredContent']['creditNote']['id'])->toBe($firstMcp['structuredContent']['creditNote']['id'])
        ->and($invMcpPos->fresh('creditNotes')->creditNotes)->toHaveCount(1);

    // Scalar MCP call on partially-paid free position: over-cap rejected, exact unpaid succeeds, new token rejected
    $invMcpScalar = $makeCancelledCombi(55_000);
    $overMcp = $mcpCall([
        'invoice' => $invMcpScalar->public_id,
        'amount' => 7_000,
        'refund_amount' => 0,
        'reason' => 'MCP Zu hoch',
        'request_token' => 'st22-mcp-over',
    ], 'st22-mcp-3');
    expect($overMcp['isError'] ?? false)->toBeTrue();

    $okScalarMcp = $mcpCall([
        'invoice' => $invMcpScalar->public_id,
        'amount' => 6_900,
        'refund_amount' => 0,
        'reason' => 'MCP Skalar',
        'request_token' => 'st22-mcp-scalar',
    ], 'st22-mcp-4');
    expect($okScalarMcp['isError'] ?? false)->toBeFalse()
        ->and($invMcpScalar->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0)
        ->and($invMcpScalar->fresh(['installments', 'items', 'creditNotes'])->refundableAmount())->toBe(55_000);
});

it('ST-23 (Fund 2): preserves pure 19% VAT and cent-exact tax conservation in BOTH orders on mixed-VAT combi with partially-paid free position', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $makeMixedPartialFree = function () use ($admin) {
        $contact = Contact::factory()->create(['name' => 'ST23 Kunde', 'email' => 'st23.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);
        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-ST23-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->createMany([
            ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 50_420, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 37_383, 'vat_rate' => 700, 'sort_order' => 1],
        ]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 50_000]);
        $rates[1]->update(['amount' => 50_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Anzahlung', 'installment' => $rates[0]],
                ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);

        // 550 € paid -> Rate 1 (500 €) paid + Free pos 2 (50/119 € paid, 69 € unpaid)
        app(RecordInvoicePayment::class)($inv->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'ST23-'.uniqid(), $admin, amount: 55_000);

        return $inv->fresh(['installments', 'items', 'creditNotes']);
    };

    $assertCentExactTotals = function ($invoice): void {
        $fresh = $invoice->fresh(['installments', 'items', 'creditNotes']);
        $full = InvoiceFigures::forInvoice($fresh);
        $byRate = [];

        foreach ($fresh->creditNotes as $note) {
            foreach ($note->tax_lines as $line) {
                $r = (int) $line['rate'];
                $byRate[$r] ??= ['net' => 0, 'vat' => 0];
                $byRate[$r]['net'] += (int) $line['net'];
                $byRate[$r]['vat'] += (int) $line['vat'];
            }
        }

        expect($fresh->creditedAmount())->toBe($full->gross)
            ->and($fresh->openAmount())->toBe(0);

        foreach ($full->rates as $line) {
            expect($byRate[(int) $line['rate']] ?? null)->toBe(['net' => (int) $line['net'], 'vat' => (int) $line['vat']]);
        }
    };

    // Order A: Partial refund with Einbehalt FIRST (540 €), then 69 € unpaid free credit SECOND, then 10 € Einbehalt THIRD
    $invA = $makeMixedPartialFree();
    $freeItemA = $invA->items->firstWhere('payment_installment_id', null);
    app(IssueCreditNote::class)($invA->fresh(), 54_000, 'Erstattung vor Anfahrt', $admin, refundAmount: 54_000);
    $freeNoteA = app(IssueCreditNote::class)($invA->fresh(), 6_900, 'Unbezahlte Anfahrt', $admin, itemIds: [$freeItemA->id], refundAmount: 0);

    expect(collect($freeNoteA->tax_lines)->pluck('rate')->all())->toBe([1900])
        ->and($invA->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0);

    app(IssueCreditNote::class)($invA->fresh(), 1_000, 'Rest Einbehalt', $admin, refundAmount: 1_000);
    $assertCentExactTotals($invA);

    // Order B: Full cash refund FIRST (550 €), then 69 € unpaid free credit SECOND -> MUST stay pure 19% (NO 7% VAT!)
    $invB = $makeMixedPartialFree();
    $freeItemB = $invB->items->firstWhere('payment_installment_id', null);
    app(IssueCreditNote::class)($invB->fresh(), 55_000, 'Vollerstattung zuerst', $admin, refundAmount: 55_000);
    $freeNoteB = app(IssueCreditNote::class)($invB->fresh(), 6_900, 'Unbezahlte Anfahrt nach Voll', $admin, itemIds: [$freeItemB->id], refundAmount: 0);

    expect(collect($freeNoteB->tax_lines)->pluck('rate')->all())->toBe([1900]);
    $assertCentExactTotals($invB);

    // Order C: Unpaid free credit FIRST (69 €), then 540 € cash refund SECOND, then 10 € Einbehalt THIRD
    $invC = $makeMixedPartialFree();
    $freeItemC = $invC->items->firstWhere('payment_installment_id', null);
    $freeNoteC = app(IssueCreditNote::class)($invC->fresh(), 6_900, 'Anfahrt zuerst', $admin, itemIds: [$freeItemC->id], refundAmount: 0);
    app(IssueCreditNote::class)($invC->fresh(), 54_000, 'Erstattung nach Anfahrt', $admin, refundAmount: 54_000);
    app(IssueCreditNote::class)($invC->fresh(), 1_000, 'Rest Einbehalt', $admin, refundAmount: 1_000);

    expect(collect($freeNoteC->tax_lines)->pluck('rate')->all())->toBe([1900]);
    $assertCentExactTotals($invC);
});

it('ST-24 (Fund 3): keeps multi-item group attribution accurate across sequential partial refunds on >=2 plan rates and sequential 0 € partial credits on >=2 unpaid free items', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // Case A: Mixed-VAT combi with 2 paid plan rates (300 € + 200 € = 500 €) + unpaid 19% free item (119 €)
    $contactA = Contact::factory()->create(['name' => 'ST24A Kunde', 'email' => 'st24a.'.uniqid().'@example.test']);
    $projectA = ClientCase::factory()->create(['portal_visible' => true]);
    $projectA->attachContact($contactA, CaseContactRole::Primary);
    $shootA = Shoot::factory()->for($projectA, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectA->shoots()->where('id', '!=', $shootA->id)->delete();

    $quoteA = Quote::factory()->for($projectA, 'case')->create([
        'number' => 'AN-ST24A-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quoteA->items()->createMany([
        ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 50_420, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Album 7 %', 'quantity' => 1, 'unit_price' => 37_383, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $planA = app(CreatePaymentPlan::class)($projectA, 100_000, [
        today()->subDays(30)->toDateString(),
        today()->subDays(15)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $ratesA = $planA->installments()->orderBy('sort_order')->get()->values();
    $ratesA[0]->update(['amount' => 30_000]);
    $ratesA[1]->update(['amount' => 20_000]);
    $ratesA[2]->update(['amount' => 50_000]);

    $invA = app(IssueInvoice::class)->positions(
        $contactA,
        $projectA,
        [
            ['title' => 'Rate 1', 'installment' => $ratesA[0]],
            ['title' => 'Rate 2', 'installment' => $ratesA[1]],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($ratesA[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'ST24A-1', $admin);
    app(MarkInstallmentPaid::class)($ratesA[1]->fresh(), SettledVia::Transfer, today()->subDays(9)->toDateString(), 'ST24A-2', $admin);

    $planItemIds = $invA->items->whereNotNull('payment_installment_id')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    $freeItemA = $invA->items->firstWhere('payment_installment_id', null);

    // 1) First Einbehalt tranche 350 € -> bound to [r1, r2]
    $n1 = app(IssueCreditNote::class)($invA->fresh(), 35_000, 'Tranche 1', $admin, refundAmount: 35_000);
    expect($n1->credited_item_ids)->toBe($planItemIds);

    // 2) Second Einbehalt tranche 150 € -> MUST STILL bind to [r1, r2] (NOT null!)
    $n2 = app(IssueCreditNote::class)($invA->fresh(), 15_000, 'Tranche 2', $admin, refundAmount: 15_000);
    expect($n2->credited_item_ids)->toBe($planItemIds);

    // 3) Free 119 € (0 € refund) -> MUST succeed with pure 19% VAT and openAmount = 0
    $n3 = app(IssueCreditNote::class)($invA->fresh(), 11_900, 'Anfahrt frei', $admin, itemIds: [$freeItemA->id], refundAmount: 0);
    expect(collect($n3->tax_lines)->pluck('rate')->all())->toBe([1900])
        ->and($invA->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0);

    // Case B: Combi with 1 paid plan rate (500 €) + 2 unpaid free items (50 € + 69 € = 119 €)
    $contactB = Contact::factory()->create(['name' => 'ST24B Kunde', 'email' => 'st24b.'.uniqid().'@example.test']);
    $projectB = ClientCase::factory()->create(['portal_visible' => true]);
    $projectB->attachContact($contactB, CaseContactRole::Primary);
    $shootB = Shoot::factory()->for($projectB, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectB->shoots()->where('id', '!=', $shootB->id)->delete();

    $quoteB = Quote::factory()->for($projectB, 'case')->create([
        'number' => 'AN-ST24B-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quoteB->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quoteB->recalculateTotal();
    $quoteB->refresh()->snapshotVat();
    $quoteB->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $planB = app(CreatePaymentPlan::class)($projectB, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
    $ratesB = $planB->installments()->orderBy('sort_order')->get()->values();
    $ratesB[0]->update(['amount' => 50_000]);
    $ratesB[1]->update(['amount' => 50_000]);

    $invB = app(IssueInvoice::class)->positions(
        $contactB,
        $projectB,
        [
            ['title' => 'Anzahlung', 'installment' => $ratesB[0]],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 4_202, 'vat_rate' => 1900],
            ['title' => 'USB-Box', 'quantity' => 1, 'unit_price' => 5_798, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($ratesB[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'ST24B-1', $admin);

    $freeItemIdsB = $invB->items->whereNull('payment_installment_id')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

    // First partial 0 € credit 60 € -> bound to [f1, f2], leaving 59 € open
    $fNote1 = app(IssueCreditNote::class)($invB->fresh(), 6_000, 'Teil-Frei 1', $admin, refundAmount: 0);
    expect($fNote1->credited_item_ids)->toBe($freeItemIdsB)
        ->and($invB->fresh(['installments', 'items', 'creditNotes'])->openFreeUnpaidAmount())->toBe(5_900);

    // creditNoteForm MUST still expose unpaidFreePositions = [2, 3]
    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invB->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('unpaidFreeAmount', 5_900)
            ->where('unpaidFreePositions', [2, 3]));

    // Second 0 € credit for remaining 59 € MUST succeed and close openAmount to 0
    $fNote2 = app(IssueCreditNote::class)($invB->fresh(), 5_900, 'Teil-Frei 2', $admin, refundAmount: 0);
    expect($fNote2->credited_item_ids)->toBe($freeItemIdsB)
        ->and($invB->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0);
});

it('ST-25 (Fund 4): CreditNoteDraft::resolvedAmount ignores credit_free_only while an open partial plan rate exists, matching CreditNote.vue', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'ST25 Kunde', 'email' => 'st25.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-ST25-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Anzahlung', 'installment' => $rates[0]],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    // Partial payment 200 € on Rate 1 -> openPartialPlanUnpaidAmount = 30_000, openFreeUnpaidAmount = 11_900
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'ST25-1', $admin, amount: 20_000);

    $draft = CreditNoteDraft::create([
        'invoice_id' => $inv->id,
        'created_by' => $admin->id,
        'payload' => [
            'credit_free_only' => true,
            'refund_amount' => 12_000,
            'reason' => 'Entwurf trotz offener Teilrate',
        ],
    ]);

    // Must match CreditNote.vue (unpaidPartial > 0 => freeOnlyActive = false => 300 € unpaid + 120 € refund = 420 €)
    expect($draft->fresh('invoice')->resolvedAmount())->toBe(42_000);
});

it('ST-26 (Fund 2): allocates multi-item group tranches by remaining gross so sequential mixed-VAT Einbehalt and free tranches never hit 422', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // Case A (PROBE DEFECT 1): Rate 1 = 500 € @ 19% (200 € paid -> settle 120 € refund / 80 € Einbehalt),
    // Rate 2 = 300 € @ 7% (300 € paid -> keep), unpaid Anfahrt = 119 € @ 19%
    $contactA = Contact::factory()->create(['name' => 'ST26A Kunde', 'email' => 'st26a.'.uniqid().'@example.test']);
    $projectA = ClientCase::factory()->create(['portal_visible' => true]);
    $projectA->attachContact($contactA, CaseContactRole::Primary);
    $shootA = Shoot::factory()->for($projectA, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectA->shoots()->where('id', '!=', $shootA->id)->delete();

    $quoteA = Quote::factory()->for($projectA, 'case')->create([
        'number' => 'AN-ST26A-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quoteA->items()->createMany([
        ['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 58_824, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Fotobuch 7 %', 'quantity' => 1, 'unit_price' => 28_037, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $planA = app(CreatePaymentPlan::class)($projectA, 100_000, [
        today()->subDays(30)->toDateString(),
        today()->subDays(15)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $ratesA = $planA->installments()->orderBy('sort_order')->get()->values();
    $ratesA[0]->update(['amount' => 50_000, 'quote_id' => $quoteA->id]);
    $ratesA[1]->update(['amount' => 30_000, 'quote_id' => $quoteA->id]);
    $ratesA[2]->update(['amount' => 20_000, 'quote_id' => $quoteA->id]);

    $invA = app(IssueInvoice::class)->positions(
        $contactA,
        $projectA,
        [
            ['title' => 'Rate 19%', 'installment' => $ratesA[0], 'vat_rate' => 1900],
            ['title' => 'Rate 7%', 'installment' => $ratesA[1], 'vat_rate' => 700],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($ratesA[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'ST26A-1', $admin, amount: 20_000);
    app(MarkInstallmentPaid::class)($ratesA[1]->fresh(), SettledVia::Transfer, today()->subDays(9)->toDateString(), 'ST26A-2', $admin);

    app(SettlePaymentPlan::class)($planA->fresh(), [
        $ratesA[0]->public_id => ['action' => 'credit', 'amount' => 12_000],
        $ratesA[1]->public_id => ['action' => 'keep'],
    ], $admin);

    $planItemIdsA = $invA->items->whereNotNull('payment_installment_id')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    $freeItemA = $invA->items->firstWhere('payment_installment_id', null);

    // 1st Einbehalt tranche 200 € -> binds [r1, r2], leaving 180 € refundable
    $tranche1 = app(IssueCreditNote::class)($invA->fresh(), 20_000, 'Einbehalt Tranche 1', $admin, refundAmount: 20_000);
    expect($tranche1->credited_item_ids)->toBe($planItemIdsA)
        ->and($invA->fresh(['installments', 'items', 'creditNotes'])->refundableAmount())->toBe(18_000);

    // 2nd Einbehalt tranche 180 € -> MUST STILL bind [r1, r2] and succeed (NO 422!)
    $tranche2 = app(IssueCreditNote::class)($invA->fresh(), 18_000, 'Einbehalt Tranche 2', $admin, refundAmount: 18_000);
    expect($tranche2->credited_item_ids)->toBe($planItemIdsA)
        ->and($invA->fresh(['installments', 'items', 'creditNotes'])->refundableAmount())->toBe(0);

    // 3rd credit 119 € (0 € refund) on Anfahrt -> pure 19% VAT, openAmount = 0, exact cent-level VAT conservation
    $freeNoteA = app(IssueCreditNote::class)($invA->fresh(), 11_900, 'Anfahrt frei', $admin, itemIds: [$freeItemA->id], refundAmount: 0);
    $freshA = $invA->fresh(['installments', 'items', 'creditNotes']);
    $fullA = InvoiceFigures::forInvoice($freshA);
    $byRateA = [];
    foreach ($freshA->creditNotes as $note) {
        foreach ($note->tax_lines as $line) {
            $r = (int) $line['rate'];
            $byRateA[$r] ??= ['net' => 0, 'vat' => 0];
            $byRateA[$r]['net'] += (int) $line['net'];
            $byRateA[$r]['vat'] += (int) $line['vat'];
        }
    }

    expect(collect($freeNoteA->tax_lines)->pluck('rate')->all())->toBe([1900])
        ->and($freshA->openAmount())->toBe(0)
        ->and($freshA->creditedAmount())->toBe($fullA->gross);
    foreach ($fullA->rates as $line) {
        expect($byRateA[(int) $line['rate']] ?? null)->toBe(['net' => (int) $line['net'], 'vat' => (int) $line['vat']]);
    }

    // Case B: 2 unpaid free items with DIFFERENT VAT rates (19% + 7%) after an individual credit on free1
    $contactB = Contact::factory()->create(['name' => 'ST26B Kunde', 'email' => 'st26b.'.uniqid().'@example.test']);
    $projectB = ClientCase::factory()->create(['portal_visible' => true]);
    $projectB->attachContact($contactB, CaseContactRole::Primary);
    $shootB = Shoot::factory()->for($projectB, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectB->shoots()->where('id', '!=', $shootB->id)->delete();

    $quoteB = Quote::factory()->for($projectB, 'case')->create([
        'number' => 'AN-ST26B-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quoteB->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quoteB->recalculateTotal();
    $quoteB->refresh()->snapshotVat();
    $quoteB->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $planB = app(CreatePaymentPlan::class)($projectB, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
    $ratesB = $planB->installments()->orderBy('sort_order')->get()->values();
    $ratesB[0]->update(['amount' => 50_000]);
    $ratesB[1]->update(['amount' => 50_000]);

    $invB = app(IssueInvoice::class)->positions(
        $contactB,
        $projectB,
        [
            ['title' => 'Anzahlung', 'installment' => $ratesB[0]],
            ['title' => 'Anfahrt 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($ratesB[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'ST26B-1', $admin);

    $freeItemsB = $invB->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $freeIdsB = $freeItemsB->pluck('id')->map(fn ($id) => (int) $id)->all();

    // 1) Individual 0 € partial credit 60 € on free1 (100 € @ 19% -> 40 € left on free1, 100 € left on free2)
    app(IssueCreditNote::class)($invB->fresh(), 6_000, 'Teil free1', $admin, itemIds: [(int) $freeItemsB[0]->id], refundAmount: 0);

    // 2) Group 0 € credit 70 € -> binds [free1, free2]
    $g1 = app(IssueCreditNote::class)($invB->fresh(), 7_000, 'Gruppe 1', $admin, refundAmount: 0);
    expect($g1->credited_item_ids)->toBe($freeIdsB);

    // 3) Final 0 € credit 70 € -> MUST STILL bind [free1, free2] and succeed (NO 422!)
    $g2 = app(IssueCreditNote::class)($invB->fresh(), 7_000, 'Gruppe 2', $admin, refundAmount: 0);
    expect($g2->credited_item_ids)->toBe($freeIdsB)
        ->and($invB->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0);
});

it('ST-27 (Fund 3): CreditNoteDraft::resolveState resolves creditFullRemainder and amount consistently when REST/MCP draft omits credit_full_remainder', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'ST27 Kunde', 'email' => 'st27.'.uniqid().'@example.test']);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [
            ['title' => 'Paket A', 'quantity' => 1, 'unit_price' => 25_000, 'vat_rate' => 1900],
            ['title' => 'Paket B', 'quantity' => 1, 'unit_price' => 30_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    // Full invoice gross = 65_450 (29_750 + 35_700). Pay full, then issue legacy unallocated credit 50_000 -> creditable = 15_450 (< every position!)
    app(MarkInstallmentPaid::class)($inv->installments->sole(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'ST27-1', $admin);
    CreditNote::create([
        'invoice_id' => $inv->id,
        'number' => 'GS-ST27-LEGACY',
        'issued_at' => now()->subDay(),
        'amount' => 50_000,
        'refund_amount' => 50_000,
        'credited_item_ids' => null,
        'reason' => 'Altgutschrift',
    ]);

    $draft = CreditNoteDraft::create([
        'invoice_id' => $inv->id,
        'created_by' => $admin->id,
        'payload' => ['reason' => 'REST Entwurf ohne credit_full_remainder'],
    ]);

    // Both resolvedAmount() AND creditNoteForm's draftState MUST agree: creditFullRemainder = true, amount = 15_450
    expect($draft->fresh('invoice')->resolvedAmount())->toBe(15_450);

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('draftState.creditFullRemainder', true)
            ->where('draftState.amount', 15_450));
});

it('ST-28 (Fund 1): derives draftState from pending CreditNoteRefundAttempt and rejects mismatched amount/positions on UI, API and MCP without over-refunding', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_st28',
    ]);

    $makeStripeTwoPosInvoice = function (string $suffix) use ($admin) {
        $contact = Contact::factory()->create(['name' => 'ST28 Kunde '.$suffix, 'email' => 'st28.'.$suffix.'.'.uniqid().'@example.test']);
        $inv = app(IssueInvoice::class)->positions(
            $contact,
            null,
            [
                ['title' => 'Paket A', 'quantity' => 1, 'unit_price' => 25_000, 'vat_rate' => 1900],
                ['title' => 'Paket B', 'quantity' => 1, 'unit_price' => 30_000, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);
        $rate = $inv->installments->sole();
        app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Stripe, today()->subDays(5)->toDateString(), 'pi_st28_'.$suffix, $admin, checkoutSessionId: 'cs_test_st28_'.$suffix);
        $settlement = StripeCheckoutSettlement::query()->where('payment_installment_id', $rate->id)->sole();

        return [$inv->fresh(['installments', 'items']), $settlement];
    };

    // 1) UI flow (P3 & P3-POST): pending attempt for position 1 (29_750 of 65_450) with 0 succeeded Stripe steps
    [$invUi, $sUi] = $makeStripeTwoPosInvoice('ui');
    $item1Ui = $invUi->items->sortBy('id')->first();
    CreditNoteRefundAttempt::create([
        'invoice_id' => $invUi->id,
        'request_token' => 'tok-st28-ui',
        'amount' => 29_750,
        'refund_amount' => 29_750,
        'credited_item_ids' => [(int) $item1Ui->id],
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $sUi->id,
            'session_id' => 'cs_test_st28_ui',
            'payment_intent_id' => 'pi_st28_ui',
            'amount' => 29_750,
            'step_key' => 'tok-st28-ui',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invUi->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('refundToken', 'tok-st28-ui')
            ->where('pendingPositions', [1])
            ->where('draftState.amount', 29_750)
            ->where('draftState.positions', [1])
            ->where('draftState.creditFullRemainder', false));

    $fakeUi = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_st28_ui', 'object' => 'refund', 'amount' => 29_750, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeUi);

    // Mismatched full amount (65_450) on [1] -> MUST reject (422 / session errors), ZERO credit note, ZERO POST /v1/refunds
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invUi->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invUi->public_id}/gutschrift", [
            'positions' => [1],
            'amount' => 65_450,
            'reason' => 'Retry mit falschem Betrag',
            'refund_token' => 'tok-st28-ui',
        ])
        ->assertSessionHasErrors();

    // Mismatched position ([2], 35_700) under same pending token -> MUST reject
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invUi->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invUi->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 35_700,
            'reason' => 'Retry mit falscher Position',
            'refund_token' => 'tok-st28-ui',
        ])
        ->assertSessionHasErrors();

    expect(CreditNote::query()->where('invoice_id', $invUi->id)->count())->toBe(0)
        ->and(array_filter($fakeUi->requests, fn (array $r) => strtolower($r['method']) === 'post'))->toHaveCount(0);

    // Valid retry with [1] (and amount 29_750) succeeds and refunds exactly 29_750
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invUi->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invUi->public_id}/gutschrift", [
            'positions' => [1],
            'amount' => 29_750,
            'reason' => 'Korrekter Retry',
            'refund_token' => 'tok-st28-ui',
        ])
        ->assertSessionHasNoErrors();

    $uiNote = CreditNote::query()->where('invoice_id', $invUi->id)->sole();
    expect($uiNote->amount)->toBe(29_750)
        ->and($uiNote->effectiveRefundAmount())->toBe(29_750)
        ->and($uiNote->credited_item_ids)->toBe([(int) $item1Ui->id]);

    // 2) REST API flow: pending attempt on [1] (29_750) -> mismatched amount/positions rejected 422, matching retry derives & completes 29_750
    [$invApi, $sApi] = $makeStripeTwoPosInvoice('api');
    $item1Api = $invApi->items->sortBy('id')->first();
    $tokenModel = ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]);
    $plain = bearerToken($tokenModel);
    $apiIdemKey = 'st28-api-key';
    $apiAttemptToken = 'api:'.hash('sha256', ApiToken::class.'|'.$tokenModel->getKey().'|'.$apiIdemKey);

    CreditNoteRefundAttempt::create([
        'invoice_id' => $invApi->id,
        'request_token' => $apiAttemptToken,
        'amount' => 29_750,
        'refund_amount' => 29_750,
        'credited_item_ids' => [(int) $item1Api->id],
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $sApi->id,
            'session_id' => 'cs_test_st28_api',
            'payment_intent_id' => 'pi_st28_api',
            'amount' => 29_750,
            'step_key' => $apiAttemptToken,
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    $fakeApi = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_st28_api', 'object' => 'refund', 'amount' => 29_750, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeApi);

    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', $apiIdemKey)
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'positions' => [1],
            'amount' => 65_450,
            'reason' => 'API falscher Betrag',
        ])
        ->assertUnprocessable();

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', $apiIdemKey)
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'amount' => 65_450,
            'reason' => 'API ohne Positionen',
        ])
        ->assertUnprocessable();

    expect(CreditNote::query()->where('invoice_id', $invApi->id)->count())->toBe(0);

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', $apiIdemKey)
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'positions' => [1],
            'reason' => 'API Retry',
        ])
        ->assertCreated();

    expect(CreditNote::query()->where('invoice_id', $invApi->id)->sole()->amount)->toBe(29_750);

    // 3) MCP flow: pending attempt under request_token -> mismatched amount/positions rejected, matching retry completes 29_750
    [$invMcp, $sMcp] = $makeStripeTwoPosInvoice('mcp');
    $item1Mcp = $invMcp->items->sortBy('id')->first();
    $fakeMcp = new FakeStripeHttpClient([
        ['status' => 500, 'body' => ['error' => ['type' => 'api_error', 'message' => 'Temporary outage']]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_st28_mcp', 'object' => 'refund', 'amount' => 29_750, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeMcp);

    $mcpFail = $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'st28-mcp-1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'issue_credit_note',
                'arguments' => [
                    'invoice' => $invMcp->public_id,
                    'positions' => [1],
                    'reason' => 'MCP Erstversuch',
                    'request_token' => 'mcp-pend-1',
                ],
            ],
        ])
        ->assertOk()
        ->json('result');
    expect($mcpFail['isError'] ?? false)->toBeTrue();

    // Mismatched position [2] under same request_token -> MUST error and NOT refund
    $mcpMismatch = $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'st28-mcp-2',
            'method' => 'tools/call',
            'params' => [
                'name' => 'issue_credit_note',
                'arguments' => [
                    'invoice' => $invMcp->public_id,
                    'positions' => [2],
                    'reason' => 'MCP falsche Position',
                    'request_token' => 'mcp-pend-1',
                ],
            ],
        ])
        ->assertOk()
        ->json('result');
    expect($mcpMismatch['isError'] ?? false)->toBeTrue()
        ->and(CreditNote::query()->where('invoice_id', $invMcp->id)->count())->toBe(0);

    // Matching retry with positions: [1] and same request_token -> succeeds with 29_750
    $mcpOk = $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'st28-mcp-3',
            'method' => 'tools/call',
            'params' => [
                'name' => 'issue_credit_note',
                'arguments' => [
                    'invoice' => $invMcp->public_id,
                    'positions' => [1],
                    'reason' => 'MCP Retry',
                    'request_token' => 'mcp-pend-1',
                ],
            ],
        ])
        ->assertOk()
        ->json('result');
    expect($mcpOk['isError'] ?? false)->toBeFalse()
        ->and(CreditNote::query()->where('invoice_id', $invMcp->id)->sole()->amount)->toBe(29_750)
        ->and(CreditNote::query()->where('invoice_id', $invMcp->id)->sole()->credited_item_ids)->toBe([(int) $item1Mcp->id]);
});

it('ST-29 (Fund 4): IssueCreditNote::resolveItemSelectionAmount uses remaining item balance when positions are passed without amount (P4)', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'ST29 Kunde', 'email' => 'st29.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-ST29-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 42_017, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(10)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);
    $rate = $rates[0]->fresh();

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Anzahlung', 'installment' => $rate],
            ['title' => 'Frei 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ['title' => 'Frei 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'ST29-1', $admin);

    $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $free1 = $freeItems[0];
    $free2 = $freeItems[1];

    // Partial group 0 € credit 12_000 across [free1 (10_000), free2 (10_000)] -> 4_000 remaining on each, openFreeUnpaid = 8_000
    app(IssueCreditNote::class)($inv->fresh(), 12_000, 'Gruppe 1', $admin, itemIds: [(int) $free1->id, (int) $free2->id], refundAmount: 0);

    // Over-amount 5_000 on [free2] MUST fail with 422
    expect(fn () => app(IssueCreditNote::class)($inv->fresh(), 5_000, 'Zu hoch', $admin, itemIds: [(int) $free2->id], refundAmount: 0))
        ->toThrow(ValidationException::class);

    // Follow-up on [free2] with amount = null MUST derive exact remaining balance 4_000 (NOT min(10_000, 8_000) = 8_000!) and succeed at 7% VAT
    $note2 = app(IssueCreditNote::class)($inv->fresh(), null, 'Rest free2', $admin, itemIds: [(int) $free2->id], refundAmount: 0);

    expect($note2->amount)->toBe(4_000)
        ->and($note2->effectiveRefundAmount())->toBe(0)
        ->and($note2->credited_item_ids)->toBe([(int) $free2->id])
        ->and(collect($note2->tax_lines)->pluck('rate')->all())->toBe([700])
        ->and($inv->fresh(['installments', 'items', 'creditNotes'])->openFreeUnpaidAmount())->toBe(4_000);
});

it('ST-30 (Fund 5): server state endpoint computes live CreditNote builder amount, over flag and stripeRefundAmount without client math', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'ST30 Kunde', 'email' => 'st30.'.uniqid().'@example.test']);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [
            ['title' => 'Paket A', 'quantity' => 1, 'unit_price' => 25_000, 'vat_rate' => 1900],
            ['title' => 'Paket B', 'quantity' => 1, 'unit_price' => 30_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($inv->installments->sole(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'ST30-1', $admin);

    useSurface(Surface::ADMIN);

    // 1) Selecting only position 1 returns 29_750 from the server
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$inv->public_id}/gutschrift/berechnen", [
            'positions' => [1],
            'credit_full_remainder' => false,
        ])
        ->assertOk()
        ->assertJson([
            'amount' => 29_750,
            'effectiveRefundAmount' => 29_750,
            'over' => false,
            'positions' => [1],
        ]);

    // 2) Selecting empty positions [] returns amount 0 consistently with CreditNoteDraft::resolveState()
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$inv->public_id}/gutschrift/berechnen", [
            'positions' => [],
            'credit_full_remainder' => false,
        ])
        ->assertOk()
        ->assertJson([
            'amount' => 0,
            'effectiveRefundAmount' => 0,
            'over' => false,
            'positions' => [],
        ]);
});

it('ST-31 (R4-1): preserves cent-exact per-item VAT buckets across all credit orders and odd cent amounts without 1-cent skew', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $buildCancelledCombi = function (int $rate1Gross, int $free1Net, int $free2Net, int $free1Rate = 1900, int $free2Rate = 700) use ($admin) {
        $contact = Contact::factory()->create(['name' => 'R41 Kunde', 'email' => 'r41.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);
        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-R41-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 16_808, 'vat_rate' => 1900, 'sort_order' => 0]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, $rate1Gross + 10_000, [
            today()->subDays(10)->toDateString(),
            today()->addDays(20)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => $rate1Gross]);
        $rates[1]->update(['amount' => 10_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Rate 1 19%', 'installment' => $rates[0], 'vat_rate' => 1900],
                ['title' => 'Frei 1', 'quantity' => 1, 'unit_price' => $free1Net, 'vat_rate' => $free1Rate],
                ['title' => 'Frei 2', 'quantity' => 1, 'unit_price' => $free2Net, 'vat_rate' => $free2Rate],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R41-'.uniqid(), $admin);

        $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();

        return [$inv->fresh(['installments', 'items', 'creditNotes']), $freeItems[0], $freeItems[1]];
    };

    $assertExactTaxConservation = function (Invoice $invoice): void {
        $fresh = $invoice->fresh(['installments', 'items', 'creditNotes']);
        $full = InvoiceFigures::forInvoice($fresh);
        $byRate = [];
        foreach ($fresh->creditNotes as $note) {
            foreach ($note->tax_lines as $line) {
                $r = (int) $line['rate'];
                $byRate[$r] ??= ['net' => 0, 'vat' => 0];
                $byRate[$r]['net'] += (int) $line['net'];
                $byRate[$r]['vat'] += (int) $line['vat'];
            }
        }
        expect($fresh->openAmount())->toBe(0)
            ->and($fresh->refundableAmount())->toBe(0)
            ->and($fresh->creditedAmount())->toBe($full->gross);
        foreach ($full->rates as $line) {
            expect($byRate[(int) $line['rate']] ?? null)->toBe(['net' => (int) $line['net'], 'vat' => (int) $line['vat']]);
        }
    };

    // Exact R4-1 repro + multiple odd-cent / 50-50 tie combinations across 4 different step orders
    $scenarios = [
        // Exact R4-1: Rate 1 = 10_001 @ 19%, Frei 1 = 10_001 @ 19% (net 8_404), Frei 2 = 10_000 @ 7% (net 9_346), group 10_000
        ['rate1' => 10_001, 'free1Net' => 8_404, 'free2Net' => 9_346, 'groupAmount' => 10_000],
        // Odd cents: Rate 1 = 10_003 @ 19%, Frei 1 = 10_003 @ 19% (net 8_406), Frei 2 = 9_999 @ 7% (net 9_345), group 11_111
        ['rate1' => 10_003, 'free1Net' => 8_406, 'free2Net' => 9_345, 'groupAmount' => 11_111],
        // 50/50 tie: Rate 1 = 10_000 @ 19%, Frei 1 = 10_000 @ 19% (net 8_403), Frei 2 = 10_000 @ 7% (net 9_346), group 10_001
        ['rate1' => 10_000, 'free1Net' => 8_403, 'free2Net' => 9_346, 'groupAmount' => 10_001],
    ];

    foreach ($scenarios as $cfg) {
        // Order 1 (R4-1): group -> free1 -> rate1 -> free2
        [$inv1, $f1a, $f2a] = $buildCancelledCombi($cfg['rate1'], $cfg['free1Net'], $cfg['free2Net']);
        app(IssueCreditNote::class)($inv1->fresh(), $cfg['groupAmount'], 'Gruppe 0 EUR', $admin, refundAmount: 0);
        app(IssueCreditNote::class)($inv1->fresh(), null, 'Rest Frei 1', $admin, itemIds: [(int) $f1a->id], refundAmount: 0);
        app(IssueCreditNote::class)($inv1->fresh(), $cfg['rate1'], 'Erstattung Rate 1', $admin, refundAmount: $cfg['rate1']);
        app(IssueCreditNote::class)($inv1->fresh(), null, 'Rest Frei 2', $admin, itemIds: [(int) $f2a->id], refundAmount: 0);
        $assertExactTaxConservation($inv1);

        // Order 2: group -> rate1 -> free1 -> free2
        [$inv2, $f1b, $f2b] = $buildCancelledCombi($cfg['rate1'], $cfg['free1Net'], $cfg['free2Net']);
        app(IssueCreditNote::class)($inv2->fresh(), $cfg['groupAmount'], 'Gruppe 0 EUR', $admin, refundAmount: 0);
        app(IssueCreditNote::class)($inv2->fresh(), $cfg['rate1'], 'Erstattung Rate 1', $admin, refundAmount: $cfg['rate1']);
        app(IssueCreditNote::class)($inv2->fresh(), null, 'Rest Frei 1', $admin, itemIds: [(int) $f1b->id], refundAmount: 0);
        app(IssueCreditNote::class)($inv2->fresh(), null, 'Rest Frei 2', $admin, itemIds: [(int) $f2b->id], refundAmount: 0);
        $assertExactTaxConservation($inv2);

        // Order 3: rate1 -> group -> free1 -> free2
        [$inv3, $f1c, $f2c] = $buildCancelledCombi($cfg['rate1'], $cfg['free1Net'], $cfg['free2Net']);
        app(IssueCreditNote::class)($inv3->fresh(), $cfg['rate1'], 'Erstattung Rate 1', $admin, refundAmount: $cfg['rate1']);
        app(IssueCreditNote::class)($inv3->fresh(), $cfg['groupAmount'], 'Gruppe 0 EUR', $admin, refundAmount: 0);
        app(IssueCreditNote::class)($inv3->fresh(), null, 'Rest Frei 1', $admin, itemIds: [(int) $f1c->id], refundAmount: 0);
        app(IssueCreditNote::class)($inv3->fresh(), null, 'Rest Frei 2', $admin, itemIds: [(int) $f2c->id], refundAmount: 0);
        $assertExactTaxConservation($inv3);

        // Order 4: group -> free2 -> rate1 -> free1
        [$inv4, $f1d, $f2d] = $buildCancelledCombi($cfg['rate1'], $cfg['free1Net'], $cfg['free2Net']);
        app(IssueCreditNote::class)($inv4->fresh(), $cfg['groupAmount'], 'Gruppe 0 EUR', $admin, refundAmount: 0);
        app(IssueCreditNote::class)($inv4->fresh(), null, 'Rest Frei 2', $admin, itemIds: [(int) $f2d->id], refundAmount: 0);
        app(IssueCreditNote::class)($inv4->fresh(), $cfg['rate1'], 'Erstattung Rate 1', $admin, refundAmount: $cfg['rate1']);
        app(IssueCreditNote::class)($inv4->fresh(), null, 'Rest Frei 1', $admin, itemIds: [(int) $f1d->id], refundAmount: 0);
        $assertExactTaxConservation($inv4);
    }
});

it('ST-32 (R5-1A, R5-1A-reverse, Fund 3 & order sum invariant): single chronological ledger handles partially-paid mixed-VAT free items across every order and amount: null', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $buildPartialFreeMixedCombi = function () use ($admin) {
        $contact = Contact::factory()->create(['name' => 'R5 Kunde', 'email' => 'r5.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);
        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-R5-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 20_000, [
            today()->subDays(10)->toDateString(),
            today()->addDays(20)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 10_000]);
        $rates[1]->update(['amount' => 10_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Rate 1 19%', 'installment' => $rates[0], 'vat_rate' => 1900],
                ['title' => 'Frei 1 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
                ['title' => 'Frei 2 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R5-R1-'.uniqid(), $admin);
        $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
        app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R5-FR-'.uniqid(), $admin, amount: 4_000);

        $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();

        return [$project->fresh(), $plan->fresh(), $inv->fresh(['installments', 'items', 'creditNotes']), $freeItems[0], $freeItems[1]];
    };

    $assertLedgerAndTaxInvariant = function (Invoice $invoice, bool $expectClosed = true): void {
        $fresh = $invoice->fresh(['installments.plan', 'items', 'creditNotes']);
        $full = InvoiceFigures::forInvoice($fresh);
        $ledger = InvoiceFigures::allocateCreditLedger($fresh);

        foreach ($fresh->creditNotes as $note) {
            $key = 'id:'.$note->id;
            expect(array_sum($ledger['noteItemCredits'][$key] ?? []))->toBe((int) $note->amount)
                ->and(array_sum($ledger['noteInstallmentCredits'][$key] ?? []))->toBe((int) $note->amount)
                ->and(array_sum($ledger['noteInstallmentRefunds'][$key] ?? []))->toBe($note->effectiveRefundAmount());
        }

        expect(array_sum($ledger['remainingItems']))->toBe($full->gross - $fresh->creditedAmount())
            ->and(array_sum($ledger['remainingInstallmentPaid']))->toBe($fresh->paidAmount() - $fresh->refundedAmount());

        if ($expectClosed) {
            $byRate = [];
            foreach ($fresh->creditNotes as $note) {
                foreach ($note->tax_lines as $line) {
                    $r = (int) $line['rate'];
                    $byRate[$r] ??= ['net' => 0, 'vat' => 0];
                    $byRate[$r]['net'] += (int) $line['net'];
                    $byRate[$r]['vat'] += (int) $line['vat'];
                }
            }
            expect($fresh->openAmount())->toBe(0)
                ->and($fresh->refundableAmount())->toBe(0)
                ->and($fresh->creditedAmount())->toBe($full->gross);
            foreach ($full->rates as $line) {
                expect($byRate[(int) $line['rate']] ?? null)->toBe(['net' => (int) $line['net'], 'vat' => (int) $line['vat']]);
            }
        }
    };

    // 1) R5-1A: Cash 14_000 -> 4_001 [Frei 1] -> 3_999 [Frei 1] -> 8_000 [Frei 2]
    [, , $invA, $f1A, $f2A] = $buildPartialFreeMixedCombi();
    app(IssueCreditNote::class)($invA->fresh(), 14_000, 'Cash Erstattung', $admin, refundAmount: 14_000);
    $assertLedgerAndTaxInvariant($invA, false);
    app(IssueCreditNote::class)($invA->fresh(), 4_001, 'Teil 1 Frei 1', $admin, itemIds: [(int) $f1A->id], refundAmount: 0);
    $assertLedgerAndTaxInvariant($invA, false);
    $restF1A = app(IssueCreditNote::class)($invA->fresh(), 3_999, 'Rest Frei 1', $admin, itemIds: [(int) $f1A->id], refundAmount: 0);
    expect($restF1A->tax_lines)->toBe([['rate' => 700, 'net' => 3_738, 'vat' => 261]]);
    app(IssueCreditNote::class)($invA->fresh(), 8_000, 'Rest Frei 2', $admin, itemIds: [(int) $f2A->id], refundAmount: 0);
    $assertLedgerAndTaxInvariant($invA);

    // 2) R5-1A-reverse: 4_001 [Frei 1] -> 3_999 [Frei 1] -> 8_000 [Frei 2] -> Cash 14_000
    [, , $invRev, $f1R, $f2R] = $buildPartialFreeMixedCombi();
    app(IssueCreditNote::class)($invRev->fresh(), 4_001, 'Teil 1 Frei 1', $admin, itemIds: [(int) $f1R->id], refundAmount: 0);
    app(IssueCreditNote::class)($invRev->fresh(), 3_999, 'Rest Frei 1', $admin, itemIds: [(int) $f1R->id], refundAmount: 0);
    app(IssueCreditNote::class)($invRev->fresh(), 8_000, 'Rest Frei 2', $admin, itemIds: [(int) $f2R->id], refundAmount: 0);
    app(IssueCreditNote::class)($invRev->fresh(), 14_000, 'Cash Erstattung', $admin, refundAmount: 14_000);
    $assertLedgerAndTaxInvariant($invRev);

    // 3) Interleaved order: 4_001 [Frei 1] -> Cash 14_000 -> amount: null [Frei 1] -> amount: null [Frei 2]
    [, , $invMix1, $f1M1, $f2M1] = $buildPartialFreeMixedCombi();
    app(IssueCreditNote::class)($invMix1->fresh(), 4_001, 'Teil 1 Frei 1', $admin, itemIds: [(int) $f1M1->id], refundAmount: 0);
    app(IssueCreditNote::class)($invMix1->fresh(), 14_000, 'Cash Erstattung', $admin, refundAmount: 14_000);
    $assertLedgerAndTaxInvariant($invMix1, false);
    app(IssueCreditNote::class)($invMix1->fresh(), null, 'Rest Frei 1', $admin, itemIds: [(int) $f1M1->id], refundAmount: 0);
    app(IssueCreditNote::class)($invMix1->fresh(), null, 'Rest Frei 2', $admin, itemIds: [(int) $f2M1->id], refundAmount: 0);
    $assertLedgerAndTaxInvariant($invMix1);

    // 4) Interleaved split cash: Cash 7_000 -> 4_001 [Frei 1] -> Cash 7_000 -> amount: null [Frei 1] -> amount: null [Frei 2]
    [, , $invMix2, $f1M2, $f2M2] = $buildPartialFreeMixedCombi();
    app(IssueCreditNote::class)($invMix2->fresh(), 7_000, 'Cash Teil 1', $admin, refundAmount: 7_000);
    app(IssueCreditNote::class)($invMix2->fresh(), 4_001, 'Teil 1 Frei 1', $admin, itemIds: [(int) $f1M2->id], refundAmount: 0);
    app(IssueCreditNote::class)($invMix2->fresh(), 7_000, 'Cash Teil 2', $admin, refundAmount: 7_000);
    $assertLedgerAndTaxInvariant($invMix2, false);
    app(IssueCreditNote::class)($invMix2->fresh(), null, 'Rest Frei 1', $admin, itemIds: [(int) $f1M2->id], refundAmount: 0);
    app(IssueCreditNote::class)($invMix2->fresh(), null, 'Rest Frei 2', $admin, itemIds: [(int) $f2M2->id], refundAmount: 0);
    $assertLedgerAndTaxInvariant($invMix2);
});

it('ST-32b (Fund 3): single-position selection with amount: null after unallocated cash refund derives remaining balance from chronological ledger', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'R5F3 Kunde', 'email' => 'r5f3.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-R5F3-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 20_000, [
        today()->subDays(10)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 10_000]);
    $rates[1]->update(['amount' => 10_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Rate 1 19%', 'installment' => $rates[0], 'vat_rate' => 1900],
            ['title' => 'Frei 1 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
            ['title' => 'Frei 2 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R5F3-R1', $admin);
    $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R5F3-FR', $admin, amount: 4_000);

    $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $f1 = $freeItems[0];
    $f2 = $freeItems[1];

    app(IssueCreditNote::class)($inv->fresh(), 14_000, 'Cash Erstattung', $admin, refundAmount: 14_000);

    $remaining = InvoiceFigures::remainingItemBalances($inv->fresh(['items', 'installments', 'creditNotes']), $inv->fresh('creditNotes')->creditNotes);
    expect($remaining[(int) $f1->id])->toBe(8_000)
        ->and($remaining[(int) $f2->id])->toBe(8_000);

    $nullF1 = app(IssueCreditNote::class)($inv->fresh(), null, 'Rest Frei 1 auto', $admin, itemIds: [(int) $f1->id], refundAmount: 0);
    $nullF2 = app(IssueCreditNote::class)($inv->fresh(), null, 'Rest Frei 2 auto', $admin, itemIds: [(int) $f2->id], refundAmount: 0);

    expect($nullF1->amount)->toBe(8_000)
        ->and($nullF2->amount)->toBe(8_000)
        ->and($inv->fresh(['installments', 'items', 'creditNotes'])->openAmount())->toBe(0);
});

it('ST-33a (R6-BUG-1a & R6-BUG-1b): keeps rate-proportional VAT on follow-up credits after partial cash refund on both mixed-VAT and single-VAT combi invoices', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // R6-BUG-1a: Mixed-VAT combi (Rate 1 = 10_000 @ 19% paid; Frei 1 = 10_000 @ 7%, Frei 2 = 10_000 @ 19%, freeInst 4_000 paid)
    $contactA = Contact::factory()->create(['name' => 'R61A Kunde', 'email' => 'r61a.'.uniqid().'@example.test']);
    $projectA = ClientCase::factory()->create(['portal_visible' => true]);
    $projectA->attachContact($contactA, CaseContactRole::Primary);
    $shootA = Shoot::factory()->for($projectA, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectA->shoots()->where('id', '!=', $shootA->id)->delete();

    $quoteA = Quote::factory()->for($projectA, 'case')->create([
        'number' => 'AN-R61A-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quoteA->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $planA = app(CreatePaymentPlan::class)($projectA, 20_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
    $ratesA = $planA->installments()->orderBy('sort_order')->get()->values();
    $ratesA[0]->update(['amount' => 10_000]);
    $ratesA[1]->update(['amount' => 10_000]);

    $invA = app(IssueInvoice::class)->positions(
        $contactA,
        $projectA,
        [
            ['title' => 'Rate 1 19%', 'installment' => $ratesA[0], 'vat_rate' => 1900],
            ['title' => 'Frei 1 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
            ['title' => 'Frei 2 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($ratesA[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R61A-R1', $admin);
    $freeInstA = $invA->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInstA->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R61A-FR', $admin, amount: 4_000);
    $freeItemsA = $invA->items->whereNull('payment_installment_id')->sortBy('id')->values();

    // Partial refund 98,00 € (42,00 € Einbehalt) -> 80,00 € 0 € credit on [Frei 2 @ 19%] MUST carry ~19% VAT (1_277 ± 1 cent, NOT 971!)
    app(IssueCreditNote::class)($invA->fresh(), 9_800, 'Teil-Erstattung', $admin, refundAmount: 9_800);
    $free2NoteA = app(IssueCreditNote::class)($invA->fresh(), 8_000, 'Frei 2 0 EUR', $admin, itemIds: [(int) $freeItemsA[1]->id], refundAmount: 0);

    $expected19 = (new TaxCalculator)->splitGross(8_000, 1900);
    expect($free2NoteA->tax_lines)->toHaveCount(1)
        ->and($free2NoteA->tax_lines[0]['rate'])->toBe(1900)
        ->and(abs($free2NoteA->tax_lines[0]['vat'] - $expected19['vat']))->toBeLessThanOrEqual(1);

    // R6-BUG-1b: Pure 19% combi (Rate 1 = 10_000 paid; Frei 1 = 10_000 @ 19%, 2_000 paid)
    $contactB = Contact::factory()->create(['name' => 'R61B Kunde', 'email' => 'r61b.'.uniqid().'@example.test']);
    $projectB = ClientCase::factory()->create(['portal_visible' => true]);
    $projectB->attachContact($contactB, CaseContactRole::Primary);
    $shootB = Shoot::factory()->for($projectB, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectB->shoots()->where('id', '!=', $shootB->id)->delete();

    $quoteB = Quote::factory()->for($projectB, 'case')->create([
        'number' => 'AN-R61B-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quoteB->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quoteB->recalculateTotal();
    $quoteB->refresh()->snapshotVat();
    $quoteB->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $planB = app(CreatePaymentPlan::class)($projectB, 20_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
    $ratesB = $planB->installments()->orderBy('sort_order')->get()->values();
    $ratesB[0]->update(['amount' => 10_000]);
    $ratesB[1]->update(['amount' => 10_000]);

    $invB = app(IssueInvoice::class)->positions(
        $contactB,
        $projectB,
        [
            ['title' => 'Rate 1 19%', 'installment' => $ratesB[0], 'vat_rate' => 1900],
            ['title' => 'Frei 1 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($ratesB[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R61B-R1', $admin);
    $freeInstB = $invB->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInstB->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R61B-FR', $admin, amount: 2_000);
    $freeItemB = $invB->items->firstWhere('payment_installment_id', null);

    // Partial refund 60,00 € -> 80,00 € 0 € credit on [Frei 1 @ 19%] MUST carry ~19% VAT (1_277 ± 1 cent, NOT 1_228!)
    app(IssueCreditNote::class)($invB->fresh(), 6_000, 'Teil-Erstattung 19%', $admin, refundAmount: 6_000);
    $freeNoteB = app(IssueCreditNote::class)($invB->fresh(), 8_000, 'Frei 1 0 EUR', $admin, itemIds: [(int) $freeItemB->id], refundAmount: 0);

    expect($freeNoteB->tax_lines)->toHaveCount(1)
        ->and($freeNoteB->tax_lines[0]['rate'])->toBe(1900)
        ->and(abs($freeNoteB->tax_lines[0]['vat'] - $expected19['vat']))->toBeLessThanOrEqual(1);
});

it('ST-33b (R6-BUG-2): respects per-installment lower bounds in allocateNoteByTaxLines when a plan rate carries mixed VAT from the quote', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'R62 Kunde', 'email' => 'r62.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    // Accepted mixed-VAT quote: 100 € @ 19% + 100 € @ 7% -> Rate 1 (10_000) carries 5_000 @ 19% + 5_000 @ 7%
    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-R62-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Fotografie 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->items()->create(['title' => 'Album 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700, 'sort_order' => 1]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 20_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 10_000]);
    $rates[1]->update(['amount' => 10_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Rate 1 Mischsatz', 'installment' => $rates[0]],
            ['title' => 'Frei 1 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
            ['title' => 'Frei 2 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R62-R1', $admin);
    $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R62-FR', $admin, amount: 4_000);
    $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();

    // 14_000 Cash refund -> 4_001 on [Frei 1] -> 3_999 on [Frei 1] -> 8_000 on [Frei 2]: MUST NOT 422!
    app(IssueCreditNote::class)($inv->fresh(), 14_000, 'Cash Erstattung', $admin, refundAmount: 14_000);
    app(IssueCreditNote::class)($inv->fresh(), 4_001, 'Teil 1 Frei 1', $admin, itemIds: [(int) $freeItems[0]->id], refundAmount: 0);
    app(IssueCreditNote::class)($inv->fresh(), 3_999, 'Rest Frei 1', $admin, itemIds: [(int) $freeItems[0]->id], refundAmount: 0);
    app(IssueCreditNote::class)($inv->fresh(), 8_000, 'Rest Frei 2', $admin, itemIds: [(int) $freeItems[1]->id], refundAmount: 0);

    $fresh = $inv->fresh(['installments', 'items', 'creditNotes']);
    $full = InvoiceFigures::forInvoice($fresh);
    $byRate = [];
    foreach ($fresh->creditNotes as $note) {
        foreach ($note->tax_lines as $line) {
            $r = (int) $line['rate'];
            $byRate[$r] ??= ['net' => 0, 'vat' => 0];
            $byRate[$r]['net'] += (int) $line['net'];
            $byRate[$r]['vat'] += (int) $line['vat'];
        }
    }

    expect($fresh->openAmount())->toBe(0)
        ->and($fresh->refundableAmount())->toBe(0)
        ->and($fresh->creditedAmount())->toBe($full->gross);
    foreach ($full->rates as $line) {
        expect($byRate[(int) $line['rate']] ?? null)->toBe(['net' => (int) $line['net'], 'vat' => (int) $line['vat']]);
    }
});

it('ST-33c (R6-BUG-3): SettlePaymentPlan :part:2 retry succeeds after earlier unallocated partial credit on single-VAT combi invoice', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_r63',
    ]);

    $contact = Contact::factory()->create(['name' => 'R63 Kunde', 'email' => 'r63.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-R63-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [today()->subDays(20)->toDateString(), today()->addDays(20)->toDateString()]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Rate 1', 'installment' => $rates[0]],
            ['title' => 'Zusatzpaket', 'quantity' => 1, 'unit_price' => 42_017, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(9)->toDateString(), 'R63-FR', $admin);
    // Pay Rate 1 via 2 Stripe settlements (15_000 + 35_000)
    $rates[0]->update([
        'status' => PaymentInstallmentStatus::Paid,
        'settled_via' => SettledVia::Stripe,
        'paid_on' => today()->subDays(9)->toDateString(),
        'paid_amount' => 50_000,
        'payment_reference' => 'pi_r63_2',
    ]);
    StripeCheckoutSettlement::create([
        'session_id' => 'cs_test_r63_1',
        'payment_installment_id' => $rates[0]->id,
        'payment_intent_id' => 'pi_r63_1',
        'amount' => 15_000,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::create([
        'session_id' => 'cs_test_r63_2',
        'payment_installment_id' => $rates[0]->id,
        'payment_intent_id' => 'pi_r63_2',
        'amount' => 35_000,
        'applied' => true,
    ]);

    // Earlier unallocated partial credit 20_000 (skipStripeRefund: true)
    app(IssueCreditNote::class)($inv->fresh(), 20_000, 'Frühere Teilgutschrift', $admin, skipStripeRefund: true);

    // SettlePaymentPlan Step 1 (15_000) succeeds, Step 2 (35_000) fails on Stripe -> Retry MUST succeed!
    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_r63_1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'Temp error']]],
        ['status' => 200, 'body' => ['id' => 're_r63_2', 'object' => 'refund', 'amount' => 35_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'credit', 'amount' => 50_000]], $admin))
        ->toThrow(ValidationException::class);

    // Retry (:part:2 for 35_000) MUST NOT fail with 422 "Höchstens 250 € gutschreibbar"
    app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'credit', 'amount' => 50_000]], $admin);

    $fresh = $inv->fresh(['installments', 'items', 'creditNotes']);
    expect($plan->fresh()->isSettled())->toBeTrue()
        ->and($fresh->refundedAmount())->toBe(70_000)
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']))->paidTotal)->toBe(0);
});

it('ST-34 (Generative Invariant): preserves refund<=credit, exact net+vat, per-item VAT within 1 cent, zero false 422, and idempotent retry across generated scenarios and orders', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $checkInvariants = function (Invoice $invoice, ?CreditNote $latestNote = null): void {
        $fresh = $invoice->fresh(['installments.plan', 'items', 'creditNotes']);
        $full = InvoiceFigures::forInvoice($fresh);
        $ledger = InvoiceFigures::allocateCreditLedger($fresh);

        $cumInstCredits = [];
        $cumInstRefunds = [];

        foreach ($fresh->creditNotes as $note) {
            $key = 'id:'.$note->id;
            $itemSum = array_sum($ledger['noteItemCredits'][$key] ?? []);
            $instCreditSum = array_sum($ledger['noteInstallmentCredits'][$key] ?? []);
            $instRefundSum = array_sum($ledger['noteInstallmentRefunds'][$key] ?? []);

            expect($itemSum)->toBe((int) $note->amount)
                ->and($instCreditSum)->toBe((int) $note->amount)
                ->and($instRefundSum)->toBe($note->effectiveRefundAmount());

            // Per-note invariant: refund <= credit on every installment
            foreach ($ledger['noteInstallmentRefunds'][$key] ?? [] as $instId => $r) {
                expect($r)->toBeLessThanOrEqual($ledger['noteInstallmentCredits'][$key][$instId] ?? 0);
            }

            // Sum(net + vat) === note->amount and each rate line within +-1 cent of rate VAT
            if (is_array($note->tax_lines) && $note->tax_lines !== []) {
                $taxSum = 0;

                foreach ($note->tax_lines as $line) {
                    $lineGross = (int) $line['net'] + (int) $line['vat'];
                    $taxSum += $lineGross;
                    $expected = (new TaxCalculator)->splitGross($lineGross, (int) $line['rate']);
                    expect(abs((int) $line['vat'] - $expected['vat']))->toBeLessThanOrEqual(1);
                }

                expect($taxSum)->toBe((int) $note->amount);
            }

            foreach ($ledger['noteInstallmentCredits'][$key] ?? [] as $instId => $c) {
                $cumInstCredits[$instId] = ($cumInstCredits[$instId] ?? 0) + $c;
            }
            foreach ($ledger['noteInstallmentRefunds'][$key] ?? [] as $instId => $r) {
                $cumInstRefunds[$instId] = ($cumInstRefunds[$instId] ?? 0) + $r;
            }
        }

        // Cumulative invariant: refund <= credit per installment
        foreach ($cumInstRefunds as $instId => $r) {
            expect($r)->toBeLessThanOrEqual($cumInstCredits[$instId] ?? 0);
        }

        // Per-item remaining tax buckets must stay within +-1 cent of rate-proportional VAT
        if (is_array($ledger['remainingItemTax'])) {
            foreach ($ledger['remainingItemTax'] as $buckets) {
                foreach ($buckets as $rate => $bucket) {
                    $remGross = (int) $bucket['net'] + (int) $bucket['vat'];

                    if ($remGross > 0) {
                        $expected = (new TaxCalculator)->splitGross($remGross, (int) $rate);
                        expect(abs((int) $bucket['vat'] - $expected['vat']))->toBeLessThanOrEqual(1);
                    }
                }
            }
        }

        // Invariant: single-rate latest note VAT within +-1 cent of rate-proportional VAT
        if ($latestNote !== null && is_array($latestNote->tax_lines) && count($latestNote->tax_lines) === 1) {
            $line = $latestNote->tax_lines[0];
            $expected = (new TaxCalculator)->splitGross((int) $line['net'] + (int) $line['vat'], (int) $line['rate']);
            expect(abs((int) $line['vat'] - $expected['vat']))->toBeLessThanOrEqual(1);
        }

        // Invariant: remaining totals match invoice gross - credited / paid - refunded
        expect(array_sum($ledger['remainingItems']))->toBe($full->gross - $fresh->creditedAmount())
            ->and(array_sum($ledger['remainingInstallmentPaid']))->toBe($fresh->paidAmount() - $fresh->refundedAmount());
    };

    $configs = [
        // 1) Pure 19% combi, partial free payment, odd cents
        ['quoteMixed' => false, 'rate1Gross' => 10_001, 'rate1Paid' => 10_001, 'free' => [[8_404, 1900], [8_403, 1900]], 'freePaid' => 2_500, 'cashTranches' => [6_001, 6_500]],
        // 2) Single-VAT quote + mixed-VAT free items (19% + 7%), partial free payment
        ['quoteMixed' => false, 'rate1Gross' => 10_003, 'rate1Paid' => 10_003, 'free' => [[9_346, 700], [8_404, 1900]], 'freePaid' => 4_001, 'cashTranches' => [9_803, 4_201]],
        // 3) Mixed-VAT quote (19% + 7% inside Rate 1!) + mixed-VAT free items, partial free payment
        ['quoteMixed' => true, 'rate1Gross' => 10_000, 'rate1Paid' => 10_000, 'free' => [[9_346, 700], [8_403, 1900]], 'freePaid' => 4_000, 'cashTranches' => [9_000, 5_000]],
        // 4) Mixed-VAT quote + 0 € paid on free items, single cash refund + partial free credits
        ['quoteMixed' => true, 'rate1Gross' => 10_001, 'rate1Paid' => 10_001, 'free' => [[9_345, 700], [8_406, 1900]], 'freePaid' => 0, 'cashTranches' => [6_000, 4_001]],
        // 5) Partial-paid Rate 1 (mixed-VAT quote) + partial-paid mixed-VAT free items (SettlePaymentPlan + free credits)
        ['quoteMixed' => true, 'rate1Gross' => 10_003, 'rate1Paid' => 6_001, 'free' => [[9_346, 700], [8_404, 1900]], 'freePaid' => 3_001, 'cashTranches' => [5_001, 4_001]],
    ];

    foreach ($configs as $cIdx => $cfg) {
        foreach (['cash_first', 'free_first', 'interleaved'] as $order) {
            $contact = Contact::factory()->create(['name' => "Gen {$cIdx} {$order}", 'email' => "gen.{$cIdx}.{$order}.".uniqid().'@example.test']);
            $project = ClientCase::factory()->create(['portal_visible' => true]);
            $project->attachContact($contact, CaseContactRole::Primary);
            $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
            $project->shoots()->where('id', '!=', $shoot->id)->delete();

            $quote = Quote::factory()->for($project, 'case')->create([
                'number' => "AN-GEN-{$cIdx}-".uniqid(),
                'status' => QuoteStatus::Draft,
                'vat_mode' => 'standard',
                'vat_rate' => 1900,
            ]);
            if ($cfg['quoteMixed']) {
                $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900, 'sort_order' => 0]);
                $quote->items()->create(['title' => 'Album 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700, 'sort_order' => 1]);
            } else {
                $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
            }
            $quote->recalculateTotal();
            $quote->refresh()->snapshotVat();
            $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

            $plan = app(CreatePaymentPlan::class)($project, $cfg['rate1Gross'] + 10_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
            $rates = $plan->installments()->orderBy('sort_order')->get()->values();
            $rates[0]->update(['amount' => $cfg['rate1Gross']]);
            $rates[1]->update(['amount' => 10_000]);

            $positions = [['title' => 'Rate 1', 'installment' => $rates[0]]];
            foreach ($cfg['free'] as $fIdx => [$net, $vatRate]) {
                $positions[] = ['title' => "Frei {$fIdx}", 'quantity' => 1, 'unit_price' => $net, 'vat_rate' => $vatRate];
            }

            $inv = app(IssueInvoice::class)->positions($contact, $project, $positions, today()->addDays(10)->toDateString(), [], $admin)->fresh(['installments', 'items']);
            app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), "G{$cIdx}-R1-".uniqid(), $admin, amount: $cfg['rate1Paid']);
            if ($cfg['freePaid'] > 0) {
                $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
                app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), "G{$cIdx}-FR-".uniqid(), $admin, amount: $cfg['freePaid']);
            }

            $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();
            $f1 = (int) $freeItems[0]->id;
            $f2 = (int) $freeItems[1]->id;

            $issueCash = function (int $amt, string $tok, ?int $explicitRefund = null) use ($inv, $admin, $checkInvariants): void {
                $ref = $explicitRefund ?? $amt;
                $note = app(IssueCreditNote::class)($inv->fresh(), $amt, 'Cash '.$tok, $admin, idempotencyKey: $tok, refundAmount: $ref);
                $checkInvariants($inv, $note);
                // Idempotent retry MUST return exact same note with unchanged balances
                $replay = app(IssueCreditNote::class)($inv->fresh(), $amt, 'Cash '.$tok, $admin, idempotencyKey: $tok, refundAmount: $ref);
                expect($replay->id)->toBe($note->id);
                $checkInvariants($inv, $replay);
            };
            $issueFree = function (?int $amt, array $ids, string $tok) use ($inv, $admin, $checkInvariants): void {
                $note = app(IssueCreditNote::class)($inv->fresh(), $amt, 'Free '.$tok, $admin, idempotencyKey: $tok, itemIds: $ids, refundAmount: 0);
                $checkInvariants($inv, $note);
                $replay = app(IssueCreditNote::class)($inv->fresh(), $amt, 'Free '.$tok, $admin, idempotencyKey: $tok, itemIds: $ids, refundAmount: 0);
                expect($replay->id)->toBe($note->id);
            };

            if ($cfg['rate1Paid'] < $cfg['rate1Gross']) {
                // Partial-paid rate: settle unpaid rate portion via SettlePaymentPlan first, then finish free + Einbehalt across orders
                app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'credit', 'amount' => 2_501]], $admin);
                $checkInvariants($inv);

                $remCash = $inv->fresh(['installments', 'creditNotes'])->refundableAmount();
                $tranche1 = (int) floor($remCash / 2);
                $tranche2 = $remCash - $tranche1;

                if ($order === 'cash_first') {
                    $issueCash($tranche1, "tok-{$cIdx}-cf-1");
                    $issueCash($tranche2, "tok-{$cIdx}-cf-2");
                    $issueFree(3_501, [$f1], "tok-{$cIdx}-cf-3");
                    $issueFree(null, [$f1], "tok-{$cIdx}-cf-4");
                    $issueFree(null, [$f2], "tok-{$cIdx}-cf-5");
                } elseif ($order === 'free_first') {
                    $issueFree(3_501, [$f1], "tok-{$cIdx}-ff-1");
                    $issueFree(3_000, [$f1, $f2], "tok-{$cIdx}-ff-2");
                    $issueFree(null, [$f1, $f2], "tok-{$cIdx}-ff-3");
                    $issueCash($tranche1, "tok-{$cIdx}-ff-4");
                    $issueCash($tranche2, "tok-{$cIdx}-ff-5");
                } else {
                    $issueCash($tranche1, "tok-{$cIdx}-in-1");
                    $issueFree(3_501, [$f1], "tok-{$cIdx}-in-2");
                    $issueCash($tranche2, "tok-{$cIdx}-in-3");
                    $issueFree(null, [$f1], "tok-{$cIdx}-in-4");
                    $issueFree(null, [$f2], "tok-{$cIdx}-in-5");
                }
            } elseif ($order === 'cash_first') {
                $issueCash($cfg['cashTranches'][0], "tok-{$cIdx}-cf-1");
                $issueCash($cfg['cashTranches'][1], "tok-{$cIdx}-cf-2");
                $issueFree(4_001, [$f1], "tok-{$cIdx}-cf-3");
                $issueFree(null, [$f1], "tok-{$cIdx}-cf-4");
                $issueFree(null, [$f2], "tok-{$cIdx}-cf-5");
            } elseif ($order === 'free_first') {
                $issueFree(4_001, [$f1], "tok-{$cIdx}-ff-1");
                $issueFree(3_500, [$f1, $f2], "tok-{$cIdx}-ff-2");
                $issueFree(null, [$f1, $f2], "tok-{$cIdx}-ff-3");
                $issueCash($cfg['cashTranches'][0], "tok-{$cIdx}-ff-4");
                $issueCash($cfg['cashTranches'][1], "tok-{$cIdx}-ff-5");
            } else {
                $issueCash($cfg['cashTranches'][0], "tok-{$cIdx}-in-1");
                $issueFree(4_001, [$f1], "tok-{$cIdx}-in-2");
                $issueCash($cfg['cashTranches'][1], "tok-{$cIdx}-in-3");
                $issueFree(null, [$f1], "tok-{$cIdx}-in-4");
                $issueFree(null, [$f2], "tok-{$cIdx}-in-5");
            }

            // Every scenario must close to exact 0 open, 0 refundable, exact invoice VAT sum
            $finalFresh = $inv->fresh(['installments', 'items', 'creditNotes']);
            $fullFinal = InvoiceFigures::forInvoice($finalFresh);
            $byRate = [];
            foreach ($finalFresh->creditNotes as $note) {
                foreach ($note->tax_lines as $line) {
                    $r = (int) $line['rate'];
                    $byRate[$r] ??= ['net' => 0, 'vat' => 0];
                    $byRate[$r]['net'] += (int) $line['net'];
                    $byRate[$r]['vat'] += (int) $line['vat'];
                }
            }
            expect($finalFresh->openAmount())->toBe(0)
                ->and($finalFresh->refundableAmount())->toBe(0)
                ->and($finalFresh->creditedAmount())->toBe($fullFinal->gross);
            foreach ($fullFinal->rates as $line) {
                expect($byRate[(int) $line['rate']] ?? null)->toBe(['net' => (int) $line['net'], 'vat' => (int) $line['vat']]);
            }

            // Invariant: nothing creditable left -> 422 (both unallocated and explicit)
            expect(fn () => app(IssueCreditNote::class)($inv->fresh(), 1, 'Over', $admin, idempotencyKey: "over-u-{$cIdx}-{$order}"))
                ->toThrow(ValidationException::class);
            expect(fn () => app(IssueCreditNote::class)($inv->fresh(), 1, 'Over pos', $admin, idempotencyKey: "over-p-{$cIdx}-{$order}", itemIds: [$f1], refundAmount: 0))
                ->toThrow(ValidationException::class);
        }
    }

    // Active-order single-VAT reclaim orders: unallocated cash refund + explicit position credits (must preserve per-note refund<=credit)
    foreach (['unalloc_then_explicit', 'explicit_then_unalloc'] as $activeOrder) {
        $contact = Contact::factory()->create(['name' => "Active {$activeOrder}", 'email' => "act.{$activeOrder}.".uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-ACT-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 16_808, 'vat_rate' => 1900, 'sort_order' => 0]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 20_002, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 10_001]);
        $rates[1]->update(['amount' => 10_001]);

        $inv = app(IssueInvoice::class)->positions($contact, $project, [
            ['title' => 'Rate 1', 'installment' => $rates[0]],
            ['title' => 'Frei 1', 'quantity' => 1, 'unit_price' => 8_404, 'vat_rate' => 1900],
            ['title' => 'Frei 2', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
        ], today()->addDays(10)->toDateString(), [], $admin)->fresh(['installments', 'items']);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'ACT-R1-'.uniqid(), $admin);
        $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
        app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'ACT-FR-'.uniqid(), $admin);

        $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();
        $f1 = (int) $freeItems[0]->id;

        if ($activeOrder === 'unalloc_then_explicit') {
            $n1 = app(IssueCreditNote::class)($inv->fresh(), 14_001, 'Teil', $admin, idempotencyKey: "act-{$activeOrder}-1");
            $checkInvariants($inv, $n1);
            $n2 = app(IssueCreditNote::class)($inv->fresh(), null, 'Frei 1', $admin, idempotencyKey: "act-{$activeOrder}-2", itemIds: [$f1]);
            $checkInvariants($inv, $n2);
        } else {
            $n1 = app(IssueCreditNote::class)($inv->fresh(), null, 'Frei 1', $admin, idempotencyKey: "act-{$activeOrder}-1", itemIds: [$f1]);
            $checkInvariants($inv, $n1);
            $n2 = app(IssueCreditNote::class)($inv->fresh(), 14_001, 'Teil', $admin, idempotencyKey: "act-{$activeOrder}-2");
            $checkInvariants($inv, $n2);
        }

        // Complete remaining amount, then verify 0 remaining and 422 on over-credit
        $rem = $inv->fresh(['installments', 'creditNotes'])->refundableAmount();
        $n3 = app(IssueCreditNote::class)($inv->fresh(), $rem, 'Rest', $admin, idempotencyKey: "act-{$activeOrder}-3");
        $checkInvariants($inv, $n3);
        expect($inv->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
            ->and($inv->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(0);
        expect(fn () => app(IssueCreditNote::class)($inv->fresh(), 1, 'Over', $admin, idempotencyKey: "act-{$activeOrder}-4"))
            ->toThrow(ValidationException::class);
    }
});

it('ST-35a (R7-2): SettlePaymentPlan after prior unallocated cash refund keeps rate VAT off unpaid free items so 0 € free credit succeeds', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $makeScenario = function (bool $mixedQuote, int $rate1Paid) use ($admin): array {
        $contact = Contact::factory()->create(['name' => 'R7-2', 'email' => 'r72.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-R72-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        if ($mixedQuote) {
            $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900, 'sort_order' => 0]);
            $quote->items()->create(['title' => 'Album 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700, 'sort_order' => 1]);
        } else {
            $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
        }
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 20_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 10_000]);
        $rates[1]->update(['amount' => 10_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Rate 1', 'installment' => $rates[0]],
                ['title' => 'Frei 1 @ 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
                ['title' => 'Frei 2 @ 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R72-R1-'.uniqid(), $admin, amount: $rate1Paid);
        $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
        app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R72-FR-'.uniqid(), $admin, amount: 4_000);

        return [$plan->fresh(), $rates[0]->fresh(), $inv->fresh(['installments', 'items', 'creditNotes'])];
    };

    // Exact R7-2 repro (group 0-€ free credit)
    [$planA, $rateA, $invA] = $makeScenario(mixedQuote: false, rate1Paid: 10_000);
    $origA = InvoiceFigures::forInvoice($invA);
    $freeItemsA = $invA->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $f1A = (int) $freeItemsA[0]->id;
    $f2A = (int) $freeItemsA[1]->id;

    // 1) Prior partial cash refund 7_000 (unallocated)
    app(IssueCreditNote::class)($invA->fresh(), 7_000, 'Vorab-Teilerstattung', $admin, idempotencyKey: 'r72-a-1', refundAmount: 7_000);

    // 2) SettlePaymentPlan refunds remaining 5_000 on Rate 1 (pure 19% rate -> must carry pure 19% VAT, not 7%!)
    app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => 5_000]], $admin);

    $settleNoteA = $invA->fresh(['creditNotes'])->creditNotes->sortBy('id')->last();
    expect(collect($settleNoteA->tax_lines)->pluck('rate')->all())->toBe([1900]);

    // 3) 0-€ credit for unpaid 16_000 free items MUST succeed (no 422!)
    app(IssueCreditNote::class)($invA->fresh(), 16_000, 'Frei unbezahlt storniert', $admin, idempotencyKey: 'r72-a-3', itemIds: [$f1A, $f2A], refundAmount: 0);

    expect($invA->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($invA->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(2_000);

    // 4) Refund last 2_000 -> exact invoice VAT conservation
    app(IssueCreditNote::class)($invA->fresh(), 2_000, 'Rest Frei', $admin, idempotencyKey: 'r72-a-4', refundAmount: 2_000);

    $finalA = $invA->fresh(['installments', 'items', 'creditNotes']);
    expect($finalA->openAmount())->toBe(0)
        ->and($finalA->refundableAmount())->toBe(0)
        ->and($finalA->creditedAmount())->toBe($origA->gross);

    foreach ($origA->rates as $origLine) {
        $sumNet = (int) $finalA->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $finalA->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }

    // Single-item 0-€ free credit after R7-2 sequence ([Frei 1] alone, then [Frei 2] alone)
    [$planB, $rateB, $invB] = $makeScenario(mixedQuote: false, rate1Paid: 10_000);
    $freeItemsB = $invB->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $f1B = (int) $freeItemsB[0]->id;
    $f2B = (int) $freeItemsB[1]->id;

    app(IssueCreditNote::class)($invB->fresh(), 7_000, 'Vorab', $admin, idempotencyKey: 'r72-b-1', refundAmount: 7_000);
    app(SettlePaymentPlan::class)($planB->fresh(), [$rateB->public_id => ['action' => 'credit', 'amount' => 5_000]], $admin);
    app(IssueCreditNote::class)($invB->fresh(), 8_000, 'Frei 1', $admin, idempotencyKey: 'r72-b-3', itemIds: [$f1B], refundAmount: 0);
    app(IssueCreditNote::class)($invB->fresh(), 8_000, 'Frei 2', $admin, idempotencyKey: 'r72-b-4', itemIds: [$f2B], refundAmount: 0);
    expect($invB->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0);

    // Mixed-VAT quote (19% + 7% inside Rate 1) + prior unallocated cash refund -> SettlePaymentPlan -> 0-€ free credit -> final cash refund
    [$planC, $rateC, $invC] = $makeScenario(mixedQuote: true, rate1Paid: 10_000);
    $origC = InvoiceFigures::forInvoice($invC);
    $freeItemsC = $invC->items->whereNull('payment_installment_id')->sortBy('id')->values();
    app(IssueCreditNote::class)($invC->fresh(), 7_000, 'Vorab Mix', $admin, idempotencyKey: 'r72-c-1', refundAmount: 7_000);
    app(SettlePaymentPlan::class)($planC->fresh(), [$rateC->public_id => ['action' => 'credit', 'amount' => 5_000]], $admin);
    app(IssueCreditNote::class)($invC->fresh(), 16_000, 'Frei Mix', $admin, idempotencyKey: 'r72-c-3', itemIds: [(int) $freeItemsC[0]->id, (int) $freeItemsC[1]->id], refundAmount: 0);
    app(IssueCreditNote::class)($invC->fresh(), 2_000, 'Rest Mix', $admin, idempotencyKey: 'r72-c-4', refundAmount: 2_000);

    $finalC = $invC->fresh(['installments', 'items', 'creditNotes']);
    expect($finalC->openAmount())->toBe(0)
        ->and($finalC->refundableAmount())->toBe(0)
        ->and($finalC->creditedAmount())->toBe($origC->gross);

    foreach ($origC->rates as $origLine) {
        $sumNet = (int) $finalC->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $finalC->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }
});

it('ST-35b (R7-3): removes duplicate reclaim calculation and matches allocateCreditLedger chronologically on out-of-order notes and multi-item installments', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // 1) Exact R7-3 multi-item installment fixture: allocateCreditLedger allocates full 10_000 onto [Frei 1] without losing unpaid slack
    $contact = Contact::factory()->create(['name' => 'R7-3', 'email' => 'r73.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-R73-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 20_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 10_000]);
    $rates[1]->update(['amount' => 10_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Rate 1', 'installment' => $rates[0]],
            ['title' => 'Frei 1', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ['title' => 'Frei 2', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R73-FR-'.uniqid(), $admin, amount: 10_000);
    $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $f1 = (int) $freeItems[0]->id;

    // Seed unallocated note (18_000 gross / 10_000 refund) directly to match R7-3 state
    $n1 = CreditNote::create([
        'invoice_id' => $inv->id,
        'number' => 'GS-R73-1',
        'amount' => 18_000,
        'refund_amount' => 10_000,
        'reason' => 'Unzugeordnet',
        'issued_at' => now()->subDay(),
        'tax_lines' => [(new TaxCalculator)->splitGross(18_000, 1900)],
    ]);

    $f1Gross = InvoiceFigures::forItems($inv, [$f1])->gross;
    $probeNote = new CreditNote([
        'amount' => $f1Gross,
        'refund_amount' => 0,
        'credited_item_ids' => [$f1],
        'issued_at' => now(),
    ]);
    $ledgerWithProbe = InvoiceFigures::allocateCreditLedger($inv->fresh(['installments', 'items']), collect([$n1, $probeNote]));
    $probeKey = 'obj:'.spl_object_id($probeNote);
    $reclaimedBalance = InvoiceFigures::remainingItemBalances($inv->fresh(['installments', 'items']), collect([$n1]), reclaimForItemIds: [$f1])[$f1] ?? 0;
    expect(array_sum($ledgerWithProbe['noteItemCredits'][$probeKey] ?? []))->toBe(9_999)
        ->and($reclaimedBalance)->toBe(9_999);

    // 2) Out-of-order issued_at vs id on :part:2 retry via SettlePaymentPlan
    $contact2 = Contact::factory()->create(['name' => 'R7-3b', 'email' => 'r73b.'.uniqid().'@example.test']);
    $project2 = ClientCase::factory()->create(['portal_visible' => true]);
    $project2->attachContact($contact2, CaseContactRole::Primary);
    $shoot2 = Shoot::factory()->for($project2, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project2->shoots()->where('id', '!=', $shoot2->id)->delete();

    $quote2 = Quote::factory()->for($project2, 'case')->create([
        'number' => 'AN-R73B-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote2->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 50_420, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote2->recalculateTotal();
    $quote2->refresh()->snapshotVat();
    $quote2->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan2 = app(CreatePaymentPlan::class)($project2, 60_000, [
        today()->subDays(10)->toDateString(),
        today()->addDays(10)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates2 = $plan2->installments()->orderBy('sort_order')->get()->values();
    $rates2[0]->update(['amount' => 30_000]);
    $rates2[1]->update(['amount' => 20_000]);
    $rates2[2]->update(['amount' => 10_000]);

    $inv2 = app(IssueInvoice::class)->positions(
        $contact2,
        $project2,
        [
            ['title' => 'Rate 1', 'installment' => $rates2[0]],
            ['title' => 'Rate 2', 'installment' => $rates2[1]],
            ['title' => 'Frei 1', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    // Rate 1: 20_000 paid (10_000 unpaid); Rate 2: 0 paid (20_000 unpaid); Free: 10_000 paid (10_000 unpaid)
    app(MarkInstallmentPaid::class)($rates2[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R73B-R1', $admin, amount: 20_000);
    $freeInst2 = $inv2->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst2->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R73B-FR', $admin, amount: 10_000);
    $rate1Item2 = (int) $inv2->items->firstWhere('payment_installment_id', $rates2[0]->id)->id;

    // Lower ID has LATER issued_at (0-€ refund -> unpaid credit); higher ID has EARLIER issued_at (cash refund)
    CreditNote::create([
        'invoice_id' => $inv2->id,
        'number' => 'GS-R73B-1',
        'amount' => 20_000,
        'refund_amount' => 0,
        'reason' => 'Unpaid later',
        'issued_at' => now()->subHours(2),
        'tax_lines' => [(new TaxCalculator)->splitGross(20_000, 1900)],
    ]);
    CreditNote::create([
        'invoice_id' => $inv2->id,
        'number' => 'GS-R73B-2',
        'amount' => 12_000,
        'refund_amount' => 12_000,
        'reason' => 'Cash earlier',
        'issued_at' => now()->subDay(),
        'tax_lines' => [(new TaxCalculator)->splitGross(12_000, 1900)],
    ]);
    CreditNote::create([
        'invoice_id' => $inv2->id,
        'number' => 'GS-R73B-3',
        'amount' => 5_000,
        'refund_amount' => 5_000,
        'reason' => 'Part 1',
        'settlement_key' => "plan:{$plan2->id}:rate:{$rates2[0]->id}",
        'credited_item_ids' => [$rate1Item2],
        'issued_at' => now()->subHour(),
        'tax_lines' => [(new TaxCalculator)->splitGross(5_000, 1900)],
    ]);

    // Chronological order (Cash earlier -> Unpaid later -> Part 1) lets :part:2 reclaim both cash (onto Free) and unpaid (onto Rate 2)
    $remainingOnRate1 = app(IssueCreditNote::class)->preflight(
        $inv2->fresh(['installments', 'items', 'creditNotes']),
        15_000,
        refundInstallment: $rates2[0]->fresh(),
        itemIds: [$rate1Item2],
        settlementKey: "plan:{$plan2->id}:rate:{$rates2[0]->id}:part:2",
        refundAmount: 10_000,
    );
    expect($remainingOnRate1->gross)->toBe(15_000)
        ->and(method_exists(InvoiceFigures::class, 'reclaimableUnallocatedForItems'))->toBeFalse();
});

it('ST-36a (R8-1a & R8-1c): maxSettlementCreditable and SettlePaymentPlan respect allocateCreditLedger per-rate cash cap so over-cap returns 422 and dialog default preserves free VAT', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $makeR81 = function () use ($admin): array {
        $contact = Contact::factory()->create(['name' => 'R8-1', 'email' => 'r81.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-R81-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 16_807, 'vat_rate' => 1900, 'sort_order' => 0]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 20_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 10_000]);
        $rates[1]->update(['amount' => 10_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Rate 1', 'installment' => $rates[0]],
                ['title' => 'Frei 1 @ 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
                ['title' => 'Frei 2 @ 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);

        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R81-R1-'.uniqid(), $admin);
        $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
        app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R81-FR-'.uniqid(), $admin, amount: 4_000);

        // Prior unallocated cash refund 7_000 -> ledger allocates 5_000 to Rate 1, 2_000 to Free
        app(IssueCreditNote::class)($inv->fresh(), 7_000, 'Vorab-Teilerstattung', $admin, idempotencyKey: 'r81-pre-'.uniqid(), refundAmount: 7_000);

        return [$plan->fresh(), $rates[0]->fresh(), $inv->fresh(['installments', 'items', 'creditNotes'])];
    };

    // R8-1a: Dialog default MUST be 5_000 (not 7_000); over-cap 5_001 / 6_000 / 7_000 MUST fail 422 before issuing anything
    [$planA, $rateA, $invA] = $makeR81();
    $planDataA = PaymentPlanData::fromModel($planA->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planDataA->installments[0]->settleCreditable)->toBe(5_000);

    foreach ([5_001, 6_000, 7_000] as $overCap) {
        expect(fn () => app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => $overCap]], $admin))
            ->toThrow(ValidationException::class);
    }
    expect($invA->fresh(['creditNotes'])->creditNotes)->toHaveCount(1);

    // R8-1c: Settling with exact UI default (5_000) keeps remainingItemTax valid so tranched 4_001 + 3_999 on [Frei 1] and remainder on [Frei 2] succeed
    app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => $planDataA->installments[0]->settleCreditable]], $admin);

    $freeItemsA = $invA->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $f1A = (int) $freeItemsA[0]->id;
    $f2A = (int) $freeItemsA[1]->id;

    app(IssueCreditNote::class)($invA->fresh(), 4_001, 'Frei 1 Teil 1', $admin, idempotencyKey: 'r81c-1', itemIds: [$f1A], refundAmount: 0);
    app(IssueCreditNote::class)($invA->fresh(), 3_999, 'Frei 1 Teil 2', $admin, idempotencyKey: 'r81c-2', itemIds: [$f1A], refundAmount: 0);
    app(IssueCreditNote::class)($invA->fresh(), null, 'Frei 2 Rest', $admin, idempotencyKey: 'r81c-3', itemIds: [$f2A], refundAmount: 0);
    app(IssueCreditNote::class)($invA->fresh(), 2_000, 'Rest Cash Frei', $admin, idempotencyKey: 'r81c-4', refundAmount: 2_000);

    $finalA = $invA->fresh(['installments', 'items', 'creditNotes']);
    $origA = InvoiceFigures::forInvoice($finalA);
    expect($finalA->openAmount())->toBe(0)
        ->and($finalA->refundableAmount())->toBe(0)
        ->and($finalA->creditedAmount())->toBe($origA->gross);

    foreach ($origA->rates as $origLine) {
        $sumNet = (int) $finalA->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $finalA->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }
});

it('ST-36b (R8-2 & R8-1b): unpaid Rate 2 (Open) on mixed-VAT combi is excluded from paid cash base so prior refund + SettlePaymentPlan keep free items creditable', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $makeTwoRateCombi = function (int $rate2Vat) use ($admin): array {
        $contact = Contact::factory()->create(['name' => 'R8-2', 'email' => 'r82.'.uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-R82-'.uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 25_210, 'vat_rate' => 1900, 'sort_order' => 0]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 30_000, [
            today()->subDays(10)->toDateString(),
            today()->addDays(10)->toDateString(),
            today()->addDays(20)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 10_000]);
        $rates[1]->update(['amount' => 10_000]);
        $rates[2]->update(['amount' => 10_000]);

        $inv = app(IssueInvoice::class)->positions(
            $contact,
            $project,
            [
                ['title' => 'Rate 1', 'installment' => $rates[0], 'vat_rate' => 1900],
                ['title' => 'Rate 2', 'installment' => $rates[1], 'vat_rate' => $rate2Vat],
                ['title' => 'Frei 1 @ 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700],
                ['title' => 'Frei 2 @ 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ],
            today()->addDays(10)->toDateString(),
            [],
            $admin,
        )->fresh(['installments', 'items']);

        // Rate 1 paid 10_000; Rate 2 unpaid (Open, 0); freeInst partially paid 4_000 (16_000 unpaid)
        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R82-R1-'.uniqid(), $admin);
        $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
        app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R82-FR-'.uniqid(), $admin, amount: 4_000);

        return [$plan->fresh(), $rates[0]->fresh(), $rates[1]->fresh(), $inv->fresh(['installments', 'items', 'creditNotes'])];
    };

    // Exact R8-2: Rate 2 @ 7% unpaid, full prior cash refund 14_000 -> MUST be 12_000 @ 19% + 2_000 @ 7% (NOT 7_000 + 7_000!)
    [$plan2, $r1_2, , $inv2] = $makeTwoRateCombi(700);
    $orig2 = InvoiceFigures::forInvoice($inv2);
    $free2 = $inv2->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $f1_2 = (int) $free2[0]->id;
    $f2_2 = (int) $free2[1]->id;

    $pre2 = app(IssueCreditNote::class)($inv2->fresh(), 14_000, 'Volle Vorab-Erstattung', $admin, idempotencyKey: 'r82-1', refundAmount: 14_000);
    $pre2ByRate = collect($pre2->tax_lines)->keyBy('rate');
    expect((int) $pre2ByRate[1900]['net'] + (int) $pre2ByRate[1900]['vat'])->toBe(12_000)
        ->and((int) $pre2ByRate[700]['net'] + (int) $pre2ByRate[700]['vat'])->toBe(2_000);

    // Rate 1 settleCreditable is 0 (already refunded); SettlePaymentPlan keeps Rate 1 and auto-credits unpaid Rate 2 @ 7%
    $planData2 = PaymentPlanData::fromModel($plan2->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planData2->installments[0]->settleCreditable)->toBe(0);

    app(SettlePaymentPlan::class)($plan2->fresh(), [$r1_2->public_id => ['action' => 'keep']], $admin);

    // Subsequent 0-€ credits on [Frei 2] and [Frei 1] MUST both succeed (no 422!)
    app(IssueCreditNote::class)($inv2->fresh(), null, 'Frei 2', $admin, idempotencyKey: 'r82-3', itemIds: [$f2_2], refundAmount: 0);
    app(IssueCreditNote::class)($inv2->fresh(), null, 'Frei 1', $admin, idempotencyKey: 'r82-4', itemIds: [$f1_2], refundAmount: 0);

    $final2 = $inv2->fresh(['installments', 'items', 'creditNotes']);
    expect($final2->openAmount())->toBe(0)
        ->and($final2->refundableAmount())->toBe(0)
        ->and($final2->creditedAmount())->toBe($orig2->gross);

    foreach ($orig2->rates as $origLine) {
        $sumNet = (int) $final2->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $final2->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }

    // Exact R8-1b: Rate 2 @ 19% unpaid, prior partial refund 7_000 -> 6_000 @ 19% + 1_000 @ 7%; SettlePaymentPlan default 5_000 -> Rate 2 stays pure 19%, [Frei 1] succeeds
    [$plan1b, $r1_1b, , $inv1b] = $makeTwoRateCombi(1900);
    $orig1b = InvoiceFigures::forInvoice($inv1b);
    $free1b = $inv1b->items->whereNull('payment_installment_id')->sortBy('id')->values();
    $f1_1b = (int) $free1b[0]->id;
    $f2_1b = (int) $free1b[1]->id;

    $pre1b = app(IssueCreditNote::class)($inv1b->fresh(), 7_000, 'Vorab 70', $admin, idempotencyKey: 'r81b-1', refundAmount: 7_000);
    $pre1bByRate = collect($pre1b->tax_lines)->keyBy('rate');
    expect((int) $pre1bByRate[1900]['net'] + (int) $pre1bByRate[1900]['vat'])->toBe(6_000)
        ->and((int) $pre1bByRate[700]['net'] + (int) $pre1bByRate[700]['vat'])->toBe(1_000);

    $planData1b = PaymentPlanData::fromModel($plan1b->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planData1b->installments[0]->settleCreditable)->toBe(5_000);

    app(SettlePaymentPlan::class)($plan1b->fresh(), [$r1_1b->public_id => ['action' => 'credit', 'amount' => $planData1b->installments[0]->settleCreditable]], $admin);

    // Rate 2's automatic 0-€ credit note MUST carry pure 19% VAT (no 7% stolen from Frei 1)
    $rate2Note1b = $inv1b->fresh(['creditNotes'])->creditNotes->sortBy('id')->last();
    expect(collect($rate2Note1b->tax_lines)->pluck('rate')->all())->toBe([1900]);

    app(IssueCreditNote::class)($inv1b->fresh(), null, 'Frei 1', $admin, idempotencyKey: 'r81b-3', itemIds: [$f1_1b], refundAmount: 0);
    app(IssueCreditNote::class)($inv1b->fresh(), null, 'Frei 2', $admin, idempotencyKey: 'r81b-4', itemIds: [$f2_1b], refundAmount: 0);
    app(IssueCreditNote::class)($inv1b->fresh(), 2_000, 'Rest Cash', $admin, idempotencyKey: 'r81b-5', refundAmount: 2_000);

    $final1b = $inv1b->fresh(['installments', 'items', 'creditNotes']);
    expect($final1b->openAmount())->toBe(0)
        ->and($final1b->refundableAmount())->toBe(0)
        ->and($final1b->creditedAmount())->toBe($orig1b->gross);

    foreach ($orig1b->rates as $origLine) {
        $sumNet = (int) $final1b->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['net'] ?? 0);
        $sumVat = (int) $final1b->creditNotes->sum(fn (CreditNote $n) => collect($n->tax_lines)->firstWhere('rate', $origLine['rate'])['vat'] ?? 0);
        expect($sumNet)->toBe($origLine['net'])
            ->and($sumVat)->toBe($origLine['vat']);
    }
});

it('ST-36c (Matrix): preserves VAT<=invoice, net+vat==amount, refund<=paid, boundary 422, and zero false 422 across rate states, VAT mixes, amounts, and orders', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $assertInvariants = function (Invoice $invoice): void {
        $fresh = $invoice->fresh(['installments.plan', 'items', 'creditNotes']);
        $orig = InvoiceFigures::forInvoice($fresh);
        $ledger = InvoiceFigures::allocateCreditLedger($fresh);
        $origByRate = collect($orig->rates)->keyBy('rate');
        $cumByRate = [];

        foreach ($fresh->creditNotes as $note) {
            $key = 'id:'.$note->id;
            $sumTax = 0;

            foreach ($note->tax_lines ?? [] as $line) {
                $r = (int) $line['rate'];
                $sumTax += (int) $line['net'] + (int) $line['vat'];
                $cumByRate[$r] ??= ['net' => 0, 'vat' => 0];
                $cumByRate[$r]['net'] += (int) $line['net'];
                $cumByRate[$r]['vat'] += (int) $line['vat'];
            }

            expect($sumTax)->toBe((int) $note->amount);

            foreach ($ledger['noteInstallmentRefunds'][$key] ?? [] as $instId => $r) {
                expect($r)->toBeLessThanOrEqual($ledger['noteInstallmentCredits'][$key][$instId] ?? 0);
            }
        }

        // Cumulative VAT & net per rate never exceed invoice
        foreach ($cumByRate as $r => $totals) {
            expect($totals['net'])->toBeLessThanOrEqual((int) ($origByRate[$r]['net'] ?? 0))
                ->and($totals['vat'])->toBeLessThanOrEqual((int) ($origByRate[$r]['vat'] ?? 0));
        }

        // Per-installment remaining paid >= 0 and total refunded <= total paid
        foreach ($ledger['remainingInstallmentPaid'] as $remPaid) {
            expect($remPaid)->toBeGreaterThanOrEqual(0);
        }
        expect($fresh->refundedAmount())->toBeLessThanOrEqual($fresh->paidAmount());
    };

    $cases = [
        // [label, quoteMixed, rate1Paid, hasRate2Open, rate2Vat, freePaid, preRefund, settleMode]
        ['single_vat_open_r2_pre', false, 10_000, true, 1900, 4_000, 7_000, 'max'],
        ['mixed_r1_open_r2_7_pre', false, 10_000, true, 700, 4_000, 7_000, 'max'],
        ['mixed_r1_open_r2_7_einbehalt', false, 10_000, true, 700, 4_000, 7_000, 'partial'],
        ['mixed_quote_open_r2_19_pre', true, 10_000, true, 1900, 4_000, 7_000, 'max'],
        ['mixed_partial_r1_open_r2_settle_first', false, 6_000, true, 700, 4_000, 0, 'partial'],
        ['mixed_partial_r1_open_r2_max', false, 6_000, true, 700, 4_000, 0, 'max'],
        ['mixed_full_r1_no_free_paid_open_r2', false, 10_000, true, 700, 0, 6_000, 'max'],
    ];

    foreach ($cases as [$label, $quoteMixed, $rate1Paid, $hasRate2Open, $rate2Vat, $freePaid, $preRefund, $settleMode]) {
        $contact = Contact::factory()->create(['name' => "M {$label}", 'email' => "m.{$label}.".uniqid().'@example.test']);
        $project = ClientCase::factory()->create(['portal_visible' => true]);
        $project->attachContact($contact, CaseContactRole::Primary);

        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => "AN-M-{$label}-".uniqid(),
            'status' => QuoteStatus::Draft,
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        if ($quoteMixed) {
            $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 12_605, 'vat_rate' => 1900, 'sort_order' => 0]);
            $quote->items()->create(['title' => 'Album 7%', 'quantity' => 1, 'unit_price' => 14_019, 'vat_rate' => 700, 'sort_order' => 1]);
        } else {
            $quote->items()->create(['title' => 'Foto 19%', 'quantity' => 1, 'unit_price' => 25_210, 'vat_rate' => 1900, 'sort_order' => 0]);
        }
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $plan = app(CreatePaymentPlan::class)($project, 30_000, [
            today()->subDays(10)->toDateString(),
            today()->addDays(10)->toDateString(),
            today()->addDays(20)->toDateString(),
        ]);
        $rates = $plan->installments()->orderBy('sort_order')->get()->values();
        $rates[0]->update(['amount' => 10_000]);
        $rates[1]->update(['amount' => 10_000]);
        $rates[2]->update(['amount' => 10_000]);

        $positions = [['title' => 'Rate 1', 'installment' => $rates[0]]];
        if ($hasRate2Open) {
            $positions[] = ['title' => 'Rate 2', 'installment' => $rates[1], 'vat_rate' => $rate2Vat];
        }
        $isSingleVat = $label === 'single_vat_open_r2_pre';
        $positions[] = ['title' => 'Frei 1', 'quantity' => 1, 'unit_price' => $isSingleVat ? 8_403 : 9_346, 'vat_rate' => $isSingleVat ? 1900 : 700];
        $positions[] = ['title' => 'Frei 2', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900];

        $inv = app(IssueInvoice::class)->positions($contact, $project, $positions, today()->addDays(10)->toDateString(), [], $admin)->fresh(['installments', 'items']);
        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), "M1-{$label}", $admin, amount: $rate1Paid);
        if ($freePaid > 0) {
            $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
            app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), "MF-{$label}", $admin, amount: $freePaid);
        }

        if ($preRefund > 0) {
            app(IssueCreditNote::class)($inv->fresh(), $preRefund, 'Vorab', $admin, idempotencyKey: "m-pre-{$label}", refundAmount: $preRefund);
            $assertInvariants($inv);
        }

        $planData = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
        $maxCap = $planData->installments[0]->settleCreditable;
        expect($maxCap)->toBeGreaterThan(0);

        // Boundary check: maxCap + 1 MUST fail 422 before creating any document
        $countBefore = $inv->fresh(['creditNotes'])->creditNotes->count();
        expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'credit', 'amount' => $maxCap + 1]], $admin))
            ->toThrow(ValidationException::class);
        expect($inv->fresh(['creditNotes'])->creditNotes)->toHaveCount($countBefore);

        $chosen = $settleMode === 'partial' ? (int) floor($maxCap / 2) : $maxCap;
        app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'credit', 'amount' => $chosen]], $admin);
        $assertInvariants($inv);

        // Credit all remaining unpaid free items individually (no 422!)
        $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();
        foreach ($freeItems as $idx => $fItem) {
            if ($inv->fresh(['installments', 'creditNotes'])->openFreeUnpaidAmount() > 0) {
                app(IssueCreditNote::class)($inv->fresh(), null, "Frei {$idx}", $admin, idempotencyKey: "m-f-{$label}-{$idx}", itemIds: [(int) $fItem->id], refundAmount: 0);
                $assertInvariants($inv);
            }
        }

        expect($inv->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0);

        // Refund all remaining refundable cash (Einbehalt + free paid) -> closes to 0 with exact invoice VAT
        $remRefund = $inv->fresh(['installments', 'creditNotes'])->refundableAmount();
        if ($remRefund > 0) {
            app(IssueCreditNote::class)($inv->fresh(), $remRefund, 'Rest Cash', $admin, idempotencyKey: "m-end-{$label}", refundAmount: $remRefund);
            $assertInvariants($inv);
        }

        $final = $inv->fresh(['installments', 'items', 'creditNotes']);
        $orig = InvoiceFigures::forInvoice($final);
        expect($final->openAmount())->toBe(0)
            ->and($final->refundableAmount())->toBe(0)
            ->and($final->creditedAmount())->toBe($orig->gross);
    }
});
