<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Models\StudioSettings;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\MergeDataSnapshot;
use App\Payments\Support\QuoteDeviation;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request as McpRequest;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Cache::store('redis')->flush();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    StudioSettings::query()->first()->update([
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_review_fixes',
    ]);
    StudioSettings::forgetCurrent();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

function mixedRateQuoteForReview(ClientCase $project, string $number = 'AN-REV-1'): Quote
{
    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => $number,
        'status' => QuoteStatus::Draft,
    ]);

    $quote->items()->createMany([
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 700, 'sort_order' => 1],
    ]);

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    return $quote->fresh('items');
}

/**
 * @param  list<array{amount: int, quote_id?: ?int, due?: string}>  $spec
 * @return array{0: PaymentPlan, 1: list<PaymentInstallment>}
 */
function reviewPlan(ClientCase $project, array $spec): array
{
    if (! $project->quotes()->where('status', QuoteStatus::Accepted)->exists()) {
        $q = Quote::factory()->for($project, 'case')->create([
            'number' => 'AN-PL-'.uniqid(),
            'status' => QuoteStatus::Draft,
        ]);
        $q->items()->create(['title' => 'Leistung', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 0]);
        $q->recalculateTotal();
        $q->refresh()->snapshotVat();
        $q->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    }

    $total = array_sum(array_column($spec, 'amount'));
    $dates = array_map(
        fn (array $row, int $i) => $row['due'] ?? sprintf('2026-09-%02d', $i + 1),
        $spec,
        array_keys($spec),
    );
    $plan = app(CreatePaymentPlan::class)($project, $total, $dates);
    $rows = $plan->installments()->orderBy('sort_order')->get()->values();

    foreach ($spec as $index => $row) {
        $rows[$index]->update([
            'amount' => $row['amount'],
            'quote_id' => $row['quote_id'] ?? null,
        ]);
    }

    return [$plan->fresh(), $rows->map(fn (PaymentInstallment $row) => $row->fresh())->all()];
}

it('F-01: never exposes internal invoice_items.id in UI, REST or MCP and accepts 1-based positions instead', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'No Internal Id', 'email' => 'noint@example.test']);
    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, '2026-12-20', null);

    // 1. UI props contain zero integer IDs and expose 1-based position numbers
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([])
        ->and($props['invoice']['items'][0]['position'] ?? null)->toBe(1)
        ->and($props['invoice']['items'][1]['position'] ?? null)->toBe(2)
        ->and($props['invoice']['items'][0])->not->toHaveKey('id')
        ->and($props)->toHaveKey('creditedPositions')
        ->and($props)->not->toHaveKey('creditedItemIds');

    // 2. REST GET /api/invoices/{invoice} contains zero integer IDs and exposes position 1, 2
    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('f01-api', [Capability::ManageContracts->value])->plainTextToken;

    $detailJson = $this->withHeader('Authorization', $bearer)
        ->getJson("/api/invoices/{$invoice->public_id}")
        ->assertOk()
        ->json();

    expect(integerIdPaths($detailJson))->toBe([])
        ->and($detailJson['data']['items'][0]['position'] ?? null)->toBe(1)
        ->and($detailJson['data']['items'][1]['position'] ?? null)->toBe(2);

    // 3. REST POST with positions: [2] credits Fotobuch 7 (10_700 ct) and stores internal item id
    $item7 = $invoice->items->sortBy('sort_order')->values()[1];
    $apiCredit = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f01-pos-2')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'positions' => [2],
            'reason' => 'Position 2 zurück',
        ])
        ->assertCreated();

    expect($apiCredit->json('data.amount'))->toBe(10_700)
        ->and(integerIdPaths($apiCredit->json()))->toBe([])
        ->and(CreditNote::query()->where('public_id', $apiCredit->json('data.id'))->sole()->credited_item_ids)->toBe([$item7->id]);

    // 4. MCP issue_credit_note exposes `positions` (not `item_ids`) and credits position 1
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
    $schema = $tool->toArray()['inputSchema'] ?? [];
    expect($schema['properties'])->toHaveKey('positions')
        ->and($schema['properties'])->not->toHaveKey('item_ids');

    $mcpResp = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $invoice->public_id,
        'positions' => [1],
        'reason' => 'Position 1 via MCP',
    ])]);

    expect($mcpResp->getStructuredContent()['creditNote']['amount'] ?? null)->toBe(11_900);
});

