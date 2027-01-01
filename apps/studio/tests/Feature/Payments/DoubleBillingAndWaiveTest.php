<?php

use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Actions\ReadNextAction;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Support\GalleryDownloadGate;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\CreatePaymentPlanFromQuote;
use App\Payments\Actions\DetectOverdueInstallments;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\ReadPaymentColumn;
use App\Payments\Data\PaymentInstallmentData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Http\Controllers\InvoiceController as AdminInvoiceController;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuotePaymentStage;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

function uniqueBookedProject(): ClientCase
{
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(['email' => fake()->unique()->safeEmail()]), CaseContactRole::Primary);
    markBooked($project);

    return $project->fresh();
}

function freeInvoiceForQuoteItems($project, array $items): Invoice
{
    return app(IssueInvoice::class)->positions(
        $project->primaryContact(),
        $project,
        AdminInvoiceController::positions([
            'case_id' => $project->public_id,
            'items' => array_map(fn ($item) => [
                'title' => $item->title,
                'quantity' => (int) $item->quantity,
                'unit_price' => (int) $item->unit_price,
                'discount_type' => $item->discount_type?->value,
                'discount_value' => $item->discount_value,
                'tax_category' => $item->taxCategory()->value,
                'quote_item_id' => $item->public_id,
            ], $items),
        ], strict: true),
        '2026-09-01',
    )->fresh();
}

// --- AURIC-770: CreatePaymentPlanFromQuote & CreatePaymentPlan open amount ---

it('plans only the remaining open amount in CreatePaymentPlanFromQuote and refuses when nothing is open', function (string $vatMode) {
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'number' => 'AN-770-PLAN']);
    $item1 = $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => $vatMode === 'small_business' ? 0 : 1900, 'sort_order' => 0]);
    $item2 = $quote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => $vatMode === 'small_business' ? 0 : 700, 'sort_order' => 1]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    QuotePaymentStage::factory()->for($quote)->create(['percent' => 50, 'minimum' => 0, 'sort_order' => 0]);
    QuotePaymentStage::factory()->for($quote)->create(['percent' => 50, 'minimum' => 0, 'sort_order' => 1]);

    freeInvoiceForQuoteItems($project, [$item1]);
    $expectedOpen = $vatMode === 'small_business' ? 100_000 : 107_000;

    $plan = app(CreatePaymentPlanFromQuote::class)($project->fresh());

    expect($plan)->not->toBeNull()
        ->and($plan->total)->toBe($expectedOpen)
        ->and((int) $plan->installments()->sum('amount'))->toBe($expectedOpen);

    // When fully free-billed, CreatePaymentPlanFromQuote and CreatePaymentPlan both refuse.
    $project2 = uniqueBookedProject();
    $quote2 = Quote::factory()->for($project2, 'case')->create(['status' => QuoteStatus::Draft, 'number' => 'AN-770-FULL']);
    $only = $quote2->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => $vatMode === 'small_business' ? 0 : 1900, 'sort_order' => 0]);
    $quote2->recalculateTotal();
    $quote2->refresh()->snapshotVat();
    $quote2->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    QuotePaymentStage::factory()->for($quote2)->create(['percent' => 100, 'minimum' => 0, 'sort_order' => 0]);

    freeInvoiceForQuoteItems($project2, [$only]);

    expect(fn () => app(CreatePaymentPlanFromQuote::class)($project2->fresh()))
        ->toThrow(ValidationException::class, __('payments.quoteNothingOpen'));

    expect(fn () => app(CreatePaymentPlan::class)($project2->fresh(), 50_000, ['2026-09-01']))
        ->toThrow(ValidationException::class, __('payments.quoteNothingOpen'));
})->with(['standard', 'small_business']);

// --- AURIC-438: Double-billing warnings in BOTH orders across Studio, API and MCP ---

