<?php

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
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
function track5PaymentPlan(array $amounts = [35_700, 47_600], string $vatMode = 'standard'): array
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    $project = bookedContactProject();
    $quote = auric444cQuote($project, $vatMode === 'small_business' ? array_sum($amounts) : (int) round(array_sum($amounts) / 1.19), $vatMode === 'small_business' ? 0 : 1900);
    $plan = app(CreatePaymentPlan::class)($project, array_sum($amounts), array_fill(0, count($amounts), '2026-09-01'));

    foreach ($plan->installments()->get() as $index => $row) {
        $row->update(['amount' => $amounts[$index], 'quote_id' => $quote->id]);
    }

    return [$project->fresh(), $plan->fresh('installments')];
}

// --- AURIC-792: stale second tab & overpayment protection --------------------

it('rejects a stale second tab booking in Studio, API and MCP after partial or full payment', function (string $channel, int $tab1Amount) {
    [$project, $plan] = track5PaymentPlan([50_000, 50_000]);
    $rate = $plan->installments->first();
    $invoice = app(IssueInvoice::class)($rate->fresh())->fresh();

    // Tab 1 records a partial or full payment after Tab 2 opened the dialog with expected_remaining = 50_000.
    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, '2026-08-19', 'TAB-1', amount: $tab1Amount);
    $openAfterTab1 = 50_000 - $tab1Amount;
    $expectedMessage = __('payments.paymentChangedWithOpen', ['open' => DocumentMergeData::money($openAfterTab1)]);

    if ($channel === 'studio') {
        $this->actingAs(staffMember(StaffRole::Admin), 'staff')
            ->from("/rechnungen/{$invoice->public_id}")
            ->post("/raten/{$rate->public_id}/bezahlt", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'amount' => 50_000,
                'expected_remaining' => 50_000,
            ])
            ->assertRedirect("/rechnungen/{$invoice->public_id}")
            ->assertSessionHasErrors(['amount' => $expectedMessage]);
    } elseif ($channel === 'api') {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "auric-792-api-{$tab1Amount}")
            ->postJson("/api/payment-installments/{$rate->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'expected_remaining' => 50_000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => $expectedMessage]);
    } else {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));

        CrmServer::tool($tool, [
            'installment' => $rate->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'expected_remaining' => 50_000,
        ])->assertHasErrors()->assertSee(DocumentMergeData::money($openAfterTab1));
    }

    $fresh = $rate->fresh();
    expect((int) $fresh->paid_amount)->toBe($tab1Amount)
        ->and($fresh->remaining())->toBe($openAfterTab1)
        ->and($fresh->payment_reference)->toBe('TAB-1')
        ->and(PortalPaymentPlanData::forCase($project->fresh())->paidTotal)->toBe($tab1Amount);
})->with(['studio', 'api', 'mcp'])->with(['partial in tab 1' => 20_000, 'full in tab 1' => 50_000]);

it('rejects manual overpayment above remaining even without expected_remaining, and guards concurrent booking under lock', function () {
    [, $plan] = track5PaymentPlan([50_000, 50_000]);
    $rate = $plan->installments->first();
    $invoice = app(IssueInvoice::class)($rate->fresh())->fresh();
    $admin = staffMember(StaffRole::Admin);

    // Direct overpayment without expected_remaining.
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}")
        ->post("/raten/{$rate->public_id}/bezahlt", [
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 60_000,
        ])
        ->assertSessionHasErrors(['amount' => __('payments.amountExceedsRemaining', ['open' => DocumentMergeData::money(50_000)])]);

    expect((int) $rate->fresh()->paid_amount)->toBe(0);

    // Concurrent Tab 1 booking commits between route-model load and lockForUpdate.
    $raced = false;
    Event::listen('eloquent.retrieved: '.PaymentInstallment::class, function (PaymentInstallment $loaded) use ($rate, &$raced) {
        if ($raced || $loaded->id !== $rate->id) {
            return;
        }
        $raced = true;
        app(MarkInstallmentPaid::class)(PaymentInstallment::findOrFail($rate->id), SettledVia::Transfer, '2026-08-19', 'RACE-1', amount: 20_000);
    });

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}")
        ->post("/raten/{$rate->public_id}/bezahlt", [
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 50_000,
            'expected_remaining' => 50_000,
        ])
        ->assertSessionHasErrors(['amount' => __('payments.paymentChangedWithOpen', ['open' => DocumentMergeData::money(30_000)])]);

    expect($raced)->toBeTrue()
        ->and((int) $rate->fresh()->paid_amount)->toBe(20_000)
        ->and($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Partial);
});