it('F-03: settles mixed-rate payment plans with partial refund (Einbehalt), multi-rate combined invoices, and #480 mixed invoices with position-only VAT', function () {
    $admin = staffMember(StaffRole::Admin);

    // Case 1: Mixed-rate quote (19% + 7%), r1 full credit + r2 partial Einbehalt + r3 void
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Anna Settle', 'email' => 'anna.settle@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = mixedRateQuoteForReview($project, 'AN-F03-1');

    [$plan, [$r1, $r2, $r3]] = reviewPlan($project, [
        ['amount' => 50_000, 'due' => '2026-08-01', 'quote_id' => $quote->id],
        ['amount' => 50_000, 'due' => '2026-09-01', 'quote_id' => $quote->id],
        ['amount' => 72_500, 'due' => '2026-10-01', 'quote_id' => $quote->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1, dispatchRender: false);
    $inv2 = app(IssueInvoice::class)($r2, dispatchRender: false);
    $inv3 = app(IssueInvoice::class)($r3, dispatchRender: false);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_f03_r1', checkoutSessionId: 'cs_test_f03_r1');
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_f03_r2', checkoutSessionId: 'cs_test_f03_r2');

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_f03_r1', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_f03_r2', 'object' => 'refund', 'amount' => 30_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'credit', 'amount' => 50_000],
        $r2->public_id => ['action' => 'credit', 'amount' => 30_000],
    ], $admin);

    expect($settled->isSettled())->toBeTrue()
        ->and($inv3->fresh()->isCancelled())->toBeTrue()
        ->and($fake->requests)->toHaveCount(2);

    $cn2 = CreditNote::query()->where('invoice_id', $inv2->id)->sole();
    expect((int) $cn2->amount)->toBe(30_000)
        ->and($cn2->credited_item_ids)->toBe([$inv2->fresh('items')->items->sole()->id]);

    // Case 2: Combined invoice with two paid rates of a mixed-rate quote
    $project2 = ClientCase::factory()->create();
    $project2->attachContact($contact, CaseContactRole::Primary);
    $quote2 = mixedRateQuoteForReview($project2, 'AN-F03-2');
    [$plan2, [$k1, $k2]] = reviewPlan($project2, [
        ['amount' => 50_000, 'due' => '2026-08-01', 'quote_id' => $quote2->id],
        ['amount' => 50_000, 'due' => '2026-09-01', 'quote_id' => $quote2->id],
        ['amount' => 72_500, 'due' => '2026-10-01', 'quote_id' => $quote2->id],
    ]);
    $kombi = app(IssueInvoice::class)->positions($contact, $project2, [
        ['installment' => $k1, 'title' => 'Anzahlung'],
        ['installment' => $k2, 'title' => '2. Rate'],
    ], '2026-12-31', dispatchRender: false);
    app(MarkInstallmentPaid::class)($k1->fresh(), SettledVia::Transfer, '2026-08-05', 'UEB-K1');
    app(MarkInstallmentPaid::class)($k2->fresh(), SettledVia::Transfer, '2026-09-05', 'UEB-K2');

    $settled2 = app(SettlePaymentPlan::class)($plan2->fresh(), [
        $k1->public_id => ['action' => 'credit', 'amount' => 50_000],
        $k2->public_id => ['action' => 'credit', 'amount' => 30_000],
    ], $admin);

    expect($settled2->isSettled())->toBeTrue()
        ->and(CreditNote::query()->where('invoice_id', $kombi->id)->count())->toBe(2);

    // Case 3: #480 combined invoice (19% installment + 7% free Fotobuch) -> Einbehalt on installment uses 19% ONLY
    $project3 = ClientCase::factory()->create();
    $project3->attachContact($contact, CaseContactRole::Primary);
    $quote19 = Quote::factory()->for($project3, 'case')->create([
        'number' => 'AN-F03-3',
        'status' => QuoteStatus::Draft,
    ]);
    $quote19->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote19->recalculateTotal();
    $quote19->refresh()->snapshotVat();
    $quote19->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    [$plan3, [$m1]] = reviewPlan($project3, [
        ['amount' => 35_700, 'due' => '2026-08-01', 'quote_id' => $quote19->id],
        ['amount' => 83_300, 'due' => '2026-10-01', 'quote_id' => $quote19->id],
    ]);
    $kombi480 = app(IssueInvoice::class)->positions($contact, $project3, [
        ['installment' => $m1, 'title' => 'Anzahlung 19'],
        ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700],
    ], '2026-12-31', dispatchRender: false);
    foreach ($kombi480->fresh()->installments as $row) {
        app(MarkInstallmentPaid::class)($row, SettledVia::Transfer, '2026-08-10', 'UEB-M1');
    }

    $settled3 = app(SettlePaymentPlan::class)($plan3->fresh(), [
        $m1->public_id => ['action' => 'credit', 'amount' => 20_000],
    ], $admin);

    expect($settled3->isSettled())->toBeTrue();
    $cn480 = CreditNote::query()->where('invoice_id', $kombi480->id)->sole();
    $html480 = app(RenderInvoicePdf::class)->forCreditNote($cn480->fresh(['invoice.items.installment', 'invoice.installments.plan.case', 'invoice.contact']));
    expect($html480)->toContain('Anzahlung 19')
        ->and($html480)->not->toContain('Fotobuch 7')
        ->and($html480)->toContain('19 %')
        ->and($html480)->not->toContain('7 %');
});

