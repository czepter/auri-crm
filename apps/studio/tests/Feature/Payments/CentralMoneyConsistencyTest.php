<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadSource;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\ProjectType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Reporting\Support\BookingFunnel;
use App\Reporting\Support\CashFlowForecast;
use App\Reporting\Support\RevenueReport;
use App\Settings\Actions\UpdateStudioSetting;
use App\Staff\Screens\ReadStartOfDay;
use App\Support\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake([RenderInvoiceJob::class, RenderCreditNoteJob::class]);
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** @return array{0: ClientCase, 1: Contact, 2: Quote} */
function bookedProjectWithQuote(int $net19 = 42_017, ?ProjectType $type = ProjectType::Wedding): array
{
    $contact = Contact::factory()->create([
        'name' => 'Geld Kunde',
        'email' => 'geld.'.uniqid().'@example.test',
    ]);
    $project = ClientCase::factory()->create(['type' => $type, 'portal_visible' => true]);
    markBooked($project, ['booked_at' => now()->subDays(5)]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-3C-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $quote->items()->create([
        'title' => 'Fotografie',
        'quantity' => 1,
        'unit_price' => $net19,
        'vat_rate' => 1900,
        'sort_order' => 0,
    ]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDays(5)])->save();

    return [$project->fresh(), $contact->fresh(), $quote->fresh('items')];
}

it('3c-1 (backend): PaymentPlanData exposes server-computed paidTotal and paidShare without counting credited unpaid amounts as paid', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project] = bookedProjectWithQuote(42_017);

    $plan = app(CreatePaymentPlan::class)($project, 50_000, [today()->subDays(10)->toDateString()]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin);

    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), '3C1-1', $admin, amount: 20_000);
    app(SettlePaymentPlan::class)($plan->fresh(), [$rate->public_id => ['action' => 'keep']], $admin);

    $data = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));

    // 200 € paid, 300 € unpaid credited -> openTotal = 0, but paidTotal MUST be 200 € (40 %), not 500 € (100 %)
    expect($data->openTotal)->toBe(0)
        ->and($data->total)->toBe(50_000)
        ->and($data->paidTotal)->toBe(20_000)
        ->and($data->paidShare)->toBe(40);
});

it('3c-2: preserves refund_amount when saving credit note drafts via REST API and MCP', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));
    [$project] = bookedProjectWithQuote();

    $plan = app(CreatePaymentPlan::class)($project, 50_000, [today()->subDays(10)->toDateString()]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin);
    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), '3C2-1', $admin, amount: 20_000);

    useSurface(Surface::API);

    $apiSave = $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', '3c2-api-draft')
        ->putJson("/api/invoices/{$invoice->public_id}/credit-note-draft", [
            'refund_amount' => 12_000,
            'reason' => 'API Entwurf',
        ])
        ->assertOk()
        ->json('data');

    expect($apiSave['refund_amount'] ?? null)->toBe(12_000)
        ->and($invoice->fresh('creditNoteDraft')->creditNoteDraft->payload['refund_amount'] ?? null)->toBe(12_000);

    $mcpSave = $this->withHeader('Authorization', "Bearer {$plain}")
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => '3c2-mcp',
            'method' => 'tools/call',
            'params' => [
                'name' => 'save_credit_note_draft',
                'arguments' => [
                    'invoice' => $invoice->public_id,
                    'refund_amount' => 8_000,
                    'reason' => 'MCP Entwurf',
                ],
            ],
        ])
        ->assertOk()
        ->json('result');

    expect($mcpSave['isError'] ?? false)->toBeFalse()
        ->and($mcpSave['structuredContent']['draft']['refund_amount'] ?? null)->toBe(8_000)
        ->and($invoice->fresh('creditNoteDraft')->creditNoteDraft->payload['refund_amount'] ?? null)->toBe(8_000);
});

it('3c-3: RevenueReport subtracts own credit notes on settled payment plans (without double-deducting cancelled rates) and counts own standalone free invoices with their credit notes', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // A) Settled combi plan (800 €: Rate 1 = 500 € with 200 € paid -> 420 € credit / 120 € refund / 80 € Einbehalt; Rate 2 = 300 € unpaid -> cancelled + 300 € correction credit)
    [$projectA, $contactA] = bookedProjectWithQuote(67_227, ProjectType::Wedding);
    $shootA = Shoot::factory()->for($projectA, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectA->shoots()->where('id', '!=', $shootA->id)->delete();

    $planA = app(CreatePaymentPlan::class)($projectA, 80_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(15)->toDateString(),
    ]);
    $ratesA = $planA->installments()->orderBy('sort_order')->get()->values();
    $ratesA[0]->update(['amount' => 50_000]);
    $ratesA[1]->update(['amount' => 30_000]);
    app(IssueInvoice::class)([$ratesA[0], $ratesA[1]], $admin);
    app(MarkInstallmentPaid::class)($ratesA[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), '3C3-A', $admin, amount: 20_000);
    app(SettlePaymentPlan::class)($planA->fresh(), [$ratesA[0]->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    // B) Own standalone free invoice (no payment plan, 119 €) with partial own credit note (50 €) -> net 69 €
    $contactB = Contact::factory()->create(['name' => 'Frei Kunde', 'email' => 'frei.'.uniqid().'@example.test']);
    $freeInv = app(IssueInvoice::class)->positions(
        $contactB,
        null,
        [['title' => 'Zusatzleistung', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900]],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($freeInv->installments->sole(), SettledVia::Transfer, today()->toDateString(), '3C3-B', $admin);
    app(IssueCreditNote::class)($freeInv->fresh(), 5_000, 'Teilnachlass', $admin);

    $from = now()->subMonth();
    $to = now()->addDay();

    $windowAll = RevenueReport::forWindow($from, $to);
    $windowWedding = RevenueReport::forWindow($from, $to, ProjectType::Wedding);
    $perContact = collect(RevenueReport::perContact($from, $to))->keyBy('id');

    // Plan A kept revenue = 500 - 420 = 80 € (Rate 2's 300 € was already removed from plan.total and MUST NOT be subtracted twice!)
    // Free invoice B net revenue = 119 - 50 = 69 €
    expect($windowWedding['revenue'])->toBe(8_000)
        ->and($windowAll['revenue'])->toBe(14_900)
        ->and($perContact[$contactA->id]['revenue'])->toBe(8_000)
        ->and($perContact[$contactB->id]['revenue'])->toBe(6_900);
});

it('3c-4: creditNoteForm deducts Stripe amounts reserved by other pending refund attempts from stripeRefundable', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_3c4',
    ]);

    [$project] = bookedProjectWithQuote(25_210);
    $plan = app(CreatePaymentPlan::class)($project, 30_000, [today()->subDays(10)->toDateString()]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin);
    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Stripe, today()->subDays(5)->toDateString(), 'pi_3c4', $admin, checkoutSessionId: 'cs_test_3c4');

    $settlement = StripeCheckoutSettlement::query()->where('payment_installment_id', $rate->id)->sole();

    // Another pending attempt (API) reserves 150 € of the 300 € Stripe settlement
    CreditNoteRefundAttempt::create([
        'invoice_id' => $invoice->id,
        'request_token' => 'api:reserved-3c4',
        'amount' => 15_000,
        'refund_amount' => 15_000,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $settlement->id,
            'session_id' => 'cs_test_3c4',
            'payment_intent_id' => 'pi_3c4',
            'amount' => 15_000,
            'step_key' => 'api:reserved-3c4',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('stripeRefundable', 15_000));
});