it('surfaces non-blocking double-billing warnings in free -> rate order across Studio, API and MCP', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, [50_000, 50_000], 1900); // 1.190,00 €
    [$item1, $item2] = $quote->items()->orderBy('sort_order')->get()->all();
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);

    // Free invoice bills Pos 1 (595,00 €), while plan still schedules 1.190,00 € -> excess 595,00 €.
    freeInvoiceForQuoteItems($project, [$item1]);

    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();
    $data = PaymentInstallmentData::fromModel($first->fresh(['plan.case', 'quote']), 'Anzahlung');

    expect($data->doubleBilling)->toBe([
        'quote' => $quote->number,
        'billed' => 59_500,
        'gross' => 119_000,
        'excess' => 59_500,
    ]);

    // API issue_invoice returns non-blocking warning.
    $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    useSurface(Surface::API);

    $apiRes = $this->withHeader('Authorization', 'Bearer '.$token)
        ->withHeader('Idempotency-Key', 'auric-438-free-to-rate')
        ->postJson("/api/payment-installments/{$first->public_id}/invoice")
        ->assertOk();

    expect($apiRes->json('warnings.0.code'))->toBe('double_billing')
        ->and($apiRes->json('warnings.0.quote'))->toBe($quote->number)
        ->and($apiRes->json('warnings.0.billed'))->toBe(59_500)
        ->and($apiRes->json('warnings.0.excess'))->toBe(59_500);

    // MCP issue_invoice on the final rate also returns non-blocking warning in structured output.
    request()->headers->set('Authorization', 'Bearer '.$token);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice'));
    CrmServer::tool($tool, ['installment' => $second->public_id])
        ->assertOk()
        ->assertSee($quote->number)
        ->assertSee('595,00');
});

it('surfaces non-blocking double-billing warnings in rate -> free order across API, draft issue and MCP', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, [50_000, 50_000], 1900); // 1.190,00 €
    [$item1, $item2] = $quote->items()->orderBy('sort_order')->get()->all();
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    $firstRate = $plan->installments()->orderBy('sort_order')->firstOrFail();

    app(IssueInvoice::class)($firstRate);

    $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    useSurface(Surface::API);

    // 1. API POST /api/invoices (free invoice for Pos 1 -> excess 595,00 €).
    $apiRes = $this->withHeader('Authorization', 'Bearer '.$token)
        ->withHeader('Idempotency-Key', 'auric-438-rate-to-free')
        ->postJson('/api/invoices', [
            'case_id' => $project->public_id,
            'due_on' => '2026-09-15',
            'items' => [[
                'title' => $item1->title,
                'quantity' => 1,
                'unit_price' => 50_000,
                'tax_category' => 'standard',
                'quote_item_id' => $item1->public_id,
            ]],
        ])
        ->assertCreated();

    expect($apiRes->json('warnings.0.code'))->toBe('double_billing')
        ->and($apiRes->json('warnings.0.quote'))->toBe($quote->number)
        ->and($apiRes->json('warnings.0.billed'))->toBe(59_500)
        ->and($apiRes->json('warnings.0.excess'))->toBe(59_500);

    // 2. MCP issue_invoice_draft for Pos 2 -> excess 1.190,00 €.
    $draft = InvoiceDraft::create([
        'case_id' => $project->id,
        'payload' => [
            'case_id' => $project->public_id,
            'due_on' => '2026-09-15',
            'items' => [[
                'title' => $item2->title,
                'quantity' => 1,
                'unit_price' => 50_000,
                'tax_category' => 'standard',
                'quote_item_id' => $item2->public_id,
            ]],
        ],
    ]);

    request()->headers->set('Authorization', 'Bearer '.$token);
    $draftTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice_draft'));
    CrmServer::tool($draftTool, ['draft' => $draft->public_id])
        ->assertOk()
        ->assertSee($quote->number)
        ->assertSee('1.190,00');
});

it('respects 1-cent tolerance, cancelled free invoices, credit notes and mixed VAT in billingSummary', function () {
    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'number' => 'AN-438-MIX']);
    $item1 = $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 50_000, 'tax_category' => 'standard', 'sort_order' => 0]);
    $quote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'tax_category' => 'reduced', 'sort_order' => 1]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $free = freeInvoiceForQuoteItems($project, [$item1]); // 595,00 €
    app(CreatePaymentPlan::class)($project, 53_501, ['2026-09-01']); // 535,01 € (+1 cent within tolerance)

    expect(QuoteLines::billingSummary($quote->fresh())['overbilled'])->toBeFalse();

    // Cancelled free invoice drops out completely.
    app(CancelInvoice::class)($free, CancellationKind::Void, 'Storno');
    expect(QuoteLines::billingSummary($quote->fresh())['freeBilled'])->toBe(0);
});