it('F-03: pre-validates all SettlePaymentPlan credit notes before the first Stripe refund or credit note number is allocated', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Preflight Kunde', 'email' => 'preflight@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    [$plan, [$r1, $r2]] = reviewPlan($project, [
        ['amount' => 50_000, 'due' => '2026-08-01'],
        ['amount' => 50_000, 'due' => '2026-09-01'],
    ]);

    $inv1 = app(IssueInvoice::class)($r1, dispatchRender: false);
    $inv2 = app(IssueInvoice::class)($r2, dispatchRender: false);

    // r1 paid via test Stripe session (valid key), r2 paid via live Stripe session (missing live key -> fails preflight)
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_pre_r1', checkoutSessionId: 'cs_test_pre_r1');
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_pre_r2', checkoutSessionId: 'cs_live_pre_r2');

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_should_never_run', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'credit', 'amount' => 50_000],
        $r2->public_id => ['action' => 'credit', 'amount' => 50_000],
    ], $admin))->toThrow(ValidationException::class);

    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->count())->toBe(0)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0)
        ->and($plan->fresh()->isSettled())->toBeFalse();
});

it('F-04: allows crediting the complete open remainder after a multi-settlement Stripe partial failure or legacy NULL credit note using stored snapshot tax lines', function () {
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 f04');

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Rest Kunde', 'email' => 'rest@example.test']);
    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $installment = $invoice->installments()->sole();
    app(MarkInstallmentPaid::class)($installment, SettledVia::Stripe, '2026-12-10', 'pi_f04_s1', checkoutSessionId: 'cs_test_f04_s1');
    // Replace single settlement with two split Stripe settlements (150 € + 76 € = 226 €)
    StripeCheckoutSettlement::query()->where('payment_installment_id', $installment->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $installment->id,
        'session_id' => 'cs_test_f04_s1',
        'payment_intent_id' => 'pi_f04_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $installment->id,
        'session_id' => 'cs_test_f04_s2',
        'payment_intent_id' => 'pi_f04_s2',
        'amount' => 7_600,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    // Step 1: Full credit fails on settlement 2 -> GS-1 for 15_000 ct with credited_item_ids = null
    $fakeFail = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_f04_s1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'insufficient funds']]],
    ]);
    ApiRequestor::setHttpClient($fakeFail);

    expect(fn () => app(IssueCreditNote::class)(
        $invoice->fresh(),
        22_600,
        'Vollstorno',
        $admin,
        itemIds: $invoice->items->pluck('id')->all(),
    ))->toThrow(ValidationException::class);

    $gs1 = CreditNote::query()->where('invoice_id', $invoice->id)->sole();
    expect((int) $gs1->amount)->toBe(15_000)
        ->and($gs1->credited_item_ids)->toBeNull();

    // Freeze GS-1 snapshot so GS-2 MUST read GS-1's stored tax lines
    RenderCreditNoteJob::dispatchSync($gs1->fresh());
    $gs1->refresh();
    $gs1Snap = MergeDataSnapshot::stored($gs1->pdf_path)['creditNote'];

    // Step 2: Partial scalar (5_000 < remaining 7_600) is STILL refused (422)
    $fakeRemain = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_f04_s2', 'object' => 'refund', 'amount' => 7_600, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeRemain);

    expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 5_000, 'Halber Rest', $admin))
        ->toThrow(ValidationException::class);
    expect($fakeRemain->requests)->toBeEmpty();

    // Step 3: Complete open remainder (7_600 === remaining, closes invoice to 0) SUCCEEDS
    $gs2 = app(IssueCreditNote::class)($invoice->fresh(), 7_600, 'Offener Rest', $admin);
    expect((int) $gs2->amount)->toBe(7_600)
        ->and($fakeRemain->requests)->toHaveCount(1);

    RenderCreditNoteJob::dispatchSync($gs2->fresh());
    $gs2->refresh();
    $gs2Snap = MergeDataSnapshot::stored($gs2->pdf_path)['creditNote'];

    // Exact sum of GS-1 + GS-2 tax lines === original invoice tax lines (19%: 100,00 / 19,00; 7%: 100,00 / 7,00)
    $parseEuro = static fn (string $s): int => (int) round((float) str_replace(['.', ',', '€', "\u{00A0}", ' '], ['', '.', '', '', ''], $s) * 100);
    $sumByRate = [];
    foreach ([$gs1Snap['vatLines'], $gs2Snap['vatLines']] as $lines) {
        foreach ($lines as $line) {
            $sumByRate[$line['rate']] ??= ['net' => 0, 'vat' => 0];
            $sumByRate[$line['rate']]['net'] += $parseEuro($line['net']);
            $sumByRate[$line['rate']]['vat'] += $parseEuro($line['vat']);
        }
    }

    expect($sumByRate['19 %'])->toBe(['net' => 10_000, 'vat' => 1_900])
        ->and($sumByRate['7 %'])->toBe(['net' => 10_000, 'vat' => 700]);
});