it('3c-5: QuoteLines::freeInvoiceBilling attributes position-selected credit notes to their selected items instead of pro-rata across foreign positions', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project, $contact, $quote] = bookedProjectWithQuote(42_017);
    $quoteItem = $quote->items->sole();

    // Invoice combines Quote item (500 €) + unrelated extra position (119 €)
    $inv1 = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 42_017, 'vat_rate' => 1900, 'quote_item_id' => $quoteItem->id],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($inv1->installments->sole(), SettledVia::Transfer, today()->toDateString(), '3C5-1', $admin);

    $extraItem = $inv1->items->firstWhere('quote_item_id', null);
    $quoteInvItem = $inv1->items->firstWhere('quote_item_id', $quoteItem->id);

    // 1) Credit ONLY the unrelated extra position (119 €) -> Quote's 500 € billed share MUST remain 500 € (not reduced pro-rata!)
    app(IssueCreditNote::class)($inv1->fresh(), null, 'Anfahrt gutgeschrieben', $admin, itemIds: [$extraItem->id]);

    expect(QuoteLines::billedGross($quote->fresh('items')))->toBe(50_000);

    // 2) Now credit the Quote item itself (500 €) -> Quote's billed share drops to 0 €
    app(IssueCreditNote::class)($inv1->fresh(), null, 'Fotografie gutgeschrieben', $admin, itemIds: [$quoteInvItem->id]);

    expect(QuoteLines::billedGross($quote->fresh('items')))->toBe(0);
});

it('3c-6: ReadStartOfDay does not swallow monthly refunds on legacy paid installments with paid_amount 0', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project] = bookedProjectWithQuote(42_017);

    $plan = app(CreatePaymentPlan::class)($project, 50_000, [today()->toDateString()]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin);

    // Legacy Paid installment where paid_amount was stored as 0 (effectivePaidAmount() === 50_000)
    $rate->forceFill([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_on' => today()->toDateString(),
        'paid_amount' => 0,
    ])->save();

    CreditNote::create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-3C6-1',
        'issued_at' => now(),
        'amount' => 20_000,
        'refund_amount' => 20_000,
        'reason' => 'Teilerstattung Altbestand',
    ]);

    $data = app(ReadStartOfDay::class)($admin);

    expect($data['kpis']['creditedThisMonth'])->toBe(20_000)
        ->and($data['kpis']['receivedThisMonth'])->toBe(30_000);
});