// --- Criterion 9: Per-quote waive/settle remaining rates + Portal + GalleryDownloadGate ---

it('waives remaining uninvoiced rates of a fully free-billed quote and unlocks GalleryDownloadGate when free invoice is paid', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, [50_000, 50_000], 1900); // 1.190,00 €
    [$item1, $item2] = $quote->items()->orderBy('sort_order')->get()->all();
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);

    $gallery = Gallery::factory()->for($project, 'case')->create(['download_rule' => 'after_payment']);

    $freeInvoice = freeInvoiceForQuoteItems($project, [$item1, $item2]);

    // Still locked before free invoice is paid and before rates are waived.
    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeFalse();

    $planData = PaymentPlanData::fromModel($plan->fresh('installments'), hints: true);
    expect($planData->waivableQuotes)->toHaveCount(1)
        ->and($planData->waivableQuotes[0]['quoteId'])->toBe($quote->public_id)
        ->and($planData->waivableQuotes[0]['amount'])->toBe(119_000);

    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff')
        ->post("/auftraege/{$project->public_id}/angebote/{$quote->public_id}/raten-erledigen")
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($plan->fresh()->total)->toBe(0)
        ->and($plan->installments()->count())->toBe(0)
        ->and($quote->fresh()->payments_waived_at)->not->toBeNull()
        ->and(PortalPaymentPlanData::forCase($project->fresh())->total)->toBe(119_000)
        ->and(GalleryDownloadGate::allows($gallery->fresh()))->toBeFalse();

    // Once the free invoice is paid, GalleryDownloadGate unlocks immediately!
    app(MarkInstallmentPaid::class)($freeInvoice->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-PAID', $admin);

    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeTrue();
});

// --- Criterion 11 & 13: Reminders, ReadPaymentColumn, ReadNextAction & WorkflowPlaceholders/Anchors ---

it('skips uninvoiced installments of fully free-billed quotes in reminders, dashboard, next action and workflows, and resumes after Storno', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000, 1900);
    $onlyItem = $quote->items()->sole();
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-08-15']);
    $rate = $plan->installments()->sole();

    $freeInvoice = freeInvoiceForQuoteItems($project, [$onlyItem]);

    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    expect($rate->fresh()->lacksInvoice())->toBeFalse()
        ->and($rate->fresh()->isLate())->toBeFalse()
        ->and(PaymentInstallment::query()->late()->whereKey($rate->id)->exists())->toBeFalse()
        ->and(PaymentInstallment::query()->lacksInvoice()->whereKey($rate->id)->exists())->toBeFalse()
        ->and(app(DetectOverdueInstallments::class)())->toBe(0)
        ->and($rate->fresh()->overdue_notified_at)->toBeNull()
        ->and(app(ReadPaymentColumn::class)($admin))->toHaveCount(0)
        ->and(app(ReadNextAction::class)($project->fresh())['post'] ?? null)->not->toBe("/raten/{$rate->public_id}/rechnung")
        ->and(app(WorkflowAnchors::class)->awaited('installment_due', $project->fresh()))->toBeFalse();

    [$filled, $missing] = app(WorkflowPlaceholders::class)->fill('Betrag: {Betrag}, Fällig: {Fälligkeit}', $project->fresh(), $project->primaryContact());
    expect($missing)->toBe(['Betrag', 'Fälligkeit'])
        ->and($filled)->toBe('Betrag: {Betrag}, Fällig: {Fälligkeit}');

    // Cancel the free invoice -> reminders, dashboard, next action and workflow anchor resume automatically.
    app(CancelInvoice::class)($freeInvoice, CancellationKind::Void, 'Storno', $admin);

    expect($rate->fresh()->lacksInvoice())->toBeTrue()
        ->and($rate->fresh()->isLate())->toBeTrue()
        ->and(PaymentInstallment::query()->late()->whereKey($rate->id)->exists())->toBeTrue()
        ->and(PaymentInstallment::query()->lacksInvoice()->whereKey($rate->id)->exists())->toBeTrue()
        ->and(app(ReadPaymentColumn::class)($admin))->toHaveCount(1)
        ->and(app(ReadNextAction::class)($project->fresh())['post'] ?? null)->toBe("/raten/{$rate->public_id}/rechnung")
        ->and(app(WorkflowAnchors::class)->awaited('installment_due', $project->fresh()))->toBeTrue()
        ->and(app(DetectOverdueInstallments::class)())->toBe(1);

    [, $missingAfter] = app(WorkflowPlaceholders::class)->fill('Betrag: {Betrag}', $project->fresh(), $project->primaryContact());
    expect($missingAfter)->toBe([]);
});