it('F-05: reconciles net and VAT of multi-installment invoices without free items to the exact cent', function () {
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Rundung Kunde', 'email' => 'rundung@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    [, [$r1, $r2]] = reviewPlan($project, [
        ['amount' => 104, 'due' => '2026-08-01'],
        ['amount' => 104, 'due' => '2026-09-01'],
    ]);

    $invoice = app(IssueInvoice::class)->positions($contact, $project, [
        ['installment' => $r1, 'title' => 'Rate 1'],
        ['installment' => $r2, 'title' => 'Rate 2'],
    ], '2026-12-31', dispatchRender: false)->fresh(['items.installment', 'installments.plan.case']);

    $full = InvoiceFigures::forInvoice($invoice);
    $allIds = $invoice->items->pluck('id')->all();
    $selectedAll = InvoiceFigures::forItems($invoice, $allIds);
    $first = InvoiceFigures::forItems($invoice, [$allIds[0]]);
    $second = InvoiceFigures::forItems($invoice, [$allIds[1]]);

    expect($full->gross)->toBe(208)
        ->and($full->net)->toBe(175)
        ->and($full->vat)->toBe(33)
        ->and($selectedAll->net)->toBe($full->net)
        ->and($selectedAll->vat)->toBe($full->vat)
        ->and($first->net + $second->net)->toBe($full->net)
        ->and($first->vat + $second->vat)->toBe($full->vat);
});

it('F-06: rateCreditedAmount ignores credited free positions on #480 mixed invoices so deposit deduction stays intact', function () {
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Deposit Kunde', 'email' => 'deposit@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-F06-1',
        'status' => QuoteStatus::Draft,
    ]);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    [, [$r1, $r2]] = reviewPlan($project, [
        ['amount' => 35_700, 'due' => '2026-08-01', 'quote_id' => $quote->id],
        ['amount' => 83_300, 'due' => '2026-10-01', 'quote_id' => $quote->id],
    ]);

    $inv1 = app(IssueInvoice::class)->positions($contact, $project, [
        ['installment' => $r1, 'title' => 'Anzahlung'],
        ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700],
    ], '2026-12-31', dispatchRender: false);

    foreach ($inv1->fresh()->installments as $row) {
        app(MarkInstallmentPaid::class)($row, SettledVia::Transfer, '2026-08-21', 'UEB-F06');
    }

    $fotobuch = $inv1->fresh('items')->items->firstWhere('title', 'Fotobuch');
    app(IssueCreditNote::class)($inv1->fresh(), 21_400, 'Fotobuch zurück', itemIds: [$fotobuch->id]);

    expect(InvoiceFigures::rateCreditedAmount($inv1->fresh()))->toBe(0);

    $inv2 = app(IssueInvoice::class)($r2->fresh(), dispatchRender: false);
    $deposits = InvoiceFigures::deposits($inv2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv2->was_final)->toBeTrue()
        ->and($deposits)->toHaveCount(1)
        ->and($deposits->first()['figures']->gross)->toBe(35_700)
        ->and(QuoteDeviation::difference($r2->fresh()))->toBe(0)
        ->and($merge['deviation'])->toBe('');
});

