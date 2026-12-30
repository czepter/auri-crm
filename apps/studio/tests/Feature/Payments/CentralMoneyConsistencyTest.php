<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ProjectType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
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
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Reporting\Support\CashFlowForecast;
use App\Reporting\Support\RevenueReport;
use App\Settings\Actions\UpdateStudioSetting;
use App\Staff\Screens\ReadStartOfDay;
use App\Support\Surface;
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