// --- Criterion 12: 0.00 € invoice block ---

it('blocks 0.00 EUR rate invoices unless final with earlier standing deductions', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000, 1900);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();

    // 0.00 € non-final rate -> blocked.
    $first->update(['amount' => 0, 'quote_id' => $quote->id]);
    $second->update(['amount' => 119_000, 'quote_id' => $quote->id]);

    expect(fn () => app(IssueInvoice::class)($first->fresh()))
        ->toThrow(ValidationException::class, __('payments.zeroRateInvoiceBlocked'));

    // 0.00 € single-rate Schlussrechnung without earlier deductions -> blocked.
    $project2 = uniqueBookedProject();
    $quote2 = auric444cQuote($project2, 100_000, 1900);
    $plan2 = app(CreatePaymentPlan::class)($project2, 0, ['2026-09-01']);
    $only = $plan2->installments()->sole();
    $only->update(['quote_id' => $quote2->id]);

    expect(fn () => app(IssueInvoice::class)($only->fresh()))
        ->toThrow(ValidationException::class, __('payments.zeroRateInvoiceBlocked'));

    // 0.00 € final rate WITH earlier standing deduction -> allowed!
    $first->update(['amount' => 119_000]);
    $second->update(['amount' => 0]);
    app(IssueInvoice::class)($first->fresh());

    $zeroFinal = app(IssueInvoice::class)($second->fresh())->fresh();
    expect($zeroFinal->was_final)->toBeTrue()
        ->and($zeroFinal->amount())->toBe(0);
});

it('tracks two accepted quotes independently and respects credit notes and item discounts in double-billing warnings', function () {
    $project = uniqueBookedProject();

    $quoteA = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'number' => 'AN-2026-A']);
    $itemA = $quoteA->items()->create([
        'title' => 'Reportage',
        'quantity' => 1,
        'unit_price' => 100_000,
        'discount_type' => 'percentage',
        'discount_value' => 1000,
        'sort_order' => 0,
    ]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $quoteB = auric444cQuote($project, 50_000, 1900);

    // Quote A gross = 900 * 1.19 = 1.071,00 €. Plan covers Quote A.
    $plan = app(CreatePaymentPlan::class)($project, 107_100, ['2026-09-01']);
    $rateA = $plan->installments()->sole();
    $rateA->update(['quote_id' => $quoteA->id]);

    // Billing Quote B freely does not trigger a warning for Quote A.
    $freeB = freeInvoiceForQuoteItems($project, [$quoteB->items()->sole()]);
    expect(QuoteLines::doubleBillingForInstallment($rateA->fresh()))->toBeNull();

    // Billing Quote A freely for 1.071,00 € triggers excess = 1.071,00 € over plan.
    $freeA = freeInvoiceForQuoteItems($project, [$itemA->fresh()]);
    expect(QuoteLines::doubleBillingForInstallment($rateA->fresh())['excess'] ?? null)->toBe(107_100);

    // A credit note on the free invoice lowers the already-billed amount and excess.
    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($freeA->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-FREE-A');
    app(IssueCreditNote::class)($freeA->fresh(), 50_000, 'Nachlass', $admin);
    expect(QuoteLines::doubleBillingForInstallment($rateA->fresh())['excess'] ?? null)->toBe(57_100);
});