it('PO Nachtrag: allows partial scalar amount on single-position single-rate invoice via API/MCP while keeping 422 on single-position mixed-rate installment invoice', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Single Pos', 'email' => 'singlepos@example.test']);

    // 1. Single position, single VAT rate (7 %) -> partial scalar via API & MCP works, PDF shows 7 % + title
    $singlePos7 = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Fotobuch Deluxe', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($singlePos7->installments()->sole(), SettledVia::Transfer, '2026-12-20', null);

    // 2. Single position, mixed VAT rates (1 installment from 19% + 7% quote) -> partial scalar stays 422
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $mixedQuote = mixedRateQuoteForReview($project, 'AN-SINGLE-MIX');
    [, [$r1]] = reviewPlan($project, [
        ['amount' => 50_000, 'due' => '2026-08-01', 'quote_id' => $mixedQuote->id],
        ['amount' => 122_500, 'due' => '2026-10-01', 'quote_id' => $mixedQuote->id],
    ]);
    $singlePosMixed = app(IssueInvoice::class)($r1, dispatchRender: false);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-05', 'UEB-SM');

    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('po-single', [Capability::ManageContracts->value])->plainTextToken;

    $okResp = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'po-single-7')
        ->postJson("/api/invoices/{$singlePos7->public_id}/credit-notes", [
            'amount' => 5_350,
            'reason' => 'Kulanz Nachlass',
        ])
        ->assertCreated();

    $cn7 = CreditNote::query()->where('public_id', $okResp->json('data.id'))->sole();
    $html7 = app(RenderInvoicePdf::class)->forCreditNote($cn7->fresh(['invoice.items', 'invoice.installments', 'invoice.contact']));
    expect($html7)->toContain('Fotobuch Deluxe')
        ->and($html7)->toContain('7 %')
        ->and($html7)->not->toContain('19 %');

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'po-single-mixed-422')
        ->postJson("/api/invoices/{$singlePosMixed->public_id}/credit-notes", [
            'amount' => 20_000,
            'reason' => 'Gemischte Einzelposition Teilbetrag',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');
});

it('N-02 part 1: reads pre-v0.27.2 credit note snapshots without vatLines or smallBusiness instead of falling back to live settings', function () {
    $contact = Contact::factory()->create(['name' => 'Legacy Snap', 'email' => 'legacysnap@example.test']);
    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, '2026-12-20', null);

    // Unfrozen legacy invoice (vat_mode = null, tax_lines = null) + pre-v0.27.2 snapshot without vatLines/smallBusiness
    $invoice->forceFill(['vat_mode' => null, 'vat_rate' => null, 'tax_lines' => null])->save();
    $cn = app(IssueCreditNote::class)($invoice->fresh(), 5_000, 'Alte Teilgutschrift');
    $pdfPath = "credit-notes/{$cn->tenant_id}/{$cn->public_id}.pdf";
    $cn->forceFill(['pdf_path' => $pdfPath])->save();

    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($pdfPath), json_encode([
        'creditNote' => [
            'number' => $cn->number,
            'date' => '20.12.2026',
            'net' => '42,02 €',
            'vatRate' => '19 %',
            'vat' => '7,98 €',
            'gross' => '50,00 €',
            'vatNote' => '',
        ],
    ], JSON_THROW_ON_ERROR));

    // Studio switches to Kleinunternehmer (0 %) afterwards; frozen pre-v0.27.2 snapshot must win
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);

    $figures = InvoiceFigures::forCreditNote($cn->fresh('invoice'));
    expect($figures->gross)->toBe(5_000)
        ->and($figures->net)->toBe(4_202)
        ->and($figures->vat)->toBe(798)
        ->and($figures->rate)->toBe(1900)
        ->and($figures->smallBusiness)->toBeFalse()
        ->and($figures->rates)->toBe([['rate' => 1900, 'net' => 4_202, 'vat' => 798]]);

    // Also verify legacy small-business snapshot (vatNote set, no vatLines, no smallBusiness bool) after switching to standard 19 %
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $pdfPathSb = "credit-notes/{$cn->tenant_id}/{$cn->public_id}-sb.pdf";
    $cn->forceFill(['pdf_path' => $pdfPathSb])->save();
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($pdfPathSb), json_encode([
        'creditNote' => [
            'number' => $cn->number,
            'date' => '20.12.2026',
            'net' => '50,00 €',
            'vatRate' => '0 %',
            'vat' => '0,00 €',
            'gross' => '50,00 €',
            'vatNote' => 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.',
        ],
    ], JSON_THROW_ON_ERROR));

    $sbFigures = InvoiceFigures::forCreditNote($cn->fresh('invoice'));
    expect($sbFigures->gross)->toBe(5_000)
        ->and($sbFigures->net)->toBe(5_000)
        ->and($sbFigures->vat)->toBe(0)
        ->and($sbFigures->smallBusiness)->toBeTrue()
        ->and($sbFigures->rates)->toBe([['rate' => 0, 'net' => 5_000, 'vat' => 0]]);
});