it('keeps Studio, Portal and PDF consistent after stale second tab rejection across Schlussrechnung, Storno, Teilzahlung, §19/USt and two quotes', function (string $vatMode) {
    [$project, $plan] = track5PaymentPlan([35_700, 47_600], $vatMode);
    $secondQuote = auric444cQuote($project, $vatMode === 'small_business' ? 53_500 : 50_000, $vatMode === 'small_business' ? 0 : 700);
    $plan->update(['total' => 136_800]);
    $third = $plan->installments()->create([
        'amount' => 53_500,
        'due_on' => '2026-09-01',
        'sort_order' => 2,
        'quote_id' => $secondQuote->id,
    ]);
    $plan = $plan->fresh('installments');
    [$deposit, $final] = $plan->installments->all();

    $invDeposit = app(IssueInvoice::class)($deposit->fresh())->fresh();
    $invFinal = app(IssueInvoice::class)($final->fresh())->fresh(); // Schlussrechnung
    $invThird = app(IssueInvoice::class)($third->fresh())->fresh();

    // Deposit paid in full; Schlussrechnung partially paid in Tab 1; third rate voided (Storno).
    app(MarkInstallmentPaid::class)($deposit->fresh(), SettledVia::Transfer, '2026-08-18', 'DEP-1');
    app(MarkInstallmentPaid::class)($final->fresh(), SettledVia::Transfer, '2026-08-19', 'PART-1', amount: 17_600);
    app(CancelInvoice::class)($invThird->fresh(), CancellationKind::Void, 'Entfällt');

    $admin = staffMember(StaffRole::Admin);

    // Stale Tab 2 tries to book full Schlussrechnung and cancelled rate.
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invFinal->public_id}")
        ->post("/raten/{$final->public_id}/bezahlt", [
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 47_600,
            'expected_remaining' => 47_600,
        ])
        ->assertSessionHasErrors(['amount' => __('payments.paymentChangedWithOpen', ['open' => DocumentMergeData::money(30_000)])]);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invThird->public_id}")
        ->post("/raten/{$third->public_id}/bezahlt", [
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 53_500,
            'expected_remaining' => 53_500,
        ])
        ->assertSessionHasErrors(['installment' => __('payments.cancelledNotPayable')]);

    $studio = PaymentPlanData::fromModel($plan->fresh('installments'));
    $portal = PortalPaymentPlanData::forCase($project->fresh());
    $finalRow = InvoiceRowData::fromModel($invFinal->fresh(['installments', 'creditNotes', 'views']));
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($invFinal->fresh(['items.installment', 'installments', 'contact', 'case']));

    expect($invFinal->was_final)->toBeTrue()
        ->and($studio->total)->toBe(83_300)
        ->and($studio->openTotal)->toBe(30_000)
        ->and($portal->total)->toBe(83_300)
        ->and($portal->paidTotal)->toBe(53_300)
        ->and($portal->openTotal)->toBe(30_000)
        ->and($finalRow->status)->toBe('partial')
        ->and($finalRow->paidAmount)->toBe(17_600)
        ->and($finalRow->openAmount)->toBe(30_000)
        ->and($pdfHtml)->toContain($invFinal->number)
        ->and($pdfHtml)->toContain('476,00');
})->with(['standard', 'small_business']);

// --- AURIC-802: API & MCP record_payment exact amount validation -------------