it('3c-7: CashFlowForecast subtracts refunds from received in both build() and past() while ignoring 0 € non-refund credits', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // Current month: 500 € partial rate (200 € paid), settled with 420 € credit note (120 € refund, 300 € unpaid void)
    [$projectNow] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shootNow = Shoot::factory()->for($projectNow, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectNow->shoots()->where('id', '!=', $shootNow->id)->delete();

    $planNow = app(CreatePaymentPlan::class)($projectNow, 50_000, [now()->startOfMonth()->toDateString()]);
    $rateNow = $planNow->installments()->sole();
    app(IssueInvoice::class)($rateNow, $admin);
    app(MarkInstallmentPaid::class)($rateNow->fresh(), SettledVia::Transfer, now()->toDateString(), '3C7-NOW', $admin, amount: 20_000);
    app(SettlePaymentPlan::class)($planNow->fresh(), [$rateNow->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    // Past month (2 months ago): 500 € paid + 150 € refund in that same month
    $pastDate = now()->subMonthsNoOverflow(2)->startOfMonth()->addDays(5);
    [$projectPast] = bookedProjectWithQuote(42_017, ProjectType::Portrait);
    $planPast = app(CreatePaymentPlan::class)($projectPast, 50_000, [$pastDate->toDateString()]);
    $ratePast = $planPast->installments()->sole();
    $invPast = app(IssueInvoice::class)($ratePast, $admin);
    $invPast->forceFill(['issued_at' => $pastDate->copy()->subDays(2)])->save();
    app(MarkInstallmentPaid::class)($ratePast->fresh(), SettledVia::Transfer, $pastDate->toDateString(), '3C7-PAST', $admin);
    app(IssueCreditNote::class)($invPast->fresh(), 15_000, 'Nachlass', $admin, issuedOn: $pastDate->toDateString());

    $forecastAll = CashFlowForecast::build();
    $forecastWedding = CashFlowForecast::build(type: ProjectType::Wedding);
    $pastAll = CashFlowForecast::past();
    $pastPortrait = CashFlowForecast::past(ProjectType::Portrait);

    $pastMonthKey = $pastDate->format('Y-m');
    $pastRowAll = collect($pastAll['months'])->firstWhere('month', $pastMonthKey);
    $pastRowPortrait = collect($pastPortrait['months'])->firstWhere('month', $pastMonthKey);

    // Current month: 200 € paid - 120 € refunded = 80 € (NOT 200 €!)
    expect($forecastAll['months'][0]['received'])->toBe(8_000)
        ->and($forecastWedding['months'][0]['received'])->toBe(8_000)
        // Past month: 500 € paid - 150 € refunded = 350 € (NOT 500 €!)
        ->and($pastRowAll['received'])->toBe(35_000)
        ->and($pastRowPortrait['received'])->toBe(35_000);
});

it('3c-R1 (Fund 1): deducts refunded credit notes from paidTotal and paidShare on both PaymentPlanData and PortalPaymentPlanData', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // Case A: 500 € paid -> 500 € full refund -> net paid 0 € (0 %)
    [$projectA] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shootA = Shoot::factory()->for($projectA, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectA->shoots()->where('id', '!=', $shootA->id)->delete();

    $planA = app(CreatePaymentPlan::class)($projectA, 50_000, [today()->subDays(10)->toDateString()]);
    $rateA = $planA->installments()->sole();
    app(IssueInvoice::class)($rateA, $admin);
    app(MarkInstallmentPaid::class)($rateA->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R1-A', $admin);
    app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => 50_000]], $admin);

    $studioA = PaymentPlanData::fromModel($planA->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    $portalA = PortalPaymentPlanData::forCase($projectA->fresh());

    expect($studioA->paidTotal)->toBe(0)
        ->and($studioA->paidShare)->toBe(0)
        ->and($portalA->paidTotal)->toBe(0)
        ->and($portalA->paidShare)->toBe(0);

    // Case B: 500 € rate with 200 € paid -> 120 € refund / 80 € Einbehalt -> net paid 80 € (16 %)
    [$projectB] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shootB = Shoot::factory()->for($projectB, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $projectB->shoots()->where('id', '!=', $shootB->id)->delete();

    $planB = app(CreatePaymentPlan::class)($projectB, 50_000, [today()->subDays(10)->toDateString()]);
    $rateB = $planB->installments()->sole();
    app(IssueInvoice::class)($rateB, $admin);
    app(MarkInstallmentPaid::class)($rateB->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R1-B', $admin, amount: 20_000);
    app(SettlePaymentPlan::class)($planB->fresh(), [$rateB->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    $studioB = PaymentPlanData::fromModel($planB->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    $portalB = PortalPaymentPlanData::forCase($projectB->fresh());

    expect($studioB->paidTotal)->toBe(8_000)
        ->and($studioB->paidShare)->toBe(16)
        ->and($portalB->paidTotal)->toBe(8_000)
        ->and($portalB->paidShare)->toBe(16);
});

it('3c-R2 (Fund 2): counts own free invoices on planned projects, leaves zero phantom revenue after Einbehalt refund on combi, and never double-deducts cancelled combi rates with settlement_key', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $from = now()->subMonth();
    $to = now()->addDay();

    // Part 1: Booked project with 500 € plan + own paid 238 € free invoice -> total revenue 738 €
    [$project1, $contact1] = bookedProjectWithQuote(42_017, ProjectType::Portrait);
    Lead::factory()->create([
        'case_id' => $project1->id,
        'captured_at' => now()->subDays(10),
        'stage' => LeadStage::Booked,
        'source' => LeadSource::Instagram,
    ]);
    $plan1 = app(CreatePaymentPlan::class)($project1, 50_000, [today()->addDays(10)->toDateString()]);
    $freeInv1 = app(IssueInvoice::class)->positions(
        $contact1,
        $project1,
        [['title' => 'Zusatzalbum', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900]],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($freeInv1->installments->sole(), SettledVia::Transfer, today()->toDateString(), 'R2-FREE', $admin);

    $portal1 = PortalPaymentPlanData::forCase($project1->fresh());
    $windowPortrait = RevenueReport::forWindow($from, $to, ProjectType::Portrait);
    $perContact1 = collect(RevenueReport::perContact($from, $to, ProjectType::Portrait))->keyBy('id');

    expect($portal1->total)->toBe(73_800)
        ->and($windowPortrait['revenue'])->toBe(73_800)
        ->and($windowPortrait['averagePerProject'])->toBe(73_800)
        ->and($perContact1[$contact1->id]['revenue'])->toBe(73_800);

    // Part 2: Combi invoice (Rate 1 500 € with 200 € paid -> 420 € credit / 80 € Einbehalt; Free pos 2 119 € credited with [item2]; then legacy unallocated 80 € Einbehalt refund)
    [$project2, $contact2] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shoot2 = Shoot::factory()->for($project2, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project2->shoots()->where('id', '!=', $shoot2->id)->delete();

    $plan2 = app(CreatePaymentPlan::class)($project2, 100_000, [today()->subDays(10)->toDateString(), today()->addDays(20)->toDateString()]);
    $rates2 = $plan2->installments()->orderBy('sort_order')->get()->values();
    $rates2[0]->update(['amount' => 50_000]);
    $rates2[1]->update(['amount' => 50_000]);
    $rate2 = $rates2[0]->fresh();
    $combi2 = app(IssueInvoice::class)->positions(
        $contact2,
        $project2,
        [
            ['title' => 'Anzahlung', 'installment' => $rate2],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($rate2->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R2-C2', $admin, amount: 20_000);
    app(SettlePaymentPlan::class)($plan2->fresh(), [$rate2->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    $freeItem2 = $combi2->items->firstWhere('payment_installment_id', null);
    app(IssueCreditNote::class)($combi2->fresh(), 11_900, 'Anfahrt entfällt', $admin, itemIds: [$freeItem2->id], refundAmount: 0);

    // Simulate legacy unallocated Einbehalt refund (credited_item_ids = null)
    $einbehaltNote = CreditNote::create([
        'invoice_id' => $combi2->id,
        'number' => 'GS-R2-EINBEHALT',
        'issued_at' => now(),
        'amount' => 8_000,
        'refund_amount' => 8_000,
        'credited_item_ids' => null,
        'reason' => 'Kulanz Einbehalt',
    ]);

    expect(InvoiceFigures::creditAmountForLivePlanInstallments($combi2->fresh(['installments', 'items', 'creditNotes']), $einbehaltNote))->toBe(8_000)
        ->and(RevenueReport::forWindow($from, $to, ProjectType::Wedding)['revenue'])->toBe(0);

    // Part 3: Cancelled combi rate whose 0 € correction credit note carries credited_item_ids = null + settlement_key = "settle:{plan}:{cancelledRate}"
    [$project3] = bookedProjectWithQuote(67_227, ProjectType::Other);
    $shoot3 = Shoot::factory()->for($project3, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project3->shoots()->where('id', '!=', $shoot3->id)->delete();

    $plan3 = app(CreatePaymentPlan::class)($project3, 80_000, [
        today()->subDays(10)->toDateString(),
        today()->addDays(15)->toDateString(),
    ]);
    $rates3 = $plan3->installments()->orderBy('sort_order')->get()->values();
    $rates3[0]->update(['amount' => 50_000]);
    $rates3[1]->update(['amount' => 30_000]);
    $combi3 = app(IssueInvoice::class)([$rates3[0], $rates3[1]], $admin)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($rates3[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R2-C3', $admin);
    app(SettlePaymentPlan::class)($plan3->fresh(), [$rates3[0]->public_id => ['action' => 'credit', 'amount' => 50_000]], $admin);

    // Force the cancelled Rate 2 correction note to credited_item_ids = null (as produced under mixed-VAT unallocated prior note)
    $rate2SettleKey = "settle:{$plan3->public_id}:{$rates3[1]->public_id}";
    $rate2Note = CreditNote::query()->where('settlement_key', $rate2SettleKey)->sole();
    $rate2Note->forceFill(['credited_item_ids' => null])->save();

    expect(InvoiceFigures::creditAmountForLivePlanInstallments($combi3->fresh(['installments', 'items', 'creditNotes']), $rate2Note->fresh()))->toBe(0)
        ->and(RevenueReport::forWindow($from, $to, ProjectType::Other)['revenue'])->toBe(0);
});

it('3c-R3 (Fund 3): aligns CashFlowForecast month boundaries with studio timezone for both UTC+ and UTC- offsets', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // Case A: 2026-11-30 23:15 UTC = 2026-12-01 00:15 Europe/Berlin
    app(UpdateStudioSetting::class)('timezone', 'Europe/Berlin', null);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 23:15:00', 'UTC'));

    [$projectA] = bookedProjectWithQuote(50_420, ProjectType::Wedding);
    $planA = app(CreatePaymentPlan::class)($projectA, 60_000, ['2026-12-01']);
    $rateA = $planA->installments()->sole();
    $invA = app(IssueInvoice::class)($rateA, $admin);
    $invA->forceFill(['issued_at' => CarbonImmutable::parse('2026-11-30 23:01:00', 'UTC')])->save();
    app(MarkInstallmentPaid::class)($rateA->fresh(), SettledVia::Transfer, '2026-12-01', 'R3-A', $admin);
    CreditNote::create([
        'invoice_id' => $invA->id,
        'number' => 'GS-R3-A',
        'issued_at' => CarbonImmutable::parse('2026-11-30 23:05:00', 'UTC'),
        'amount' => 10_000,
        'refund_amount' => 10_000,
        'reason' => 'Mitternacht Berlin',
    ]);

    $startOfDay = app(ReadStartOfDay::class)($admin);
    $forecastA = CashFlowForecast::build();
    $pastA = CashFlowForecast::past();

    expect($startOfDay['today'])->toBe('2026-12-01')
        ->and($startOfDay['kpis']['receivedThisMonth'])->toBe(50_000)
        ->and($forecastA['months'][0]['month'])->toBe('2026-12')
        ->and($forecastA['months'][0]['received'])->toBe(50_000)
        ->and($pastA['months'][11]['month'])->toBe('2026-12')
        ->and($pastA['months'][11]['received'])->toBe(50_000);

    // Case B: America/New_York (UTC-4 in June) must NOT shift June refunds into July
    app(UpdateStudioSetting::class)('timezone', 'America/New_York', null);
    $this->travelTo(CarbonImmutable::parse('2026-06-15 15:00:00', 'UTC'));

    [$projectB] = bookedProjectWithQuote(42_017, ProjectType::Portrait);
    $planB = app(CreatePaymentPlan::class)($projectB, 50_000, ['2026-06-10']);
    $rateB = $planB->installments()->sole();
    $invB = app(IssueInvoice::class)($rateB, $admin);
    $invB->forceFill(['issued_at' => CarbonImmutable::parse('2026-06-05 15:00:00', 'UTC')])->save();
    app(MarkInstallmentPaid::class)($rateB->fresh(), SettledVia::Transfer, '2026-06-10', 'R3-B', $admin);
    CreditNote::create([
        'invoice_id' => $invB->id,
        'number' => 'GS-R3-B',
        'issued_at' => CarbonImmutable::parse('2026-06-12 16:00:00', 'UTC'),
        'amount' => 15_000,
        'refund_amount' => 15_000,
        'reason' => 'NYC Erstattung',
    ]);

    $forecastB = CashFlowForecast::build(type: ProjectType::Portrait);
    $pastB = CashFlowForecast::past(ProjectType::Portrait);
    $juneForecast = collect($forecastB['months'])->firstWhere('month', '2026-06');
    $julyForecast = collect($forecastB['months'])->firstWhere('month', '2026-07');
    $junePast = collect($pastB['months'])->firstWhere('month', '2026-06');

    expect($juneForecast['received'])->toBe(35_000)
        ->and($julyForecast['received'])->toBe(0)
        ->and($junePast['received'])->toBe(35_000);
});

it('3c-R5 (Fund 5): QuoteLines::billedGross and remainingForFinal clear fully after position credit plus unallocated remainder credit', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project, $contact, $quote] = bookedProjectWithQuote(42_017);
    $quoteItem = $quote->items->sole();

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Fotografie', 'quantity' => 1, 'unit_price' => 42_017, 'vat_rate' => 1900, 'quote_item_id' => $quoteItem->id],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($inv->installments->sole(), SettledVia::Transfer, today()->toDateString(), 'R5-1', $admin);

    $extraItem = $inv->items->firstWhere('quote_item_id', null);

    // 1) Position-selected credit on Extra item (119 €)
    app(IssueCreditNote::class)($inv->fresh(), null, 'Anfahrt gutgeschrieben', $admin, itemIds: [$extraItem->id]);
    // 2) Partial unallocated credit (250 €) -> applies 100% to remaining Quote item (leaving 250 € billed)
    app(IssueCreditNote::class)($inv->fresh(), 25_000, 'Teilgutschrift Rest', $admin);

    expect(QuoteLines::billedGross($quote->fresh('items')))->toBe(25_000);

    // 3) Final unallocated remainder credit (250 €) -> invoice is 100% credited -> Quote item is completely unbilled again
    app(IssueCreditNote::class)($inv->fresh(), 25_000, 'Restgutschrift', $admin);

    $remaining = QuoteLines::remainingForFinal($quote->fresh('items'));

    expect($inv->fresh(['installments', 'creditNotes'])->creditedAmount())->toBe(61_900)
        ->and(QuoteLines::billedGross($quote->fresh('items')))->toBe(0)
        ->and($remaining)->toBeNull();
});

it('3c-R6 (Fund 6): aligns averagePerProject, RevenueReport::perProjectType and BookingFunnel::bySource with adjusted net revenue', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    Lead::factory()->create([
        'case_id' => $project->id,
        'captured_at' => now()->subDays(10),
        'stage' => LeadStage::Booked,
        'source' => LeadSource::Website,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 50_000, [today()->subDays(10)->toDateString()]);
    $rate = $plan->installments()->sole();
    app(IssueInvoice::class)($rate, $admin);
    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R6-1', $admin, amount: 20_000);
    app(SettlePaymentPlan::class)($plan->fresh(), [$rate->public_id => ['action' => 'credit', 'amount' => 12_000]], $admin);

    $from = now()->subMonth();
    $to = now()->addDay();

    $window = RevenueReport::forWindow($from, $to);
    $byType = collect(RevenueReport::perProjectType($from, $to))->firstWhere('type', ProjectType::Wedding->value);
    $bySource = collect(BookingFunnel::bySource($from, $to))->firstWhere('source', LeadSource::Website->value);

    expect($window['projects'])->toBe(1)
        ->and($window['revenue'])->toBe(8_000)
        ->and($window['averagePerProject'])->toBe(8_000)
        ->and($byType['revenue'])->toBe(8_000)
        ->and($byType['average'])->toBe(8_000)
        ->and($bySource['revenue'])->toBe(8_000);
});

it('3c-R7 (Fund 7): keeps paidAmount >= refundedAmount and consistent refundableAmount/InvoiceRowData on legacy Paid rows with paid_amount 0', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project] = bookedProjectWithQuote(42_017);

    $plan = app(CreatePaymentPlan::class)($project, 50_000, [today()->toDateString()]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin);

    // Real v0.27.2 legacy state (isAmountlessTick): status = Paid, paid_amount = 0, settled_via = null
    $rate->forceFill([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_on' => today()->toDateString(),
        'paid_amount' => 0,
        'settled_via' => null,
    ])->save();

    CreditNote::create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-R7-1',
        'issued_at' => now(),
        'amount' => 20_000,
        'refund_amount' => 20_000,
        'reason' => 'Teilerstattung Altbestand',
    ]);

    $fresh = $invoice->fresh(['installments', 'creditNotes', 'items', 'contact', 'case', 'views']);
    $row = InvoiceRowData::fromModel($fresh);

    expect($fresh->paidAmount())->toBe(50_000)
        ->and($fresh->refundedAmount())->toBe(20_000)
        ->and($fresh->paidAmount() - $fresh->refundedAmount())->toBe(30_000)
        ->and($fresh->refundableAmount())->toBe(30_000)
        ->and($row->paidAmount)->toBe(50_000)
        ->and($row->refunded)->toBe(20_000)
        ->and($row->refundable)->toBe(30_000);

    // Issuing a further 100 € credit note on the remaining 300 € succeeds cleanly
    app(IssueCreditNote::class)($fresh, 10_000, 'Weitere Teilerstattung', $admin);
    expect($fresh->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(20_000);
});

it('3c-R8 (Fund 1): reports paidTotal 0 in PaymentPlanData and Portal after position refund on paid free combi item plus unallocated remainder refund in any order', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $makePaidCombi = function () use ($admin) {
        [$project, $contact, $quote] = bookedProjectWithQuote(84_034, ProjectType::Wedding);
        $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
        $project->shoots()->where('id', '!=', $shoot->id)->delete();

        $plan = app(CreatePaymentPlan::class)($project, 100_000, [
            today()->subDays(20)->toDateString(),
            today()->addDays(20)->toDateString(),
        ]);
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

        // Pay full 619 € (500 € Rate 1 + 119 € Free pos 2)
        app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R8-R1-'.uniqid(), $admin);
        $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
        app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R8-FR-'.uniqid(), $admin);

        return [$project->fresh(), $plan->fresh(), $rates[0]->fresh(), $inv->fresh(['installments', 'items', 'creditNotes'])];
    };

    // Order A: SettlePaymentPlan 300 € on [pos 1] -> position refund 119 € on [pos 2] -> scalar 200 € Einbehalt (unallocated)
    [$projectA, $planA, $rateA, $invA] = $makePaidCombi();
    $freeItemA = $invA->items->firstWhere('payment_installment_id', null);
    app(SettlePaymentPlan::class)($planA->fresh(), [$rateA->public_id => ['action' => 'credit', 'amount' => 30_000]], $admin);
    app(IssueCreditNote::class)($invA->fresh(), null, 'Anfahrt erstattet', $admin, itemIds: [$freeItemA->id]);
    app(IssueCreditNote::class)($invA->fresh(), 20_000, 'Rest Einbehalt', $admin, refundAmount: 20_000);

    $studioA = PaymentPlanData::fromModel($planA->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']));
    $portalA = PortalPaymentPlanData::forCase($projectA->fresh());
    expect($invA->fresh(['installments', 'creditNotes'])->refundableAmount())->toBe(0)
        ->and($studioA->paidTotal)->toBe(0)
        ->and($studioA->paidShare)->toBe(0)
        ->and($portalA->paidTotal)->toBe(0)
        ->and($portalA->paidShare)->toBe(0);

    // Order B: No SettlePaymentPlan -> position refund 119 € on [pos 2] -> scalar 500 € refund (unallocated)
    [$projectB, $planB, , $invB] = $makePaidCombi();
    $freeItemB = $invB->items->firstWhere('payment_installment_id', null);
    app(IssueCreditNote::class)($invB->fresh(), null, 'Anfahrt erstattet', $admin, itemIds: [$freeItemB->id]);
    app(IssueCreditNote::class)($invB->fresh(), 50_000, 'Rest erstattet', $admin, refundAmount: 50_000);

    $studioB = PaymentPlanData::fromModel($planB->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']));
    $portalB = PortalPaymentPlanData::forCase($projectB->fresh());
    expect($studioB->paidTotal)->toBe(0)
        ->and($studioB->paidShare)->toBe(0)
        ->and($portalB->paidTotal)->toBe(0)
        ->and($portalB->paidShare)->toBe(0);

    // Order C: Unallocated 300 € FIRST -> position refund 119 € on [pos 2] -> unallocated 200 € LAST
    [$projectC, $planC, , $invC] = $makePaidCombi();
    $freeItemC = $invC->items->firstWhere('payment_installment_id', null);
    app(IssueCreditNote::class)($invC->fresh(), 30_000, 'Teil 1 unzugeordnet', $admin, refundAmount: 30_000);
    app(IssueCreditNote::class)($invC->fresh(), null, 'Anfahrt erstattet', $admin, itemIds: [$freeItemC->id]);
    app(IssueCreditNote::class)($invC->fresh(), 20_000, 'Teil 2 unzugeordnet', $admin, refundAmount: 20_000);

    $studioC = PaymentPlanData::fromModel($planC->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']));
    $portalC = PortalPaymentPlanData::forCase($projectC->fresh());
    expect($studioC->paidTotal)->toBe(0)
        ->and($studioC->paidShare)->toBe(0)
        ->and($portalC->paidTotal)->toBe(0)
        ->and($portalC->paidShare)->toBe(0);
});

it('3c-R9 (Fund 2): keeps exact paidTotal across multiple paid free positions (P1) and [r1, r2] partial Einbehalt on combi invoices (P2B)', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // P1: Rate 1 = 30_000, Frei 1 = 10_000, Frei 2 = 11_900 (all paid = 51_900). Credit [Rate 1, Frei 1] = 40_000 -> Plan paidTotal MUST be 0, Portal paidTotal = 11_900.
    [$project1, $contact1] = bookedProjectWithQuote(50_420, ProjectType::Wedding);
    $plan1 = app(CreatePaymentPlan::class)($project1, 60_000, [
        today()->subDays(10)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates1 = $plan1->installments()->orderBy('sort_order')->get()->values();
    $rates1[0]->update(['amount' => 30_000]);
    $rates1[1]->update(['amount' => 30_000]);
    $rate1 = $rates1[0]->fresh();

    $inv1 = app(IssueInvoice::class)->positions(
        $contact1,
        $project1,
        [
            ['title' => 'Anzahlung', 'installment' => $rate1],
            ['title' => 'Frei 1', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ['title' => 'Frei 2', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rate1->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'P1-R1', $admin);
    $freeInst1 = $inv1->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst1->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'P1-FR', $admin);

    $rateItem1 = $inv1->items->firstWhere('payment_installment_id', $rate1->id);
    $freeItem1 = $inv1->items->whereNull('payment_installment_id')->sortBy('id')->first();
    app(IssueCreditNote::class)($inv1->fresh(), null, 'Rate + Frei 1', $admin, itemIds: [(int) $rateItem1->id, (int) $freeItem1->id]);

    $studio1 = PaymentPlanData::fromModel($plan1->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']));
    $portal1 = PortalPaymentPlanData::forCase($project1->fresh());

    expect($studio1->paidTotal)->toBe(0)
        ->and($studio1->paidShare)->toBe(0)
        ->and($portal1->paidTotal)->toBe(11_900);

    // P2B: Mixed-VAT combi (Rate 1 = 50_000 [20_000 paid -> Settle 42_000/12_000], Rate 2 = 30_000 [30_000 paid, keep], Anfahrt = 11_900 [11_900 paid]).
    // Partial Einbehalt 20_000 bound to [r1, r2] -> remaining plan paidTotal MUST be 18_000 (not 22_770!), Portal paidTotal = 29_900.
    [$project2, $contact2] = bookedProjectWithQuote(42_017, ProjectType::Portrait);
    $shoot2 = Shoot::factory()->for($project2, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project2->shoots()->where('id', '!=', $shoot2->id)->delete();

    $plan2 = app(CreatePaymentPlan::class)($project2, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(10)->toDateString(),
        today()->addDays(30)->toDateString(),
    ]);
    $rates2 = $plan2->installments()->orderBy('sort_order')->get()->values();
    $rates2[0]->update(['amount' => 50_000]);
    $rates2[1]->update(['amount' => 30_000]);
    $rates2[2]->update(['amount' => 20_000]);

    $inv2 = app(IssueInvoice::class)->positions(
        $contact2,
        $project2,
        [
            ['title' => 'Anzahlung 19%', 'installment' => $rates2[0], 'vat_rate' => 1900],
            ['title' => 'Rest 7%', 'installment' => $rates2[1], 'vat_rate' => 700],
            ['title' => 'Anfahrt 19%', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates2[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'P2B-R1', $admin, amount: 20_000);
    app(MarkInstallmentPaid::class)($rates2[1]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'P2B-R2', $admin);
    $freeInst2 = $inv2->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst2->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'P2B-FR', $admin);

    app(SettlePaymentPlan::class)($plan2->fresh(), [
        $rates2[0]->public_id => ['action' => 'credit', 'amount' => 12_000],
        $rates2[1]->public_id => ['action' => 'keep'],
    ], $admin);

    $planItemIds2 = $inv2->items->whereNotNull('payment_installment_id')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    CreditNote::create([
        'invoice_id' => $inv2->id,
        'number' => 'GS-P2B-EINB',
        'issued_at' => now(),
        'amount' => 20_000,
        'refund_amount' => 20_000,
        'credited_item_ids' => $planItemIds2,
        'reason' => 'Teil-Einbehalt [r1, r2]',
    ]);

    $studio2 = PaymentPlanData::fromModel($plan2->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']));
    $portal2 = PortalPaymentPlanData::forCase($project2->fresh());

    expect($studio2->paidTotal)->toBe(18_000)
        ->and($portal2->paidTotal)->toBe(29_900);
});

it('3c-R10 (Fund 3): RevenueReport and BookingFunnel deduct [r1, r2]-bound partial Einbehalt credit notes (P2A)', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project, $contact] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    Lead::factory()->create([
        'case_id' => $project->id,
        'captured_at' => now()->subDays(10),
        'stage' => LeadStage::Booked,
        'source' => LeadSource::Instagram,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(10)->toDateString(),
        today()->addDays(30)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 30_000]);
    $rates[2]->update(['amount' => 20_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Anzahlung 19%', 'installment' => $rates[0], 'vat_rate' => 1900],
            ['title' => 'Rest 7%', 'installment' => $rates[1], 'vat_rate' => 700],
            ['title' => 'Anfahrt 19%', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'P2A-R1', $admin, amount: 20_000);
    app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'P2A-R2', $admin);

    app(SettlePaymentPlan::class)($plan->fresh(), [
        $rates[0]->public_id => ['action' => 'credit', 'amount' => 12_000],
        $rates[1]->public_id => ['action' => 'keep'],
    ], $admin);

    $freeItem = $inv->items->firstWhere('payment_installment_id', null);
    $from = now()->subMonth();
    $to = now()->addDay();

    // 1st Einbehalt tranche 200 € on [r1, r2]: remaining live revenue = 180 € plan + 119 € unpaid free = 299 €
    app(IssueCreditNote::class)($inv->fresh(), 20_000, 'Einbehalt 1', $admin, refundAmount: 20_000);
    expect(RevenueReport::forWindow($from, $to, ProjectType::Wedding)['revenue'])->toBe(29_900)
        ->and(collect(BookingFunnel::bySource($from, $to, ProjectType::Wedding))->firstWhere('source', LeadSource::Instagram->value)['revenue'])->toBe(29_900);

    // 2nd Einbehalt tranche 180 € on [r1, r2] + free 119 € (0 € refund): 100% credited & refunded -> 0 € revenue everywhere
    app(IssueCreditNote::class)($inv->fresh(), 18_000, 'Einbehalt 2', $admin, refundAmount: 18_000);
    app(IssueCreditNote::class)($inv->fresh(), 11_900, 'Anfahrt frei', $admin, itemIds: [(int) $freeItem->id], refundAmount: 0);

    $window = RevenueReport::forWindow($from, $to, ProjectType::Wedding);
    $perContact = collect(RevenueReport::perContact($from, $to, ProjectType::Wedding))->keyBy('id');
    $byType = collect(RevenueReport::perProjectType($from, $to))->firstWhere('type', ProjectType::Wedding->value);
    $bySource = collect(BookingFunnel::bySource($from, $to, ProjectType::Wedding))->firstWhere('source', LeadSource::Instagram->value);

    expect($window['revenue'])->toBe(0)
        ->and($perContact[$contact->id]['revenue'] ?? 0)->toBe(0)
        ->and($byType['revenue'])->toBe(0)
        ->and($bySource['revenue'])->toBe(0);
});

it('3c-R11 (Invariant): single server allocation ledger conserves exact credit and refund sums across multi-free, mixed-VAT, partial Einbehalt and cancelled-rate scenarios', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // Build a complex mixed-VAT combi invoice: Rate 1 (50_000, 20_000 paid -> settle 42_000/12_000), Rate 2 (30_000, 30_000 paid), Free 1 (10_000 paid), Free 2 (11_900 unpaid)
    [$project, $contact] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(10)->toDateString(),
        today()->addDays(30)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 30_000]);
    $rates[2]->update(['amount' => 20_000]);

    $inv = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Rate 1 19%', 'installment' => $rates[0], 'vat_rate' => 1900],
            ['title' => 'Rate 2 7%', 'installment' => $rates[1], 'vat_rate' => 700],
            ['title' => 'Frei 1 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
            ['title' => 'Frei 2 7%', 'quantity' => 1, 'unit_price' => 11_121, 'vat_rate' => 700],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'INV-R1', $admin, amount: 20_000);
    app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'INV-R2', $admin);
    $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'INV-FR1', $admin, amount: 10_000);

    app(SettlePaymentPlan::class)($plan->fresh(), [
        $rates[0]->public_id => ['action' => 'credit', 'amount' => 12_000],
        $rates[1]->public_id => ['action' => 'keep'],
    ], $admin);

    $planItemIds = $inv->items->whereNotNull('payment_installment_id')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    $freeItems = $inv->items->whereNull('payment_installment_id')->sortBy('id')->values();

    // Add [r1, r2] partial Einbehalt 20_000 + partial 0 € credit 6_000 on [free1, free2] + unallocated 18_000 + remaining on [free1] + remaining on [free2]
    $steps = [
        fn () => CreditNote::create(['invoice_id' => $inv->id, 'number' => 'GS-INV-1', 'issued_at' => now(), 'amount' => 20_000, 'refund_amount' => 20_000, 'credited_item_ids' => $planItemIds, 'reason' => 'Einbehalt 1']),
        fn () => CreditNote::create(['invoice_id' => $inv->id, 'number' => 'GS-INV-2', 'issued_at' => now()->addSecond(), 'amount' => 6_000, 'refund_amount' => 0, 'credited_item_ids' => [(int) $freeItems[0]->id, (int) $freeItems[1]->id], 'reason' => 'Frei 0 EUR 1']),
        fn () => CreditNote::create(['invoice_id' => $inv->id, 'number' => 'GS-INV-3', 'issued_at' => now()->addSeconds(2), 'amount' => 18_000, 'refund_amount' => 18_000, 'credited_item_ids' => null, 'reason' => 'Rest Einbehalt']),
        fn () => CreditNote::create([
            'invoice_id' => $inv->id,
            'number' => 'GS-INV-4',
            'issued_at' => now()->addSeconds(3),
            'amount' => $rem1 = InvoiceFigures::allocateCreditLedger($inv->fresh(['installments.plan', 'items', 'creditNotes']))['remainingItems'][(int) $freeItems[0]->id],
            'refund_amount' => $rem1,
            'credited_item_ids' => [(int) $freeItems[0]->id],
            'reason' => 'Frei 1 Rest Erstattung',
        ]),
        fn () => CreditNote::create([
            'invoice_id' => $inv->id,
            'number' => 'GS-INV-5',
            'issued_at' => now()->addSeconds(4),
            'amount' => InvoiceFigures::allocateCreditLedger($inv->fresh(['installments.plan', 'items', 'creditNotes']))['remainingItems'][(int) $freeItems[1]->id],
            'refund_amount' => 0,
            'credited_item_ids' => [(int) $freeItems[1]->id],
            'reason' => 'Frei 2 Rest',
        ]),
        fn () => CreditNote::create([
            'invoice_id' => $inv->id,
            'number' => 'GS-INV-6',
            'issued_at' => now()->addSeconds(5),
            'amount' => $remPlan = $inv->fresh(['installments', 'creditNotes'])->amount() - $inv->fresh(['installments', 'creditNotes'])->creditedAmount(),
            'refund_amount' => $inv->fresh(['installments', 'creditNotes'])->refundableAmount(),
            'credited_item_ids' => $planItemIds,
            'reason' => 'Plan Rest',
        ]),
    ];

    foreach ($steps as $apply) {
        $apply();
        $fresh = $inv->fresh(['installments.plan', 'items', 'creditNotes']);
        $ledger = InvoiceFigures::allocateCreditLedger($fresh);

        // Invariant 1: Every single credit note conserves its exact amount (items & installments) and exact refund
        foreach ($fresh->creditNotes as $note) {
            $key = 'id:'.$note->id;
            expect(array_sum($ledger['noteItemCredits'][$key] ?? []))->toBe((int) $note->amount)
                ->and(array_sum($ledger['noteInstallmentCredits'][$key] ?? []))->toBe((int) $note->amount)
                ->and(array_sum($ledger['noteInstallmentRefunds'][$key] ?? []))->toBe($note->effectiveRefundAmount());
        }

        // Invariant 2: Every remaining balance is >= 0 and totals match invoice gross - credited / paid - refunded
        foreach ($ledger['remainingItems'] as $rem) {
            expect($rem)->toBeGreaterThanOrEqual(0);
        }
        foreach ($ledger['remainingInstallmentPaid'] as $remPaid) {
            expect($remPaid)->toBeGreaterThanOrEqual(0);
        }
        expect(array_sum($ledger['remainingInstallmentPaid']))->toBe($fresh->paidAmount() - $fresh->refundedAmount());

        // Invariant 3: PaymentPlanData + free net paid equals total invoice net paid
        $studio = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']));
        $portal = PortalPaymentPlanData::forCase($project->fresh());
        expect($portal->paidTotal)->toBe($fresh->paidAmount() - $fresh->refundedAmount())
            ->and($studio->paidTotal)->toBeLessThanOrEqual($portal->paidTotal);
    }

    // After all 5 steps: 100% credited (101_900) and 100% refunded (60_000) -> 0 everywhere
    expect(PaymentPlanData::fromModel($plan->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']))->paidTotal)->toBe(0)
        ->and(PortalPaymentPlanData::forCase($project->fresh())->paidTotal)->toBe(0)
        ->and(RevenueReport::forWindow(now()->subMonth(), now()->addDay(), ProjectType::Wedding)['revenue'])->toBe(0);
});

it('3c-R12a (R4-5): derives rateCreditedAmount and deposits from allocateCreditLedger without phantom deposit', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // R4-5: rateCreditedAmount() + deposits() on active combi (Rate 1 = 50_000, Anfahrt = 11_900):
    // position credit on [Anfahrt] (11_900) + unallocated remainder credit (50_000) => rateCreditedAmount MUST be 50_000 (not 40_388), zero phantom deposit!
    [$project5, $contact5] = bookedProjectWithQuote(84_034, ProjectType::Wedding);
    $plan5 = app(CreatePaymentPlan::class)($project5, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates5 = $plan5->installments()->orderBy('sort_order')->get()->values();
    $rates5[0]->update(['amount' => 50_000]);
    $rates5[1]->update(['amount' => 50_000]);

    $inv5 = app(IssueInvoice::class)->positions(
        $contact5,
        $project5,
        [
            ['title' => 'Anzahlung', 'installment' => $rates5[0]],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates5[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R45-R1', $admin);
    $freeInst5 = $inv5->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst5->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R45-FR', $admin);

    $freeItem5 = $inv5->items->firstWhere('payment_installment_id', null);
    app(IssueCreditNote::class)($inv5->fresh(), null, 'Anfahrt gutgeschrieben', $admin, itemIds: [(int) $freeItem5->id]);
    app(IssueCreditNote::class)($inv5->fresh(), 50_000, 'Rest unzugeordnet', $admin);

    $fresh5 = $inv5->fresh(['installments', 'items', 'creditNotes']);
    expect($fresh5->creditedAmount())->toBe(61_900)
        ->and(InvoiceFigures::rateCreditedAmount($fresh5))->toBe(50_000);

    $final5 = app(IssueInvoice::class)($rates5[1]->fresh(), $admin);
    expect(InvoiceFigures::deposits($final5->fresh(['installments.plan.case', 'items', 'creditNotes', 'case'])))->toHaveCount(0);
});

it('3c-R12b (R4-4): derives attributedCreditForItems and QuoteLines::billedGross from allocateCreditLedger remaining balances', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // R4-4: attributedCreditForItems() + QuoteLines::billedGross() after 6_000 on [free1] + 7_000 on [free1, free2]
    // Remaining on free1 in allocateCreditLedger = 2_000 (4_000/14_000 of 7_000 = 2_000), so billedGross MUST be 2_000 (not 500)!
    [$project4, $contact4, $quote4] = bookedProjectWithQuote(8_403, ProjectType::Portrait);
    $quoteItem4 = $quote4->items->sole();

    $inv4 = app(IssueInvoice::class)->positions(
        $contact4,
        $project4,
        [
            ['title' => 'Leistung 1', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900, 'quote_item_id' => $quoteItem4->id],
            ['title' => 'Leistung 2', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($inv4->installments->sole(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R44-1', $admin);

    $f1 = $inv4->items->firstWhere('quote_item_id', $quoteItem4->id);
    $f2 = $inv4->items->firstWhere('quote_item_id', null);
    CreditNote::create([
        'invoice_id' => $inv4->id,
        'number' => 'GS-R44-1',
        'issued_at' => now()->subMinute(),
        'amount' => 6_000,
        'refund_amount' => 6_000,
        'credited_item_ids' => [(int) $f1->id],
        'reason' => 'Teil free1',
    ]);
    CreditNote::create([
        'invoice_id' => $inv4->id,
        'number' => 'GS-R44-2',
        'issued_at' => now(),
        'amount' => 7_000,
        'refund_amount' => 7_000,
        'credited_item_ids' => [(int) $f1->id, (int) $f2->id],
        'reason' => 'Gruppe [free1, free2]',
    ]);

    $fresh4 = $inv4->fresh(['items', 'installments', 'creditNotes']);
    $ledger4 = InvoiceFigures::allocateCreditLedger($fresh4);
    expect($ledger4['remainingItems'][(int) $f1->id])->toBe(2_000)
        ->and(InvoiceFigures::attributedCreditForItems($fresh4, collect([$f1]), 10_000))->toBe(8_000)
        ->and(QuoteLines::billedGross($quote4->fresh('items')))->toBe(2_000);
});

it('3c-R12c (R4-2): derives creditNotesForInstallment from allocateCreditLedger so plan Einbehalt notes stay off unrelated free positions', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    // R4-2: creditNotesForInstallment() MUST NOT attach a [r1, r2]-bound plan Einbehalt credit note to the unrelated free position
    [$project2, $contact2] = bookedProjectWithQuote(42_017, ProjectType::Wedding);
    $shoot2 = Shoot::factory()->for($project2, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project2->shoots()->where('id', '!=', $shoot2->id)->delete();

    $plan2 = app(CreatePaymentPlan::class)($project2, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(10)->toDateString(),
        today()->addDays(30)->toDateString(),
    ]);
    $rates2 = $plan2->installments()->orderBy('sort_order')->get()->values();
    $rates2[0]->update(['amount' => 50_000]);
    $rates2[1]->update(['amount' => 30_000]);
    $rates2[2]->update(['amount' => 20_000]);

    $inv2 = app(IssueInvoice::class)->positions(
        $contact2,
        $project2,
        [
            ['title' => 'Anzahlung 19%', 'installment' => $rates2[0], 'vat_rate' => 1900],
            ['title' => 'Rest 7%', 'installment' => $rates2[1], 'vat_rate' => 700],
            ['title' => 'Anfahrt 19%', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates2[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R42-R1', $admin, amount: 20_000);
    app(MarkInstallmentPaid::class)($rates2[1]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R42-R2', $admin);

    app(SettlePaymentPlan::class)($plan2->fresh(), [
        $rates2[0]->public_id => ['action' => 'credit', 'amount' => 12_000],
        $rates2[1]->public_id => ['action' => 'keep'],
    ], $admin);

    $einbehaltNote = app(IssueCreditNote::class)($inv2->fresh(), 20_000, 'Teil-Einbehalt', $admin, refundAmount: 20_000);
    $freeInst2 = $inv2->fresh('installments')->installments->firstWhere('payment_plan_id', null);

    $freeNotes = InvoiceFigures::creditNotesForInstallment($freeInst2->fresh(['invoice.creditNotes', 'invoice.items', 'invoice.installments']));
    $rate1Notes = InvoiceFigures::creditNotesForInstallment($rates2[0]->fresh(['invoice.creditNotes', 'invoice.items', 'invoice.installments']));
    $rate2Notes = InvoiceFigures::creditNotesForInstallment($rates2[1]->fresh(['invoice.creditNotes', 'invoice.items', 'invoice.installments']));

    expect($freeNotes)->toBe([])
        ->and(collect($rate1Notes)->pluck('number')->all())->toContain($einbehaltNote->number)
        ->and(collect($rate2Notes)->pluck('number')->all())->toContain($einbehaltNote->number);
});

it('3c-R13 (R5-1C): attributedCreditForItems and QuoteLines::billedGross follow chronological tax-line allocation on partially-paid mixed-VAT free items', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'R51C Kunde', 'email' => 'r51c.'.uniqid().'@example.test']);
    $project = ClientCase::factory()->create(['type' => ProjectType::Wedding, 'portal_visible' => true]);
    markBooked($project, ['booked_at' => now()->subDays(5)]);
    $project->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($project, 'case')->create(['is_primary' => true, 'cancelled_at' => now()]);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-R51C-'.uniqid(),
        'status' => QuoteStatus::Draft,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $albumQuoteItem = $quote->items()->create([
        'title' => 'Album 7%',
        'quantity' => 1,
        'unit_price' => 9_346,
        'vat_rate' => 700,
        'sort_order' => 0,
    ]);
    $printQuoteItem = $quote->items()->create([
        'title' => 'Print 19%',
        'quantity' => 1,
        'unit_price' => 8_403,
        'vat_rate' => 1900,
        'sort_order' => 1,
    ]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDays(5)])->save();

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
            ['title' => 'Album 7%', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700, 'quote_item_id' => $albumQuoteItem->id],
            ['title' => 'Print 19%', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900, 'quote_item_id' => $printQuoteItem->id],
        ],
        today()->addDays(10)->toDateString(),
        [],
        $admin,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R51C-R1', $admin);
    $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'R51C-FR', $admin, amount: 4_000);

    $albumItem = $inv->items->firstWhere('quote_item_id', $albumQuoteItem->id);
    $printItem = $inv->items->firstWhere('quote_item_id', $printQuoteItem->id);

    // Note 1: 14_000 Cash refund -> 12_000 @ 19% (10_000 Rate 1 + 2_000 Print) + 2_000 @ 7% (Album)
    app(IssueCreditNote::class)($inv->fresh(), 14_000, 'Cash Erstattung', $admin, refundAmount: 14_000);
    // Note 2: 8_000 explicit 0 € credit on [Album 7%] -> 100% of Album credited (10_000), Print has 2_000 credited (8_000 open)
    app(IssueCreditNote::class)($inv->fresh(), 8_000, 'Rest Album', $admin, itemIds: [(int) $albumItem->id], refundAmount: 0);

    $fresh = $inv->fresh(['items', 'installments', 'creditNotes']);
    $ledger = InvoiceFigures::allocateCreditLedger($fresh);

    expect($ledger['remainingItems'][(int) $albumItem->id])->toBe(0)
        ->and($ledger['remainingItems'][(int) $printItem->id])->toBe(8_000)
        ->and(InvoiceFigures::attributedCreditForItems($fresh, collect([$albumItem]), 10_000))->toBe(10_000)
        ->and(InvoiceFigures::attributedCreditForItems($fresh, collect([$printItem]), 10_000))->toBe(2_000)
        ->and(QuoteLines::billedGross($quote->fresh('items')))->toBe(8_000);
});

it('3c-R14 (R6-BUG-4): reclaim from earlier unallocated note only shifts refund for the share leaving the installment (refund <= credit)', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    [$project, $contact] = bookedProjectWithQuote(16_807, ProjectType::Wedding);

    $plan = app(CreatePaymentPlan::class)($project, 20_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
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

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R64-R1', $admin);
    $freeInst = $inv->installments->firstWhere('payment_plan_id', null);
    app(MarkInstallmentPaid::class)($freeInst->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'R64-FR', $admin);

    $freeItem1 = $inv->items->whereNull('payment_installment_id')->sortBy('id')->first();

    // Note 1: 15_000 unallocated -> Note 2: 10_000 explicit on [Frei 1]
    $note1 = app(IssueCreditNote::class)($inv->fresh(), 15_000, 'Unzugeordnet 150 EUR', $admin);
    app(IssueCreditNote::class)($inv->fresh(), null, 'Frei 1 voll', $admin, itemIds: [(int) $freeItem1->id]);

    $fresh = $inv->fresh(['installments.plan', 'items', 'creditNotes']);
    $ledger = InvoiceFigures::allocateCreditLedger($fresh);
    $k1 = 'id:'.$note1->id;
    $rateId = (int) $rates[0]->id;
    $freeId = (int) $freeInst->id;

    // The first Gutschrift is stored by position and stays; the second takes what is left.
    expect($ledger['noteInstallmentCredits'][$k1][$rateId] ?? 0)->toBe(5_000)
        ->and($ledger['noteInstallmentCredits'][$k1][$freeId] ?? 0)->toBe(10_000)
        ->and($ledger['noteInstallmentRefunds'][$k1][$rateId] ?? 0)->toBe(5_000)
        ->and($ledger['noteInstallmentRefunds'][$k1][$freeId] ?? 0)->toBe(10_000)
        ->and($fresh->refundableAmount())->toBe(4_999)
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']))->paidTotal)->toBe(4_999);
});