it('N-03: SettlePaymentPlan preflight fails before any Stripe refund or document number when a pending attempt exists for the same rate with a different amount or item selection', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Pending Mismatch', 'email' => 'pendingmismatch@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    [$plan, [$sr1, $sr2]] = reviewPlan($project, [
        ['amount' => 50_000, 'due' => '2026-08-01'],
        ['amount' => 50_000, 'due' => '2026-09-01'],
    ]);

    $inv1 = app(IssueInvoice::class)($sr1, dispatchRender: false);
    $inv2 = app(IssueInvoice::class)($sr2, dispatchRender: false);

    app(MarkInstallmentPaid::class)($sr1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_n03_sr1', checkoutSessionId: 'cs_test_n03_sr1');
    app(MarkInstallmentPaid::class)($sr2->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_n03_sr2', checkoutSessionId: 'cs_test_n03_sr2');

    $sr2Item = $inv2->fresh('items')->items->sole();
    $sr2Settlement = StripeCheckoutSettlement::query()->where('payment_installment_id', $sr2->id)->sole();

    // Hanging pending attempt on sr2 for 30_000 ct (300 €) from an earlier interrupted settlement
    CreditNoteRefundAttempt::query()->create([
        'request_token' => "settle:{$plan->public_id}:{$sr2->public_id}",
        'invoice_id' => $inv2->id,
        'refund_installment_id' => $sr2->id,
        'amount' => 30_000,
        'credited_item_ids' => [$sr2Item->id],
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $sr2Settlement->id,
            'session_id' => 'cs_test_n03_sr2',
            'payment_intent_id' => 'pi_n03_sr2',
            'amount' => 30_000,
            'step_key' => "settle:{$plan->public_id}:{$sr2->public_id}",
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_n03_must_not_run', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    // Retry with mismatched amount (50_000 instead of 30_000 on sr2) MUST fail in preflight BEFORE sr1 calls Stripe
    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $sr1->public_id => ['action' => 'credit', 'amount' => 50_000],
        $sr2->public_id => ['action' => 'credit', 'amount' => 50_000],
    ], $admin))->toThrow(ValidationException::class);

    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->count())->toBe(0)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0)
        ->and($plan->fresh()->isSettled())->toBeFalse();
});

it('N-05: reconciles the final 1-cent VAT rounding remainder even when the closing credit note carries credited_item_ids', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Cent Rest', 'email' => 'centrest@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    [$plan, [$r1]] = reviewPlan($project, [
        ['amount' => 100, 'due' => '2026-08-01'],
    ]);

    $inv = app(IssueInvoice::class)($r1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-02', 'UEB-N05');

    // Invoice: 1,00 € @ 19 % -> net = 84, vat = 16
    $full = InvoiceFigures::forInvoice($inv);
    expect($full->net)->toBe(84)->and($full->vat)->toBe(16);

    // Two partial scalar credit notes of 33 ct each -> net = 28, vat = 5 each (sum: 56 net, 10 vat)
    $cn1 = app(IssueCreditNote::class)($inv->fresh(), 33, 'Teil 1', $admin);
    $cn2 = app(IssueCreditNote::class)($inv->fresh(), 33, 'Teil 2', $admin);

    // Final 34 ct settled via SettlePaymentPlan (sets credited_item_ids = [$onlyItem->id]) -> must reconcile to net = 28, vat = 6
    app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'credit', 'amount' => 34],
    ], $admin);

    $cn3 = CreditNote::query()->where('invoice_id', $inv->id)->orderByDesc('id')->first();
    $f1 = InvoiceFigures::forCreditNote($cn1->fresh('invoice'));
    $f2 = InvoiceFigures::forCreditNote($cn2->fresh('invoice'));
    $f3 = InvoiceFigures::forCreditNote($cn3->fresh('invoice'));

    expect($cn3->credited_item_ids)->not->toBeNull()
        ->and($f3->net)->toBe(28)
        ->and($f3->vat)->toBe(6)
        ->and($f1->net + $f2->net + $f3->net)->toBe(84)
        ->and($f1->vat + $f2->vat + $f3->vat)->toBe(16);
});