it('rejects mismatched amount in API and MCP record_payment while accepting matching or omitted amount', function (string $channel, string $vatMode) {
    [$project, $plan] = track5PaymentPlan([35_700, 47_600], $vatMode);
    $secondQuote = auric444cQuote($project, $vatMode === 'small_business' ? 53_500 : 50_000, $vatMode === 'small_business' ? 0 : 700);
    $plan->update(['total' => 136_800]);
    $third = $plan->installments()->create([
        'amount' => 53_500,
        'due_on' => '2026-09-01',
        'sort_order' => 2,
        'quote_id' => $secondQuote->id,
    ]);
    $plan = $plan->fresh('installments');
    [$deposit, $final] = $plan->installments->all();

    $invDeposit = app(IssueInvoice::class)($deposit->fresh())->fresh();
    $invFinal = app(IssueInvoice::class)($final->fresh())->fresh(); // Schlussrechnung (476,00 EUR)
    $invThird = app(IssueInvoice::class)($third->fresh())->fresh();
    app(CancelInvoice::class)($invThird->fresh(), CancellationKind::Void, 'Storno');

    $pdfBefore = app(RenderInvoicePdf::class)->forInvoice($invFinal->fresh(['items.installment', 'installments', 'contact', 'case']));

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));

    // 1. Mismatched amount (100,00 EUR on 476,00 EUR Schlussrechnung) -> 422 / error.
    $expectedMsg = __('payments.amountMismatch', ['expected' => DocumentMergeData::money(47_600)]);
    if ($channel === 'api') {
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "auric-802-mismatch-{$vatMode}")
            ->postJson("/api/payment-installments/{$final->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'amount' => 10_000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => $expectedMsg]);
    } else {
        CrmServer::tool($tool, [
            'installment' => $final->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 10_000,
        ])->assertHasErrors()->assertSee(DocumentMergeData::money(47_600));
    }

    // Studio, Portal and PDF remain completely unchanged after rejection.
    expect($final->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $final->fresh()->paid_amount)->toBe(0)
        ->and(PortalPaymentPlanData::forCase($project->fresh())->paidTotal)->toBe(0)
        ->and(app(RenderInvoicePdf::class)->forInvoice($invFinal->fresh(['items.installment', 'installments', 'contact', 'case'])))->toBe($pdfBefore);

    // 2. Storno invoice rejected.
    if ($channel === 'api') {
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "auric-802-storno-{$vatMode}")
            ->postJson("/api/payment-installments/{$third->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'amount' => 53_500,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('installment');
    } else {
        CrmServer::tool($tool, [
            'installment' => $third->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 53_500,
        ])->assertHasErrors();
    }

    // 3. Already partially paid installment (100,00 EUR paid -> 376,00 EUR open):
    // mismatched amount (100,00 or 476,00) rejected; matching remaining (376,00) succeeds.
    app(MarkInstallmentPaid::class)($final->fresh(), SettledVia::Transfer, '2026-08-19', 'PART', amount: 10_000);

    if ($channel === 'api') {
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "auric-802-partial-bad-{$vatMode}")
            ->postJson("/api/payment-installments/{$final->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'amount' => 47_600,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => __('payments.amountMismatch', ['expected' => DocumentMergeData::money(37_600)])]);

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "auric-802-partial-ok-{$vatMode}")
            ->postJson("/api/payment-installments/{$final->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'amount' => 37_600,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.paidAmount', 47_600);
    } else {
        CrmServer::tool($tool, [
            'installment' => $final->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 47_600,
        ])->assertHasErrors()->assertSee(DocumentMergeData::money(37_600));

        CrmServer::tool($tool, [
            'installment' => $final->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 37_600,
        ])->assertOk()->assertSee('"paidAmount":47600');
    }

    // 4. Omitted amount succeeds on deposit, and repeated omitted call is idempotent; mismatched amount on already-paid fails.
    if ($channel === 'api') {
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "auric-802-omit-{$vatMode}")
            ->postJson("/api/payment-installments/{$deposit->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
            ])
            ->assertOk()
            ->assertJsonPath('data.paidAmount', 35_700);

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "auric-802-paid-mismatch-{$vatMode}")
            ->postJson("/api/payment-installments/{$deposit->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'amount' => 10_000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => __('payments.amountMismatch', ['expected' => DocumentMergeData::money(0)])]);
    } else {
        CrmServer::tool($tool, [
            'installment' => $deposit->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
        ])->assertOk()->assertSee('"paidAmount":35700');

        CrmServer::tool($tool, [
            'installment' => $deposit->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'amount' => 10_000,
        ])->assertHasErrors()->assertSee(DocumentMergeData::money(0));
    }

    expect($deposit->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($final->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and(PortalPaymentPlanData::forCase($project->fresh())->paidTotal)->toBe(83_300);
})->with(['api', 'mcp'])->with(['standard', 'small_business']);