it('N-06: persists credit_full_remainder on credit note drafts and displays the open remainder amount on /rechnungen', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Rest Entwurf', 'email' => 'restentwurf@example.test']);
    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, '2026-12-20', null);

    // Unallocated partial credit of 150 € leaves 76 € remainder on the 226 € invoice
    CreditNote::query()->create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-2026-901',
        'issued_at' => now(),
        'amount' => 15_000,
        'credited_item_ids' => null,
        'reason' => 'Altbestand',
    ]);

    // Save draft with credit_full_remainder = true
    $this->actingAs($admin, 'staff')
        ->put("/rechnungen/{$invoice->public_id}/gutschrift/entwurf", [
            'credit_full_remainder' => true,
            'taken' => [true, true],
            'reason' => 'Rest ausgleichen',
            'send' => true,
        ])
        ->assertRedirect();

    $draft = CreditNoteDraft::query()->where('invoice_id', $invoice->id)->sole();
    expect($draft->payload['credit_full_remainder'] ?? null)->toBeTrue();

    // /rechnungen lists the draft with the open remainder (7_600), NOT the full invoice amount (22_600)
    $props = $this->actingAs($admin, 'staff')
        ->get('/rechnungen')
        ->assertOk()
        ->viewData('page')['props'];

    $drafts = collect($props['creditNoteDrafts'])->keyBy('invoiceId');
    expect($drafts[$invoice->public_id]['amount'] ?? null)->toBe(7_600);
});

it('N-01: blocks position selection on mixed-VAT invoices after an unallocated credit note (UI, REST, MCP), allows exact remainder only, and refuses negative VAT buckets with 422', function () {
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 n01');

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'N01 Kunde', 'email' => 'n01@example.test']);
    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch A 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
            ['title' => 'Fotobuch B 7', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    // Total 279,50 € (119 € @ 19 %, 107 € @ 7 %, 53,50 € @ 7 %)
    $installment = $invoice->installments()->sole();
    app(MarkInstallmentPaid::class)($installment, SettledVia::Stripe, '2026-12-10', 'pi_n01_1', checkoutSessionId: 'cs_test_n01_1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $installment->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $installment->id,
        'session_id' => 'cs_test_n01_1',
        'payment_intent_id' => 'pi_n01_1',
        'amount' => 10_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $installment->id,
        'session_id' => 'cs_test_n01_2',
        'payment_intent_id' => 'pi_n01_2',
        'amount' => 17_950,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    // Step 1: Multi-settlement partial failure creates GS-1 (100,00 €, credited_item_ids = null)
    $fakeFail = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_n01_s1', 'object' => 'refund', 'amount' => 10_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]);
    ApiRequestor::setHttpClient($fakeFail);

    expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 27_950, 'Vollstorno', $admin, itemIds: $invoice->items->pluck('id')->all()))
        ->toThrow(ValidationException::class);

    $gs1 = CreditNote::query()->where('invoice_id', $invoice->id)->sole();
    RenderCreditNoteJob::dispatchSync($gs1->fresh());

    // Step 2: creditNoteForm marks remainderOnly = true
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($props['remainderOnly'] ?? null)->toBeTrue()
        ->and($props['canCreditFullRemainder'] ?? null)->toBeTrue();

    // Step 3: Selecting positions: [1] (119 € <= 179,50 €) MUST be rejected with 422 before Stripe across UI, REST & MCP
    $fakeBlocked = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeBlocked);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [1],
            'amount' => 11_900,
            'reason' => 'Nur Pos 1 nach Teilfehler',
        ])
        ->assertSessionHasErrors('positions');

    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('n01-api', [Capability::ManageContracts->value])->plainTextToken;

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'n01-pos-1-blocked')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'positions' => [1],
            'reason' => 'API Pos 1 nach Teilfehler',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');

    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
    $mcpBlocked = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $invoice->public_id,
        'positions' => [1],
        'reason' => 'MCP Pos 1 nach Teilfehler',
    ])]);
    expect($mcpBlocked->isError())->toBeTrue()
        ->and($fakeBlocked->requests)->toBeEmpty();

    // Step 4: Negative VAT bucket (e.g. corrupt prior snapshot over-claiming 19 % VAT) MUST fail 422 instead of silently falling back to share()
    $badInv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Pos 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Pos 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($badInv->installments()->sole(), SettledVia::Transfer, '2026-12-20', null);

    $badPrior = CreditNote::query()->create([
        'invoice_id' => $badInv->id,
        'number' => 'GS-2026-BAD1',
        'issued_at' => now(),
        'amount' => 15_000,
        'credited_item_ids' => null,
        'reason' => 'Überzogene 19 % Altgutschrift',
        'pdf_path' => 'credit-notes/test/bad-prior.pdf',
    ]);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor('credit-notes/test/bad-prior.pdf'), json_encode([
        'creditNote' => [
            'vatLines' => [
                ['rate' => '19 %', 'net' => '126,05 €', 'vat' => '23,95 €'],
            ],
            'smallBusiness' => false,
        ],
    ], JSON_THROW_ON_ERROR));

    expect(fn () => app(IssueCreditNote::class)($badInv->fresh(), 7_600, 'Rest nach Überbuchung', $admin))
        ->toThrow(ValidationException::class);
    expect(CreditNote::query()->where('invoice_id', $badInv->id)->count())->toBe(1);
});

it('N-02 part 2: refuses own credit notes with 422 before creating a note or calling Stripe when an imported paper credit note without tax lines exists', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Import Papier', 'email' => 'importpapier@example.test']);

    $imported = app(ImportInvoice::class)(
        [
            'number' => 'IMP-MIX-N02',
            'issued_on' => '2026-06-01',
            'paid_on' => '2026-06-05',
            'total' => 22_600,
            'tax_lines' => [
                ['rate' => 1900, 'net' => 10_000, 'vat' => 1_900],
                ['rate' => 700, 'net' => 10_000, 'vat' => 700],
            ],
            'items' => [
                ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
                ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
            ],
        ],
        $contact,
        null,
        null,
    );

    app(ImportCreditNote::class)($imported, [
        'number' => 'GS-IMP-PAPER-1',
        'issued_on' => '2026-06-10',
        'amount' => 10_700,
        'reason' => 'Papier-Gutschrift',
    ], null);

    // Attempting an own credit note (even for the exact complete remainder 11_900) MUST fail with 422 before creating any note
    expect(fn () => app(IssueCreditNote::class)($imported->fresh(), 11_900, 'Eigener Rest', $admin))
        ->toThrow(ValidationException::class, 'extern ausstellen und importieren');

    expect(CreditNote::query()->where('invoice_id', $imported->id)->count())->toBe(1);
});

it('N-04: SettlePaymentPlan retries after a multi-settlement Stripe partial failure by refunding only the missing delta, never over-refunds even >24h later, and blocks when prior refunds are unclear', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Delta Settle', 'email' => 'deltasettle@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    [$plan, [$r1]] = reviewPlan($project, [
        ['amount' => 22_610, 'due' => '2026-08-01'],
    ]);
    $inv = app(IssueInvoice::class)($r1, dispatchRender: false);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_n04_s1', checkoutSessionId: 'cs_test_n04_s1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_n04_s1',
        'payment_intent_id' => 'pi_n04_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_n04_s2',
        'payment_intent_id' => 'pi_n04_s2',
        'amount' => 7_610,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $decisions = [$r1->public_id => ['action' => 'credit', 'amount' => 22_610]];

    // Run 1: Settlement 1 (150,00 €) succeeds, Settlement 2 (76,10 €) fails with 402
    $run1 = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_n04_s1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]);
    ApiRequestor::setHttpClient($run1);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin))
        ->toThrow(ValidationException::class);

    expect($plan->fresh()->isSettled())->toBeFalse()
        ->and((int) CreditNote::query()->where('invoice_id', $inv->id)->sum('amount'))->toBe(15_000);

    // Run 2 (>24h later): refunds ONLY the missing delta (76,10 €) and closes the plan only once total === 226,10 €
    $this->travel(25)->hours();

    $run2 = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_n04_s2', 'object' => 'refund', 'amount' => 7_610, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($run2);

    $settled = app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin);

    expect($settled->isSettled())->toBeTrue()
        ->and($run2->requests)->toHaveCount(1)
        ->and((int) $run2->requests[0]['params']['amount'])->toBe(7_610)
        ->and((int) CreditNote::query()->where('invoice_id', $inv->id)->sum('amount'))->toBe(22_610);

    // Unclear prior refund state blocks settlement: nothing refunded, plan stays open
    $projectUnclear = ClientCase::factory()->create();
    $projectUnclear->attachContact($contact, CaseContactRole::Primary);
    [$planUnclear, [$ru1]] = reviewPlan($projectUnclear, [
        ['amount' => 20_000, 'due' => '2026-08-01'],
    ]);
    $invUnclear = app(IssueInvoice::class)($ru1, dispatchRender: false);
    app(MarkInstallmentPaid::class)($ru1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_n04_u1', checkoutSessionId: 'cs_test_n04_u1');
    CreditNote::query()->create([
        'invoice_id' => $invUnclear->id,
        'number' => 'GS-2026-UNC1',
        'issued_at' => now(),
        'amount' => 5_000,
        'credited_item_ids' => null,
        'refund_allocation_unclear' => true,
        'reason' => 'Unklare Altzahlung',
    ]);

    $fakeUnclear = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeUnclear);

    expect(fn () => app(SettlePaymentPlan::class)($planUnclear->fresh(), [
        $ru1->public_id => ['action' => 'credit', 'amount' => 15_000],
    ], $admin))->toThrow(ValidationException::class);

    expect($fakeUnclear->requests)->toBeEmpty()
        ->and($planUnclear->fresh()->isSettled())->toBeFalse();
});
