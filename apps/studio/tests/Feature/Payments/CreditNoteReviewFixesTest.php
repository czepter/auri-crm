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
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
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
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request as McpRequest;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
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
            ['title' => 'Reportage A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Reportage B', 'quantity' => 1, 'unit_price' => 9_000, 'vat_rate' => 1900],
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

    // 3. REST POST with positions: [2] credits Reportage B (10_710 ct) and stores internal item id
    $itemB = $invoice->items->sortBy('sort_order')->values()[1];
    $apiCredit = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f01-pos-2')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'positions' => [2],
            'reason' => 'Position 2 zurück',
        ])
        ->assertCreated();

    expect($apiCredit->json('data.amount'))->toBe(10_710)
        ->and(integerIdPaths($apiCredit->json()))->toBe([])
        ->and(CreditNote::query()->where('public_id', $apiCredit->json('data.id'))->sole()->credited_item_ids)->toBe([$itemB->id]);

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
        ['title' => 'Zusatzstunden', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900],
    ], '2026-12-31', dispatchRender: false);

    foreach ($inv1->fresh()->installments as $row) {
        app(MarkInstallmentPaid::class)($row, SettledVia::Transfer, '2026-08-21', 'UEB-F06');
    }

    $extra = $inv1->fresh('items')->items->firstWhere('title', 'Zusatzstunden');
    app(IssueCreditNote::class)($inv1->fresh(), 23_800, 'Zusatzstunden zurück', itemIds: [$extra->id]);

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
        ->assertJsonValidationErrors('amount');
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
    $cn->forceFill(['pdf_path' => $pdfPath, 'tax_lines' => null])->save();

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

    // Stripe reconciliation fails (unverifiable pending attempt) -> MUST fail BEFORE sr1 calls POST /v1/refunds
    $fake = new FakeStripeHttpClient([
        ['status' => 500, 'body' => ['error' => ['type' => 'api_error', 'message' => 'Stripe temporarily unavailable']]],
    ]);
    ApiRequestor::setHttpClient($fake);

    // Retry with mismatched amount (50_000 instead of 30_000 on sr2) MUST fail BEFORE sr1 refunds at Stripe
    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $sr1->public_id => ['action' => 'credit', 'amount' => 50_000],
        $sr2->public_id => ['action' => 'credit', 'amount' => 50_000],
    ], $admin))->toThrow(ValidationException::class);

    $refundPosts = array_values(array_filter($fake->requests, fn (array $req) => $req['method'] === 'post'));
    expect($refundPosts)->toBeEmpty()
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

    expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 27_950, 'Vollstorno', $admin))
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

it('R-01 (criteria 1 & 3): refuses mixed-VAT remainder with 422 before document or Stripe when prior credit note has a pre-v0.27.2 mixed-VAT snapshot (UI, preview, REST, MCP, without_stripe_refund)', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'R01 Legacy Mix', 'email' => 'r01legacymix@example.test']);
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

    app(MarkInstallmentPaid::class)(
        $invoice->installments()->sole(),
        SettledVia::Stripe,
        '2026-12-10',
        'pi_r01_legacy',
        checkoutSessionId: 'cs_test_r01_legacy',
    );

    // Pre-v0.27.2 mixed-VAT snapshot: combined net (44,25 €) + combined vat (5,75 €) = 50,00 €, single vatRate "19 %" (does not match 5,75 €!)
    $prior = CreditNote::query()->create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-2025-MIX01',
        'issued_at' => now()->subMonths(6),
        'amount' => 5_000,
        'credited_item_ids' => null,
        'reason' => 'Alte Mischsatz-Gutschrift',
        'pdf_path' => 'credit-notes/test/r01-legacy-mixed.pdf',
    ]);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor('credit-notes/test/r01-legacy-mixed.pdf'), json_encode([
        'creditNote' => [
            'net' => '44,25 €',
            'vatRate' => '19 %',
            'vat' => '5,75 €',
            'gross' => '50,00 €',
            'vatNote' => '',
        ],
    ], JSON_THROW_ON_ERROR));

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    // UI form exposes honest blocked message for own invoice (no unavailable import promised)
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($props['ownCreditBlockedMessage'] ?? '')->toContain('in Auri nicht möglich')
        ->and($props['ownCreditBlockedMessage'] ?? '')->toContain('außerhalb von Auri');

    // Preview refuses with 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/gutschrift/vorschau", [
            'amount' => 17_600,
            'reason' => 'Rest Vorschau',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // UI submit refuses full remainder (with and without_stripe_refund) before document or Stripe
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 17_600,
            'reason' => 'Rest UI',
        ])
        ->assertSessionHasErrors('amount');

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 17_600,
            'reason' => 'Rest UI ohne Stripe',
            'without_stripe_refund' => true,
        ])
        ->assertSessionHasErrors('amount');

    // REST API refuses full remainder and without_stripe_refund with message naming external path
    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('r01-api', [Capability::ManageContracts->value])->plainTextToken;

    $apiRes = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'r01-api-full')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 17_600,
            'reason' => 'Rest API',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');
    expect($apiRes->json('errors.amount.0'))->toContain('in Auri nicht möglich');

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'r01-api-skip')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 17_600,
            'reason' => 'Rest API ohne Stripe',
            'without_stripe_refund' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // MCP refuses with error text naming external path
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
    $mcpRes = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $invoice->public_id,
        'amount' => 17_600,
        'reason' => 'Rest MCP',
        'without_stripe_refund' => true,
    ])]);
    expect($mcpRes->isError())->toBeTrue()
        ->and((string) $mcpRes->content())->toContain('in Auri nicht möglich');

    // Zero Stripe calls, zero new credit notes, zero number counters allocated, existing prior note untouched
    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $invoice->id)->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0)
        ->and($prior->fresh()->amount)->toBe(5_000)
        ->and($prior->fresh()->number)->toBe('GS-2025-MIX01');
});

it('R-01 (criteria 1, 2, 3 & 4): refuses mixed-VAT remainder when prior unallocated credit note has missing snapshot (including SettlePaymentPlan preflight), while leaving single-rate invoices unaffected', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'R01 Missing Snap', 'email' => 'r01missing@example.test']);

    // Case A: Mixed-VAT invoice with prior unallocated credit note whose snapshot is missing (pdf_path = null AND pdf_path without .json)
    foreach ([null, 'credit-notes/test/missing-file.pdf'] as $pdfPath) {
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
        app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Stripe, '2026-12-10', 'pi_r01_miss_'.($pdfPath === null ? 'null' : 'file'), checkoutSessionId: 'cs_test_r01_miss_'.($pdfPath === null ? 'null' : 'file'));

        CreditNote::query()->create([
            'invoice_id' => $invoice->id,
            'number' => 'GS-2026-MISS-'.($pdfPath === null ? '1' : '2'),
            'issued_at' => now()->subDays(5),
            'amount' => 5_000,
            'credited_item_ids' => null,
            'reason' => 'Ohne Snapshot',
            'pdf_path' => $pdfPath,
        ]);

        $fake = new FakeStripeHttpClient([]);
        ApiRequestor::setHttpClient($fake);

        expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 17_600, 'Rest', $admin))
            ->toThrow(ValidationException::class, 'in Auri nicht möglich');
        expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 17_600, 'Rest ohne Stripe', $admin, skipStripeRefund: true))
            ->toThrow(ValidationException::class, 'in Auri nicht möglich');

        expect($fake->requests)->toBeEmpty()
            ->and(CreditNote::query()->where('invoice_id', $invoice->id)->count())->toBe(1)
            ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0);
    }

    // Case B (Criterion 2): SettlePaymentPlan preflight blocks BEFORE refunding an earlier clean Stripe rate on the same plan
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $mixedQuote = mixedRateQuoteForReview($project, 'AN-R01-SET');

    [$plan, [$r0, $r1]] = reviewPlan($project, [
        ['amount' => 50_000, 'quote_id' => $mixedQuote->id, 'due' => '2026-08-01'],
        ['amount' => 22_600, 'quote_id' => $mixedQuote->id, 'due' => '2026-09-01'],
    ]);

    $inv0 = app(IssueInvoice::class)($r0, dispatchRender: false);
    $inv1 = app(IssueInvoice::class)($r1, dispatchRender: false);
    app(MarkInstallmentPaid::class)($r0->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_r01_set_r0', checkoutSessionId: 'cs_test_r01_set_r0');
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_r01_set_r1', checkoutSessionId: 'cs_test_r01_set_r1');

    // Prior unallocated credit note without snapshot on inv1
    CreditNote::query()->create([
        'invoice_id' => $inv1->id,
        'number' => 'GS-2026-SET-MISS',
        'issued_at' => now()->subDays(2),
        'amount' => 5_000,
        'credited_item_ids' => null,
        'reason' => 'Alt ohne Snapshot',
        'pdf_path' => null,
    ]);

    $fakeSettle = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_r01_must_not_run', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeSettle);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $r0->public_id => ['action' => 'credit', 'amount' => 50_000],
        $r1->public_id => ['action' => 'credit', 'amount' => 17_600],
    ], $admin))->toThrow(ValidationException::class, 'in Auri nicht möglich');

    expect($fakeSettle->requests)->toBeEmpty()
        ->and(CreditNote::query()->whereIn('invoice_id', [$inv0->id, $inv1->id])->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0)
        ->and($plan->fresh()->isSettled())->toBeFalse();

    // Case C (Criterion 4): Single-rate invoice with missing snapshot on prior unallocated credit note STILL succeeds; prior note stays untouched
    $singleInv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Zusatz 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($singleInv->installments()->sole(), SettledVia::Transfer, '2026-12-10', null);

    $singlePrior = CreditNote::query()->create([
        'invoice_id' => $singleInv->id,
        'number' => 'GS-2026-SGL-1',
        'issued_at' => now()->subDays(2),
        'amount' => 5_000,
        'credited_item_ids' => null,
        'reason' => 'Einzelsatz ohne Snapshot',
        'pdf_path' => null,
    ]);

    $singleRest = app(IssueCreditNote::class)($singleInv->fresh(), 18_800, 'Rest Einzelsatz', $admin);
    expect((int) $singleRest->amount)->toBe(18_800)
        ->and($singlePrior->fresh()->amount)->toBe(5_000)
        ->and($singlePrior->fresh()->number)->toBe('GS-2026-SGL-1');
});

it('R-02: reconcilePendingAttempts preserves credited_item_ids on partially-succeeded settle attempts so combined mixed-VAT settlement resumes without 422', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'R02 Reconcile', 'email' => 'r02reconcile@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $mixedQuote = mixedRateQuoteForReview($project, 'AN-R02');

    [$plan, [$r0, $r1]] = reviewPlan($project, [
        ['amount' => 10_000, 'quote_id' => $mixedQuote->id, 'due' => '2026-08-01'],
        ['amount' => 22_610, 'quote_id' => $mixedQuote->id, 'due' => '2026-09-01'],
    ]);

    // Pay both rates via Stripe, then issue combined invoice covering BOTH r0 and r1
    app(MarkInstallmentPaid::class)($r0->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_r02_r0', checkoutSessionId: 'cs_test_r02_r0');
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_r02_r1_s1', checkoutSessionId: 'cs_test_r02_r1_s1');
    $inv = app(IssueInvoice::class)([$r0->fresh(), $r1->fresh()], dispatchRender: false)->fresh(['installments', 'items']);
    expect((int) $r0->fresh()->paid_amount)->toBe(10_000)
        ->and((int) $r1->fresh()->paid_amount)->toBe(22_610);
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->delete();

    $s1 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_r02_r1_s1',
        'payment_intent_id' => 'pi_r02_r1_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    $s2 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_r02_r1_s2',
        'payment_intent_id' => 'pi_r02_r1_s2',
        'amount' => 7_610,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $r1Item = $inv->items->firstWhere('payment_installment_id', $r1->id);
    $r1SettleKey = "settle:{$plan->public_id}:{$r1->public_id}";

    // Hanging pending attempt from a worker crash after step 1 (150 €) succeeded and before step 2 (50 €) executed
    CreditNoteRefundAttempt::query()->create([
        'invoice_id' => $inv->id,
        'refund_installment_id' => $r1->id,
        'request_token' => $r1SettleKey,
        'amount' => 20_000,
        'credited_item_ids' => [$r1Item->id],
        'status' => 'pending',
        'steps' => [
            [
                'settlement_id' => $s1->id,
                'session_id' => 'cs_test_r02_r1_s1',
                'payment_intent_id' => 'pi_r02_r1_s1',
                'amount' => 15_000,
                'step_key' => $r1SettleKey.':0',
                'status' => 'succeeded',
                'stripe_refund_id' => 're_r02_r1_s1',
            ],
            [
                'settlement_id' => $s2->id,
                'session_id' => 'cs_test_r02_r1_s2',
                'payment_intent_id' => 'pi_r02_r1_s2',
                'amount' => 5_000,
                'step_key' => $r1SettleKey.':1',
                'status' => 'pending',
                'stripe_refund_id' => null,
            ],
        ],
    ]);

    // When SettlePaymentPlan runs for r0 (100 €) and r1 (200 €):
    // 1. r0's IssueCreditNote reconciles r1's pending attempt -> checks Stripe for pi_r02_r1_s2 (empty), finalizes 150 € WITH credited_item_ids = [$r1Item->id]!
    // 2. r0 refunds 100 €
    // 3. r1 refunds the missing 50 € delta (:part:2) -> plan closes cleanly!
    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_r02_r0', 'object' => 'refund', 'amount' => 10_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_r02_r1_s2', 'object' => 'refund', 'amount' => 5_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
        $r0->public_id => ['action' => 'credit', 'amount' => 10_000],
        $r1->public_id => ['action' => 'credit', 'amount' => 20_000],
    ], $admin);

    $reconciledNote = CreditNote::query()->where('settlement_key', $r1SettleKey)->sole();

    expect($settled->isSettled())->toBeTrue()
        ->and($reconciledNote->credited_item_ids)->toBe([$r1Item->id])
        ->and((int) CreditNote::query()->where('invoice_id', $inv->id)->sum('amount'))->toBe(30_000);
});

it('R-03: SettlePaymentPlan refuses when an installment has undocumented Stripe refunded_amount even if another installment on the same invoice has documented credit notes', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'R03 Mask', 'email' => 'r03mask@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    [$plan, [$r1, $r2]] = reviewPlan($project, [
        ['amount' => 50_000, 'due' => '2026-08-01'],
        ['amount' => 50_000, 'due' => '2026-09-01'],
    ]);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_r03_r1', checkoutSessionId: 'cs_test_r03_r1');
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_r03_r2', checkoutSessionId: 'cs_test_r03_r2');
    $inv = app(IssueInvoice::class)([$r1->fresh(), $r2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);
    expect((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and((int) $r2->fresh()->paid_amount)->toBe(50_000);

    $r1Item = $inv->items->firstWhere('payment_installment_id', $r1->id);

    // r1 is cleanly refunded & documented (500 €)
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->update(['refunded_amount' => 50_000]);
    CreditNote::query()->create([
        'invoice_id' => $inv->id,
        'number' => 'GS-2026-R03-1',
        'issued_at' => now()->subDays(2),
        'amount' => 50_000,
        'credited_item_ids' => [$r1Item->id],
        'stripe_refund_id' => 're_r03_r1',
        'settlement_key' => "settle:{$plan->public_id}:{$r1->public_id}",
        'reason' => 'Rate 1 erstattet',
    ]);

    // r2 has 200 € refunded at Stripe WITHOUT any credit note documenting it (300 € Stripe balance still unrefunded)
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r2->id)->update(['refunded_amount' => 20_000]);

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_r03_must_not_run', 'object' => 'refund', 'amount' => 30_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'credit', 'amount' => 50_000],
        $r2->public_id => ['action' => 'credit', 'amount' => 30_000],
    ], $admin))->toThrow(ValidationException::class);

    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(1)
        ->and($plan->fresh()->isSettled())->toBeFalse();
});

it('R-04: reconciles 1-cent VAT rounding when a settle delta completes one position on a combined invoice', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'R04 Rounding', 'email' => 'r04rounding@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $mixedQuote = mixedRateQuoteForReview($project, 'AN-R04');

    [$plan, [$r1, $r2Open]] = reviewPlan($project, [
        ['amount' => 22_610, 'quote_id' => $mixedQuote->id, 'due' => '2026-08-01'],
        ['amount' => 149_890, 'quote_id' => $mixedQuote->id, 'due' => '2026-10-01'],
    ]);

    // Combined invoice: r1 (226,10 € mixed 19%/7%) + free position (100 € net @ 19 % = 119,00 € gross) -> total 345,10 €
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_r04_s1', checkoutSessionId: 'cs_test_r04_s1');
    $inv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: $project,
        positions: [
            ['title' => 'Rate 1', 'installment' => $r1->fresh()],
            ['title' => 'Zusatzleistung 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $freeInstallment = $inv->installments->firstWhere('id', '!=', $r1->id);
    $freeInstallment->update([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_amount' => 11_900,
        'paid_on' => '2026-08-03',
        'settled_via' => SettledVia::Transfer,
    ]);

    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_r04_s1',
        'payment_intent_id' => 'pi_r04_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_r04_s2',
        'payment_intent_id' => 'pi_r04_s2',
        'amount' => 7_610,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $decisions = [$r1->public_id => ['action' => 'credit', 'amount' => 22_610]];

    // Run 1: Settlement 1 (150 €) succeeds, Settlement 2 (76,10 €) fails -> GS-1 (150 €)
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_r04_s1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]));
    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin))
        ->toThrow(ValidationException::class);

    // Run 2: Settlement 2 (76,10 €) succeeds -> GS-2 completes position 1 (r1) while free position (119 €) is still open
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_r04_s2', 'object' => 'refund', 'amount' => 7_610, 'status' => 'succeeded']],
    ]));
    $settled = app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin);
    expect($settled->isSettled())->toBeTrue();

    // Verify GS-1 + GS-2 match position 1's exact net & VAT (0 cent drift!)
    $r1Item = $inv->items->firstWhere('payment_installment_id', $r1->id);
    $freeItem = $inv->items->firstWhere('payment_installment_id', null);
    $pos1Figures = InvoiceFigures::forItems($inv->fresh('items'), [$r1Item->id]);

    $notes = CreditNote::query()->where('invoice_id', $inv->id)->orderBy('id')->get();
    expect($notes)->toHaveCount(2);

    $f1 = InvoiceFigures::forCreditNote($notes[0]->fresh('invoice'));
    $f2 = InvoiceFigures::forCreditNote($notes[1]->fresh('invoice'));

    expect($f1->net + $f2->net)->toBe($pos1Figures->net)
        ->and($f1->vat + $f2->vat)->toBe($pos1Figures->vat)
        ->and($f1->gross + $f2->gross)->toBe($pos1Figures->gross);

    // Crediting the complete open remainder (free position 119 €) via GS-3 sums cent-exact to the full invoice
    $gs3 = app(IssueCreditNote::class)($inv->fresh(), 11_900, 'Freie Position', $admin, skipStripeRefund: true);
    $f3 = InvoiceFigures::forCreditNote($gs3->fresh('invoice'));
    $full = InvoiceFigures::forInvoice($inv->fresh('items'));

    expect($f1->net + $f2->net + $f3->net)->toBe($full->net)
        ->and($f1->vat + $f2->vat + $f3->vat)->toBe($full->vat)
        ->and($f1->gross + $f2->gross + $f3->gross)->toBe($full->gross);
});

it('R-05: MCP save_credit_note_draft schema exposes positions and credit_full_remainder and persists them', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'R05 MCP', 'email' => 'r05mcp@example.test']);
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

    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'save_credit_note_draft'));
    $inputSchema = $tool->toArray()['inputSchema']['properties'] ?? [];

    expect($inputSchema)->toHaveKey('positions')
        ->and($inputSchema)->toHaveKey('credit_full_remainder')
        ->and($inputSchema['positions']['type'] ?? null)->toBe('array')
        ->and($inputSchema['credit_full_remainder']['type'] ?? null)->toBe('boolean');

    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('r05-api', [Capability::ManageContracts->value])->plainTextToken;
    request()->headers->set('Authorization', $bearer);

    $res = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $invoice->public_id,
        'positions' => [1],
        'credit_full_remainder' => true,
        'reason' => 'MCP Entwurf',
    ])]);

    expect($res->getStructuredContent()['draft']['positions'] ?? null)->toBe([1])
        ->and($res->getStructuredContent()['draft']['credit_full_remainder'] ?? null)->toBeTrue();
    $draft = CreditNoteDraft::query()->where('invoice_id', $invoice->id)->sole();
    expect($draft->payload['positions'] ?? null)->toBe([1])
        ->and($draft->payload['credit_full_remainder'] ?? null)->toBeTrue();
});

it('S-01: own mixed-VAT invoice refuses without promising import, while imported mixed-VAT invoice keeps the external-import hint and accepts ImportCreditNote', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'S01 Kunde', 'email' => 's01@example.test']);

    // Part A: Own mixed-VAT invoice with unprovable prior snapshot
    $ownInvoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($ownInvoice->installments()->sole(), SettledVia::Transfer, '2026-12-10', null);

    CreditNote::query()->create([
        'invoice_id' => $ownInvoice->id,
        'number' => 'GS-2025-S01-OWN',
        'issued_at' => now()->subDays(5),
        'amount' => 5_000,
        'credited_item_ids' => null,
        'reason' => 'Alt ohne Snapshot',
        'pdf_path' => null,
    ]);

    $ownProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$ownInvoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($ownProps['ownCreditBlockedMessage'] ?? '')->toContain('in Auri nicht möglich')
        ->and($ownProps['ownCreditBlockedMessage'] ?? '')->toContain('außerhalb von Auri')
        ->and(mb_strtolower((string) ($ownProps['ownCreditBlockedMessage'] ?? '')))->not->toContain('importieren');

    try {
        app(IssueCreditNote::class)($ownInvoice->fresh(), 17_600, 'Rest Eigen', $admin);
        $this->fail('Expected ValidationException for own mixed-VAT invoice');
    } catch (ValidationException $e) {
        $msg = (string) ($e->errors()['amount'][0] ?? '');
        expect($msg)->toContain('in Auri nicht möglich')
            ->and($msg)->toContain('außerhalb von Auri')
            ->and(mb_strtolower($msg))->not->toContain('importieren');
    }

    // Even if an own invoice carries an imported paper credit note row, its 422 message MUST NOT promise import
    $ownPaperInv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($ownPaperInv->installments()->sole(), SettledVia::Transfer, '2026-12-10', null);
    CreditNote::query()->forceCreate([
        'tenant_id' => $ownPaperInv->tenant_id,
        'invoice_id' => $ownPaperInv->id,
        'number' => 'GS-PAPER-ON-OWN',
        'issued_at' => now()->subDays(2),
        'imported_at' => now()->subDays(2),
        'amount' => 5_000,
        'reason' => 'Inkonsistenter Altbeleg',
    ]);

    try {
        app(IssueCreditNote::class)($ownPaperInv->fresh(), 6_900, 'Rest Papier Eigen', $admin);
        $this->fail('Expected ValidationException for own invoice with imported paper credit note');
    } catch (ValidationException $e) {
        $msg = (string) ($e->errors()['amount'][0] ?? '');
        expect($msg)->toContain('in Auri nicht möglich')
            ->and($msg)->toContain('außerhalb von Auri')
            ->and(mb_strtolower($msg))->not->toContain('importieren');
    }

    // Part B: Imported mixed-VAT invoice with an own partial credit note lacking a snapshot keeps the external-import hint
    $imported = app(ImportInvoice::class)(
        [
            'number' => 'IMP-S01-MIX',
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

    CreditNote::query()->create([
        'invoice_id' => $imported->id,
        'number' => 'GS-2026-S01-IMP-OWN',
        'issued_at' => now()->subDays(3),
        'amount' => 5_000,
        'credited_item_ids' => null,
        'reason' => 'Eigene ohne Snapshot auf Import',
        'pdf_path' => null,
    ]);

    $impProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$imported->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($impProps['ownCreditBlockedMessage'] ?? '')->toContain('extern ausstellen und importieren');

    expect(fn () => app(IssueCreditNote::class)($imported->fresh(), 17_600, 'Rest Import', $admin))
        ->toThrow(ValidationException::class, 'extern ausstellen und importieren');

    // And the promised external import actually works on the imported invoice
    $importedCredit = app(ImportCreditNote::class)($imported->fresh(), [
        'number' => 'GS-EXT-S01-1',
        'issued_on' => '2026-06-15',
        'amount' => 17_600,
        'reason' => 'Externe Restgutschrift',
    ], null);
    expect((int) $importedCredit->amount)->toBe(17_600);
});

it('S-02: SettlePaymentPlan :part:2 and position-based credit notes refuse with 422 before Stripe or numbering when an earlier position-bound credit note has a contradictory or missing snapshot', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'S02 Kunde', 'email' => 's02@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $mixedQuote = mixedRateQuoteForReview($project, 'AN-S02');

    [$plan, [$r1]] = reviewPlan($project, [
        ['amount' => 22_610, 'quote_id' => $mixedQuote->id, 'due' => '2026-08-01'],
    ]);
    $inv = app(IssueInvoice::class)($r1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_s02_s1', checkoutSessionId: 'cs_test_s02_s1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_s02_s1',
        'payment_intent_id' => 'pi_s02_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_s02_s2',
        'payment_intent_id' => 'pi_s02_s2',
        'amount' => 7_610,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $decisions = [$r1->public_id => ['action' => 'credit', 'amount' => 22_610]];

    // Run 1: partial failure creates GS-1 (150,00 €, credited_item_ids = [$r1Item->id])
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_s02_s1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]));
    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin))
        ->toThrow(ValidationException::class);

    $gs1 = CreditNote::query()->where('invoice_id', $inv->id)->sole();
    $counterBefore = NumberCounter::where('document_type', DocumentType::CreditNote->value)->count();

    // Case A: Legacy row (tax_lines = null) with contradictory snapshot on GS-1 (7 % VAT 140,19 / 9,81 exceeds r1's 7 % bucket 65,42 / 4,58)
    $gs1->forceFill(['tax_lines' => null])->save();
    $snapPath = MergeDataSnapshot::pathFor((string) $gs1->pdf_path);
    Storage::disk('documents')->put($snapPath, json_encode([
        'creditNote' => [
            'vatLines' => [
                ['rate' => '7 %', 'net' => '140,19 €', 'vat' => '9,81 €'],
            ],
            'smallBusiness' => false,
        ],
    ], JSON_THROW_ON_ERROR));

    $fakeCorrupt = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_s02_must_not_run_a', 'object' => 'refund', 'amount' => 7_610, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeCorrupt);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin))
        ->toThrow(ValidationException::class);
    expect($fakeCorrupt->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe($counterBefore)
        ->and($plan->fresh()->isSettled())->toBeFalse();

    // Case B: Missing .json snapshot file despite pdf_path being set
    Storage::disk('documents')->delete($snapPath);

    $fakeMissing = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_s02_must_not_run_b', 'object' => 'refund', 'amount' => 7_610, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeMissing);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin))
        ->toThrow(ValidationException::class);
    expect($fakeMissing->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe($counterBefore)
        ->and($plan->fresh()->isSettled())->toBeFalse();
});

it('S-03: refuses pre-v0.27.2 legacy snapshots without vatLines on mixed-VAT invoices even when combined VAT sits within 1 cent of a single-rate calculation, while leaving single-rate invoices unaffected', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'S03 Legacy', 'email' => 's03legacy@example.test']);

    // Mixed-VAT invoice: 1.000,00 € net @ 19 % (1.190,00 €) + 10,00 € net @ 7 % (10,70 €) = 1.200,70 €
    $mixedInv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900],
            ['title' => 'Abzug 7', 'quantity' => 1, 'unit_price' => 1_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($mixedInv->installments()->sole(), SettledVia::Stripe, '2026-12-10', 'pi_s03_mix', checkoutSessionId: 'cs_test_s03_mix');

    // Pre-v0.27.2 snapshot without vatLines: 10,00 € split 8,41 € net + 1,59 € vat @ "19 %" (within 1 ct of pure 19 %: 8,40 / 1,60!)
    CreditNote::query()->create([
        'invoice_id' => $mixedInv->id,
        'number' => 'GS-2025-S03-MIX',
        'issued_at' => now()->subMonths(4),
        'amount' => 1_000,
        'credited_item_ids' => null,
        'reason' => 'Vor-v0.27.2 Mischsatz 1-Cent-Randfall',
        'pdf_path' => 'credit-notes/test/s03-legacy-1ct.pdf',
    ]);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor('credit-notes/test/s03-legacy-1ct.pdf'), json_encode([
        'creditNote' => [
            'net' => '8,41 €',
            'vatRate' => '19 %',
            'vat' => '1,59 €',
            'gross' => '10,00 €',
            'vatNote' => '',
        ],
    ], JSON_THROW_ON_ERROR));

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    expect(fn () => app(IssueCreditNote::class)($mixedInv->fresh(), 119_070, 'Rest Mischsatz', $admin))
        ->toThrow(ValidationException::class);
    expect(fn () => app(IssueCreditNote::class)($mixedInv->fresh(), 119_070, 'Rest Mischsatz ohne Stripe', $admin, skipStripeRefund: true))
        ->toThrow(ValidationException::class);

    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $mixedInv->id)->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0);

    // Single-rate invoice with pre-v0.27.2 snapshot without vatLines STILL works cleanly
    $singleInv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($singleInv->installments()->sole(), SettledVia::Transfer, '2026-12-10', null);

    CreditNote::query()->create([
        'invoice_id' => $singleInv->id,
        'number' => 'GS-2025-S03-SGL',
        'issued_at' => now()->subMonths(4),
        'amount' => 1_000,
        'credited_item_ids' => null,
        'reason' => 'Vor-v0.27.2 Einzelsatz',
        'pdf_path' => 'credit-notes/test/s03-legacy-single.pdf',
    ]);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor('credit-notes/test/s03-legacy-single.pdf'), json_encode([
        'creditNote' => [
            'net' => '8,40 €',
            'vatRate' => '19 %',
            'vat' => '1,60 €',
            'gross' => '10,00 €',
            'vatNote' => '',
        ],
    ], JSON_THROW_ON_ERROR));

    $singleRest = app(IssueCreditNote::class)($singleInv->fresh(), 118_000, 'Rest Einzelsatz', $admin);
    expect((int) $singleRest->amount)->toBe(118_000);
});

it('T-01 Case A (async queue / Bus::fake): SettlePaymentPlan on combined mixed-VAT invoice settles k1 partial and k2 full without 422 before RenderCreditNoteJob runs', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'T01A Kunde', 'email' => 't01a@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $mixedQuote = mixedRateQuoteForReview($project, 'AN-T01A');

    [$plan, [$k1, $k2]] = reviewPlan($project, [
        ['amount' => 50_000, 'quote_id' => $mixedQuote->id, 'due' => '2026-08-01'],
        ['amount' => 50_000, 'quote_id' => $mixedQuote->id, 'due' => '2026-09-01'],
    ]);

    app(MarkInstallmentPaid::class)($k1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_t01a_k1', checkoutSessionId: 'cs_test_t01a_k1');
    app(MarkInstallmentPaid::class)($k2->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_t01a_k2', checkoutSessionId: 'cs_test_t01a_k2');
    $inv = app(IssueInvoice::class)([$k1->fresh(), $k2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_t01a_k1', 'object' => 'refund', 'amount' => 30_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_t01a_k2', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
        $k1->public_id => ['action' => 'credit', 'amount' => 30_000],
        $k2->public_id => ['action' => 'credit', 'amount' => 50_000],
    ], $admin);

    $notes = CreditNote::query()->where('invoice_id', $inv->id)->orderBy('id')->get();

    expect($settled->isSettled())->toBeTrue()
        ->and($fake->requests)->toHaveCount(2)
        ->and($notes)->toHaveCount(2)
        ->and($notes[0]->pdf_path)->toBeNull()
        ->and($notes[1]->pdf_path)->toBeNull()
        ->and($notes[0]->tax_lines)->not->toBeEmpty()
        ->and($notes[1]->tax_lines)->not->toBeEmpty();

    Bus::assertDispatchedTimes(RenderCreditNoteJob::class, 2);
});

it('T-01 Case B, immediate :part:2 retry, and Gotenberg outage (Bus::fake): R-02 reconcile and immediate partial retry succeed without RenderCreditNoteJob having run', function () {
    Bus::fake([RenderCreditNoteJob::class]);
    $this->mock(GotenbergClient::class)
        ->shouldReceive('htmlToPdf')
        ->andThrow(new RuntimeException('Gotenberg unavailable'));

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'T01B Kunde', 'email' => 't01b@example.test']);

    // Part 1: R-02 reconcile under async queue (RenderCreditNoteJob never runs)
    $projectB = ClientCase::factory()->create();
    $projectB->attachContact($contact, CaseContactRole::Primary);
    $quoteB = mixedRateQuoteForReview($projectB, 'AN-T01B');

    [$planB, [$r0, $r1]] = reviewPlan($projectB, [
        ['amount' => 10_000, 'quote_id' => $quoteB->id, 'due' => '2026-08-01'],
        ['amount' => 22_610, 'quote_id' => $quoteB->id, 'due' => '2026-09-01'],
    ]);

    app(MarkInstallmentPaid::class)($r0->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_t01b_r0', checkoutSessionId: 'cs_test_t01b_r0');
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_t01b_r1_s1', checkoutSessionId: 'cs_test_t01b_r1_s1');
    $invB = app(IssueInvoice::class)([$r0->fresh(), $r1->fresh()], dispatchRender: false)->fresh(['installments', 'items']);
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->delete();

    $s1 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_t01b_r1_s1',
        'payment_intent_id' => 'pi_t01b_r1_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    $s2 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_t01b_r1_s2',
        'payment_intent_id' => 'pi_t01b_r1_s2',
        'amount' => 7_610,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $r1Item = $invB->items->firstWhere('payment_installment_id', $r1->id);
    $r1Key = "settle:{$planB->public_id}:{$r1->public_id}";
    CreditNoteRefundAttempt::query()->create([
        'invoice_id' => $invB->id,
        'refund_installment_id' => $r1->id,
        'request_token' => $r1Key,
        'amount' => 20_000,
        'credited_item_ids' => [$r1Item->id],
        'status' => 'pending',
        'steps' => [
            [
                'settlement_id' => $s1->id,
                'session_id' => 'cs_test_t01b_r1_s1',
                'payment_intent_id' => 'pi_t01b_r1_s1',
                'amount' => 15_000,
                'step_key' => $r1Key.':0',
                'status' => 'succeeded',
                'stripe_refund_id' => 're_t01b_r1_s1',
            ],
            [
                'settlement_id' => $s2->id,
                'session_id' => 'cs_test_t01b_r1_s2',
                'payment_intent_id' => 'pi_t01b_r1_s2',
                'amount' => 5_000,
                'step_key' => $r1Key.':1',
                'status' => 'pending',
                'stripe_refund_id' => null,
            ],
        ],
    ]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_t01b_r0', 'object' => 'refund', 'amount' => 10_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_t01b_r1_s2', 'object' => 'refund', 'amount' => 5_000, 'status' => 'succeeded']],
    ]));

    $settledB = app(SettlePaymentPlan::class)($planB->fresh(), [
        $r0->public_id => ['action' => 'credit', 'amount' => 10_000],
        $r1->public_id => ['action' => 'credit', 'amount' => 20_000],
    ], $admin);

    expect($settledB->isSettled())->toBeTrue()
        ->and(CreditNote::query()->where('invoice_id', $invB->id)->count())->toBe(3);

    // Part 2: Immediate :part:2 retry + creditNoteForm while pdf_path is still null (Gotenberg down)
    $projectC = ClientCase::factory()->create();
    $projectC->attachContact($contact, CaseContactRole::Primary);
    $quoteC = mixedRateQuoteForReview($projectC, 'AN-T01C');

    [$planC, [$rc1]] = reviewPlan($projectC, [
        ['amount' => 22_610, 'quote_id' => $quoteC->id, 'due' => '2026-08-01'],
    ]);
    $invC = app(IssueInvoice::class)($rc1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($rc1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_t01c_s1', checkoutSessionId: 'cs_test_t01c_s1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $rc1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $rc1->id,
        'session_id' => 'cs_test_t01c_s1',
        'payment_intent_id' => 'pi_t01c_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $rc1->id,
        'session_id' => 'cs_test_t01c_s2',
        'payment_intent_id' => 'pi_t01c_s2',
        'amount' => 7_610,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $decisionsC = [$rc1->public_id => ['action' => 'credit', 'amount' => 22_610]];
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_t01c_s1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]));
    expect(fn () => app(SettlePaymentPlan::class)($planC->fresh(), $decisionsC, $admin))
        ->toThrow(ValidationException::class);

    // Form is NOT falsely blocked while pdf_path is null
    $formProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invC->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($formProps['ownCreditBlockedMessage'] ?? null)->toBeNull();

    // Immediate :part:2 retry succeeds and sums cent-exact to invoice
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_t01c_s2', 'object' => 'refund', 'amount' => 7_610, 'status' => 'succeeded']],
    ]));
    $settledC = app(SettlePaymentPlan::class)($planC->fresh(), $decisionsC, $admin);
    $notesC = CreditNote::query()->where('invoice_id', $invC->id)->orderBy('id')->get();
    $fullC = InvoiceFigures::forInvoice($invC->fresh('items'));
    $f1 = InvoiceFigures::forCreditNote($notesC[0]->fresh('invoice'));
    $f2 = InvoiceFigures::forCreditNote($notesC[1]->fresh('invoice'));

    expect($settledC->isSettled())->toBeTrue()
        ->and($notesC)->toHaveCount(2)
        ->and($notesC[0]->pdf_path)->toBeNull()
        ->and($notesC[1]->pdf_path)->toBeNull()
        ->and($f1->net + $f2->net)->toBe($fullC->net)
        ->and($f1->vat + $f2->vat)->toBe($fullC->vat);
});

it('T-02: blocks crediting a different position on a mixed-VAT invoice with 422 before Stripe or numbering when an earlier position-bound credit note contradicts its tax bucket (UI, preview, REST, MCP, IssueCreditNote)', function () {
    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'T02 Kunde', 'email' => 't02@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $mixedQuote = mixedRateQuoteForReview($project, 'AN-T02');

    [$plan, [$r1, $r2Open]] = reviewPlan($project, [
        ['amount' => 22_610, 'quote_id' => $mixedQuote->id, 'due' => '2026-08-01'],
        ['amount' => 149_890, 'quote_id' => $mixedQuote->id, 'due' => '2026-10-01'],
    ]);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_t02_r1', checkoutSessionId: 'cs_test_t02_r1');

    // #480 combined invoice: Pos 1 = r1 (226,10 €, mixed 19%/7%, 7% bucket = 65,53 / 4,59) + Pos 2 = Fotobuch 7 (107,00 €, 7% = 100,00 / 7,00)
    // Invoice total 7% bucket = 165,53 net / 11,59 vat
    $inv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: $project,
        positions: [
            ['title' => 'Rate 1', 'installment' => $r1->fresh()],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $freeInstallment = $inv->installments->firstWhere('id', '!=', $r1->id);
    $freeInstallment->update([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_amount' => 10_700,
        'paid_on' => '2026-08-03',
        'settled_via' => SettledVia::Stripe,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $freeInstallment->id,
        'session_id' => 'cs_test_t02_free',
        'payment_intent_id' => 'pi_t02_free',
        'amount' => 10_700,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $r1Item = $inv->items->firstWhere('payment_installment_id', $r1->id);
    $freeItem = $inv->items->firstWhere('payment_installment_id', null);

    // Prior position-bound credit note on Pos 1 with contradictory snapshot claiming 7%: 140,19 / 9,81
    // (exceeds Pos 1's 7% bucket of 65,53 / 4,59, while still < invoice total 7% bucket of 165,53 / 11,59!)
    CreditNote::query()->create([
        'invoice_id' => $inv->id,
        'number' => 'GS-2026-T02-BAD',
        'issued_at' => now()->subDays(2),
        'amount' => 15_000,
        'credited_item_ids' => [$r1Item->id],
        'reason' => 'Widersprüchliche Alt-Teilgutschrift',
        'pdf_path' => 'credit-notes/test/t02-bad-pos1.pdf',
    ]);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor('credit-notes/test/t02-bad-pos1.pdf'), json_encode([
        'creditNote' => [
            'vatLines' => [
                ['rate' => '7 %', 'net' => '140,19 €', 'vat' => '9,81 €'],
            ],
            'smallBusiness' => false,
        ],
    ], JSON_THROW_ON_ERROR));

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    // 1. UI form reports blocked message before any position is selected
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($props['ownCreditBlockedMessage'] ?? '')->toContain('in Auri nicht möglich');

    // 2. Preview for Pos 2 refuses with 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$inv->public_id}/gutschrift/vorschau", [
            'positions' => [2],
            'reason' => 'Vorschau Pos 2',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // 3. Direct IssueCreditNote for Pos 2 refuses with 422 before Stripe or numbering
    expect(fn () => app(IssueCreditNote::class)($inv->fresh(), 10_700, 'Pos 2 direkt', $admin, itemIds: [$freeItem->id]))
        ->toThrow(ValidationException::class, 'in Auri nicht möglich');

    // 4. REST API for Pos 2 refuses with 422
    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('t02-api', [Capability::ManageContracts->value])->plainTextToken;

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 't02-api-pos2')
        ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
            'positions' => [2],
            'reason' => 'API Pos 2',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // 5. MCP issue_credit_note for Pos 2 refuses with error
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
    $mcpRes = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $inv->public_id,
        'positions' => [2],
        'reason' => 'MCP Pos 2',
    ])]);
    expect($mcpRes->isError())->toBeTrue();

    // Zero Stripe calls, zero new credit notes, zero number counters allocated
    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0);
});

it('U-01 Case 1 (2 rates 19%/7% on combined final invoice): SettlePaymentPlan credits r1 partial near full and r2 full under Bus::fake without 422 after Stripe', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'U01 Fall 1', 'email' => 'u01f1@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-U01-1',
        'status' => QuoteStatus::Draft,
    ]);
    $quote->items()->createMany([
        ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_001, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 5_003, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    // Total 172,54 €: r0 = 10,17 € (deposit), r1 = 100,00 € + r2 = 62,37 € (combined final invoice = 162,37 €)
    [$plan, [$r0, $r1, $r2]] = reviewPlan($project, [
        ['amount' => 1_017, 'quote_id' => $quote->id, 'due' => '2026-07-01'],
        ['amount' => 10_000, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
        ['amount' => 6_237, 'quote_id' => $quote->id, 'due' => '2026-09-01'],
    ]);

    $inv0 = app(IssueInvoice::class)($r0, dispatchRender: false);
    app(MarkInstallmentPaid::class)($r0->fresh(), SettledVia::Transfer, '2026-07-02', 'UEB-U01-R0');

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_u01_r1', checkoutSessionId: 'cs_test_u01_r1');
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_u01_r2', checkoutSessionId: 'cs_test_u01_r2');
    $inv2 = app(IssueInvoice::class)([$r1->fresh(), $r2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_u01_r1', 'object' => 'refund', 'amount' => 9_978, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_u01_r2', 'object' => 'refund', 'amount' => 6_237, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
        $r0->public_id => ['action' => 'keep'],
        $r1->public_id => ['action' => 'credit', 'amount' => 9_978],
        $r2->public_id => ['action' => 'credit', 'amount' => 6_237],
    ], $admin);

    $notes = CreditNote::query()->where('invoice_id', $inv2->id)->orderBy('id')->get();
    expect($settled->isSettled())->toBeTrue()
        ->and($fake->requests)->toHaveCount(2)
        ->and($notes)->toHaveCount(2)
        ->and(InvoiceFigures::taxBucketsAllowCredit($inv2->fresh('creditNotes'), $notes))->toBeTrue();
});

it('U-01 Case 2 (3 rates 19%/7%/5% on combined invoice): SettlePaymentPlan credits k1 = 330,99 € and k2 = 331,00 € without 422 after Stripe', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'U01 Fall 2', 'email' => 'u01f2@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-U01-3R',
        'status' => QuoteStatus::Draft,
    ]);
    $quote->items()->createMany([
        ['title' => 'Satz 19', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Satz 7', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700, 'sort_order' => 1],
        ['title' => 'Satz 5', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 500, 'sort_order' => 2],
    ]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    [$plan, [$k1, $k2]] = reviewPlan($project, [
        ['amount' => 33_100, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
        ['amount' => 33_100, 'quote_id' => $quote->id, 'due' => '2026-09-01'],
    ]);

    app(MarkInstallmentPaid::class)($k1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_u01_k1', checkoutSessionId: 'cs_test_u01_k1');
    app(MarkInstallmentPaid::class)($k2->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_u01_k2', checkoutSessionId: 'cs_test_u01_k2');
    $inv = app(IssueInvoice::class)([$k1->fresh(), $k2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_u01_k1', 'object' => 'refund', 'amount' => 33_099, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_u01_k2', 'object' => 'refund', 'amount' => 33_100, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
        $k1->public_id => ['action' => 'credit', 'amount' => 33_099],
        $k2->public_id => ['action' => 'credit', 'amount' => 33_100],
    ], $admin);

    $notes = CreditNote::query()->where('invoice_id', $inv->id)->orderBy('id')->get();
    expect($settled->isSettled())->toBeTrue()
        ->and($fake->requests)->toHaveCount(2)
        ->and($notes)->toHaveCount(2)
        ->and(InvoiceFigures::taxBucketsAllowCredit($inv->fresh('creditNotes'), $notes))->toBeTrue();
});

it('U-02 (:part:2 retry on 19%/7% final invoice after multi-settlement partial failure): GS-1 never overflows 7% VAT bucket so creditNoteForm and immediate :part:2 retry close cleanly', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'U02 Kunde', 'email' => 'u02@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => 'AN-U02',
        'status' => QuoteStatus::Draft,
    ]);
    $quote->items()->createMany([
        ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_001, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 5_003, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    [$plan, [$r0, $r1]] = reviewPlan($project, [
        ['amount' => 1_017, 'quote_id' => $quote->id, 'due' => '2026-07-01'],
        ['amount' => 16_237, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
    ]);

    app(IssueInvoice::class)($r0, dispatchRender: false);
    app(MarkInstallmentPaid::class)($r0->fresh(), SettledVia::Transfer, '2026-07-02', 'UEB-U02-R0');

    $inv1 = app(IssueInvoice::class)($r1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_u02_s1', checkoutSessionId: 'cs_test_u02_s1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_u02_s1',
        'payment_intent_id' => 'pi_u02_s1',
        'amount' => 16_234,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_u02_s2',
        'payment_intent_id' => 'pi_u02_s2',
        'amount' => 3,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $decisions = [
        $r0->public_id => ['action' => 'keep'],
        $r1->public_id => ['action' => 'credit', 'amount' => 16_237],
    ];

    // Run 1: Settlement 1 (162,34 €) succeeds, Settlement 2 (0,03 €) fails -> GS-1 persisted without overflowing 7% bucket
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_u02_s1', 'object' => 'refund', 'amount' => 16_234, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]));
    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin))
        ->toThrow(ValidationException::class);

    $gs1 = CreditNote::query()->where('invoice_id', $inv1->id)->sole();
    expect(InvoiceFigures::taxBucketsAllowCredit($inv1->fresh('creditNotes'), collect([$gs1])))->toBeTrue();

    // Form is NOT blocked by Auri's own GS-1
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv1->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($props['ownCreditBlockedMessage'] ?? null)->toBeNull();

    // Run 2 (:part:2 for 3 ct) closes plan cleanly and sums cent-exact to inv1
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_u02_s2', 'object' => 'refund', 'amount' => 3, 'status' => 'succeeded']],
    ]));
    $settled = app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin);

    $notes = CreditNote::query()->where('invoice_id', $inv1->id)->orderBy('id')->get();
    $full = InvoiceFigures::forInvoice($inv1->fresh('items'));
    $f1 = InvoiceFigures::forCreditNote($notes[0]->fresh('invoice'));
    $f2 = InvoiceFigures::forCreditNote($notes[1]->fresh('invoice'));

    expect($settled->isSettled())->toBeTrue()
        ->and($notes)->toHaveCount(2)
        ->and($f1->net + $f2->net)->toBe($full->net)
        ->and($f1->vat + $f2->vat)->toBe($full->vat);
});

it('U-01/U-02 invariant loop: InvoiceFigures::share() never exceeds per-rate net or vat across 2/3/4 VAT rates, 1-cent offset buckets, and sequential splits', function () {
    $fromLines = static fn (array $lines): InvoiceFigures => InvoiceFigures::forInvoice(
        (new Invoice)->forceFill(['imported_at' => now(), 'tax_lines' => $lines]),
    );

    $cases = [
        // 2 rates with 1-cent deduction offset (exact U-01 Case 1 r1 & U-02 inv1 buckets)
        $fromLines([
            ['rate' => 1900, 'net' => 5_796, 'vat' => 1_101],
            ['rate' => 700, 'net' => 2_901, 'vat' => 202],
        ]),
        $fromLines([
            ['rate' => 1900, 'net' => 9_411, 'vat' => 1_788],
            ['rate' => 700, 'net' => 4_709, 'vat' => 329],
        ]),
        // 3 rates: 19%, 7%, 5% (exact U-01 Case 2 k1 bucket)
        $fromLines([
            ['rate' => 1900, 'net' => 10_000, 'vat' => 1_900],
            ['rate' => 700, 'net' => 10_000, 'vat' => 700],
            ['rate' => 500, 'net' => 10_000, 'vat' => 500],
        ]),
        // 3 rates: 19%, 7%, 0% (odd cents)
        $fromLines([
            ['rate' => 1900, 'net' => 411, 'vat' => 79],
            ['rate' => 700, 'net' => 415, 'vat' => 29],
            ['rate' => 0, 'net' => 303, 'vat' => 0],
        ]),
        // 4 rates: 19%, 7%, 5%, 0% (with 1-cent offsets)
        $fromLines([
            ['rate' => 1900, 'net' => 1_512, 'vat' => 286],
            ['rate' => 700, 'net' => 1_402, 'vat' => 99],
            ['rate' => 500, 'net' => 1_381, 'vat' => 69],
            ['rate' => 0, 'net' => 806, 'vat' => 0],
        ]),
    ];

    foreach ($cases as $base) {
        $capByRate = [];
        foreach ($base->rates as $line) {
            $capByRate[$line['rate']] = ['net' => $line['net'], 'vat' => $line['vat']];
        }

        // Test boundary amounts near 0 and near gross + sampled interior amounts
        $amounts = array_unique(array_merge(
            range(1, min(40, $base->gross)),
            range(max(1, $base->gross - 40), $base->gross),
            [intdiv($base->gross, 3), intdiv($base->gross, 2), intdiv($base->gross * 2, 3)],
        ));

        foreach ($amounts as $amount) {
            $part = $base->share($amount);
            expect($part->gross)->toBe($amount)
                ->and($part->net + $part->vat)->toBe($amount);

            foreach ($part->rates as $line) {
                $r = $line['rate'];
                expect($capByRate)->toHaveKey($r);
                expect($line['net'])->toBeGreaterThanOrEqual(0)
                    ->and($line['net'])->toBeLessThanOrEqual($capByRate[$r]['net'])
                    ->and($line['vat'])->toBeGreaterThanOrEqual(0)
                    ->and($line['vat'])->toBeLessThanOrEqual($capByRate[$r]['vat']);
            }
        }

        // Sequential 4-part split consuming exact remainder
        $remaining = $base;
        $splits = [1, intdiv($base->gross, 3), intdiv($base->gross, 2) - 2];
        $spentNet = [];
        $spentVat = [];

        foreach ($splits as $step) {
            if ($step <= 0 || $step >= $remaining->gross) {
                continue;
            }

            $part = $remaining->share($step);
            $nextRates = [];
            $partByRate = collect($part->rates)->keyBy('rate');

            foreach ($remaining->rates as $line) {
                $r = $line['rate'];
                $usedNet = (int) ($partByRate[$r]['net'] ?? 0);
                $usedVat = (int) ($partByRate[$r]['vat'] ?? 0);
                $remNet = $line['net'] - $usedNet;
                $remVat = $line['vat'] - $usedVat;
                expect($remNet)->toBeGreaterThanOrEqual(0)
                    ->and($remVat)->toBeGreaterThanOrEqual(0);
                $spentNet[$r] = ($spentNet[$r] ?? 0) + $usedNet;
                $spentVat[$r] = ($spentVat[$r] ?? 0) + $usedVat;
                if ($remNet > 0 || $remVat > 0) {
                    $nextRates[] = ['rate' => $r, 'net' => $remNet, 'vat' => $remVat];
                }
            }

            $remaining = $fromLines($nextRates);
        }

        // Final step consumes exact remainder
        $final = $remaining->share($remaining->gross);
        foreach ($final->rates as $line) {
            $r = $line['rate'];
            $spentNet[$r] = ($spentNet[$r] ?? 0) + $line['net'];
            $spentVat[$r] = ($spentVat[$r] ?? 0) + $line['vat'];
        }

        foreach ($capByRate as $r => $cap) {
            expect($spentNet[$r] ?? 0)->toBe($cap['net'])
                ->and($spentVat[$r] ?? 0)->toBe($cap['vat']);
        }
    }
});

it('V-01 Case A & Case B: itemBreakdown never produces negative VAT or shifts item gross away from installment amount, so multi-rate SettlePaymentPlan and :part:2 retry succeed', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'V01 Kunde', 'email' => 'v01@example.test']);

    // Case A: 100,00 € @ 19% + 112,00 € @ 7%, 4 x 0,16 € paid Stripe rates on one combined invoice (0,64 €)
    $projectA = ClientCase::factory()->create();
    $projectA->attachContact($contact, CaseContactRole::Primary);

    $quoteA = Quote::factory()->for($projectA, 'case')->create([
        'number' => 'AN-V01-A',
        'status' => QuoteStatus::Draft,
    ]);
    $quoteA->items()->createMany([
        ['title' => 'Pos 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Pos 7', 'quantity' => 1, 'unit_price' => 11_200, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    [$planA, [$ra1, $ra2, $ra3, $ra4, $raOpen]] = reviewPlan($projectA, [
        ['amount' => 16, 'quote_id' => $quoteA->id, 'due' => '2026-07-01'],
        ['amount' => 16, 'quote_id' => $quoteA->id, 'due' => '2026-07-15'],
        ['amount' => 16, 'quote_id' => $quoteA->id, 'due' => '2026-08-01'],
        ['amount' => 16, 'quote_id' => $quoteA->id, 'due' => '2026-08-15'],
        ['amount' => $quoteA->total - 64, 'quote_id' => $quoteA->id, 'due' => '2026-10-01'],
    ]);

    foreach ([$ra1, $ra2, $ra3, $ra4] as $idx => $rate) {
        app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Stripe, '2026-07-02', "pi_v01a_{$idx}", checkoutSessionId: "cs_test_v01a_{$idx}");
    }
    $invA = app(IssueInvoice::class)([$ra1->fresh(), $ra2->fresh(), $ra3->fresh(), $ra4->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    $breakdownA = InvoiceFigures::itemBreakdown($invA);
    foreach ($invA->items as $item) {
        expect($breakdownA[$item->id]['gross'])->toBe(16)
            ->and($breakdownA[$item->id]['net'])->toBeGreaterThanOrEqual(0)
            ->and($breakdownA[$item->id]['vat'])->toBeGreaterThanOrEqual(0);
        foreach ($breakdownA[$item->id]['rates'] as $line) {
            expect($line['net'])->toBeGreaterThanOrEqual(0)
                ->and($line['vat'])->toBeGreaterThanOrEqual(0);
        }
    }

    // Rate 1 has 2 Stripe settlements (15 ct + 1 ct)
    StripeCheckoutSettlement::query()->where('payment_installment_id', $ra1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $ra1->id,
        'session_id' => 'cs_test_v01a_r1_s1',
        'payment_intent_id' => 'pi_v01a_r1_s1',
        'amount' => 15,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $ra1->id,
        'session_id' => 'cs_test_v01a_r1_s2',
        'payment_intent_id' => 'pi_v01a_r1_s2',
        'amount' => 1,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $decisionsA = [
        $ra1->public_id => ['action' => 'credit', 'amount' => 16],
        $ra2->public_id => ['action' => 'keep'],
        $ra3->public_id => ['action' => 'keep'],
        $ra4->public_id => ['action' => 'keep'],
    ];

    // Run 1: 15 ct succeeds, 1 ct fails -> GS-1 MUST NOT persist vat = -1
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_v01a_s1', 'object' => 'refund', 'amount' => 15, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]));
    expect(fn () => app(SettlePaymentPlan::class)($planA->fresh(), $decisionsA, $admin))
        ->toThrow(ValidationException::class);

    $gs1A = CreditNote::query()->where('invoice_id', $invA->id)->sole();
    foreach ($gs1A->tax_lines as $line) {
        expect($line['net'])->toBeGreaterThanOrEqual(0)
            ->and($line['vat'])->toBeGreaterThanOrEqual(0);
    }

    // Run 2 (:part:2 for 1 ct) settles cleanly without 422
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_v01a_s2', 'object' => 'refund', 'amount' => 1, 'status' => 'succeeded']],
    ]));
    $settledA = app(SettlePaymentPlan::class)($planA->fresh(), $decisionsA, $admin);
    expect($settledA->isSettled())->toBeTrue();

    // Case B: 2.000,00 € gross @ 19% + 0,30 € gross @ 7% (2.000,30 €), 4 standard rates [500,07, 500,07, 500,07, 500,09]
    $projectB = ClientCase::factory()->create();
    $projectB->attachContact($contact, CaseContactRole::Primary);

    $quoteB = Quote::factory()->for($projectB, 'case')->create([
        'number' => 'AN-V01-B',
        'status' => QuoteStatus::Draft,
    ]);
    $quoteB->items()->createMany([
        ['title' => 'Paket 19', 'quantity' => 1, 'unit_price' => 168_067, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Klein 7', 'quantity' => 1, 'unit_price' => 28, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quoteB->recalculateTotal();
    $quoteB->refresh()->snapshotVat();
    $quoteB->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    [$planB, [$rb1, $rb2, $rb3, $rb4]] = reviewPlan($projectB, [
        ['amount' => 50_007, 'quote_id' => $quoteB->id, 'due' => '2026-07-01'],
        ['amount' => 50_007, 'quote_id' => $quoteB->id, 'due' => '2026-08-01'],
        ['amount' => 50_007, 'quote_id' => $quoteB->id, 'due' => '2026-09-01'],
        ['amount' => 50_009, 'quote_id' => $quoteB->id, 'due' => '2026-10-01'],
    ]);

    foreach ([$rb1, $rb2, $rb3, $rb4] as $idx => $rate) {
        app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Stripe, '2026-07-02', "pi_v01b_{$idx}", checkoutSessionId: "cs_test_v01b_{$idx}");
    }
    $invB = app(IssueInvoice::class)([$rb1->fresh(), $rb2->fresh(), $rb3->fresh(), $rb4->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    $breakdownB = InvoiceFigures::itemBreakdown($invB);
    $grossesB = $invB->items->sortBy('sort_order')->map(fn ($item) => $breakdownB[$item->id]['gross'])->values()->all();
    expect($grossesB)->toBe([50_007, 50_007, 50_007, 50_009]);

    $fakeB = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_v01b_1', 'object' => 'refund', 'amount' => 50_007, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_v01b_2', 'object' => 'refund', 'amount' => 50_007, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_v01b_3', 'object' => 'refund', 'amount' => 50_007, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_v01b_4', 'object' => 'refund', 'amount' => 50_009, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeB);

    $settledB = app(SettlePaymentPlan::class)($planB->fresh(), [
        $rb1->public_id => ['action' => 'credit', 'amount' => 50_007],
        $rb2->public_id => ['action' => 'credit', 'amount' => 50_007],
        $rb3->public_id => ['action' => 'credit', 'amount' => 50_007],
        $rb4->public_id => ['action' => 'credit', 'amount' => 50_009],
    ], $admin);

    expect($settledB->isSettled())->toBeTrue()
        ->and($fakeB->requests)->toHaveCount(4)
        ->and(CreditNote::query()->where('invoice_id', $invB->id)->count())->toBe(4);
});

it('V-01 invariant loop: itemBreakdown across 2 to 4 VAT rates and 2 to 6 installments preserves net >= 0, vat >= 0, item gross == installment amount, and exact rate sum', function () {
    $contact = Contact::factory()->create(['name' => 'V01 Loop', 'email' => 'v01loop@example.test']);

    $quoteSpecs = [
        '2-rates-small' => [
            ['title' => 'A 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'B 7', 'quantity' => 1, 'unit_price' => 11_200, 'vat_rate' => 700, 'sort_order' => 1],
        ],
        '2-rates-skewed' => [
            ['title' => 'A 19', 'quantity' => 1, 'unit_price' => 168_067, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'B 7', 'quantity' => 1, 'unit_price' => 28, 'vat_rate' => 700, 'sort_order' => 1],
        ],
        '3-rates-19-7-5' => [
            ['title' => 'A 19', 'quantity' => 1, 'unit_price' => 10_001, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'B 7', 'quantity' => 1, 'unit_price' => 5_003, 'vat_rate' => 700, 'sort_order' => 1],
            ['title' => 'C 5', 'quantity' => 1, 'unit_price' => 3_337, 'vat_rate' => 500, 'sort_order' => 2],
        ],
        '4-rates-19-7-5-0' => [
            ['title' => 'A 19', 'quantity' => 1, 'unit_price' => 7_777, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'B 7', 'quantity' => 1, 'unit_price' => 4_321, 'vat_rate' => 700, 'sort_order' => 1],
            ['title' => 'C 5', 'quantity' => 1, 'unit_price' => 1_234, 'vat_rate' => 500, 'sort_order' => 2],
            ['title' => 'D 0', 'quantity' => 1, 'unit_price' => 999, 'vat_rate' => 0, 'sort_order' => 3],
        ],
    ];

    $ratePatterns = [
        [16, 16, 16, 16],
        [7, 13, 19, 23, 29, 31],
        [1, 1, 2, 3, 5],
        [333, 333, 334],
        [50_007, 50_007, 50_007, 50_009],
        [100, 200],
    ];

    $n = 0;
    foreach ($quoteSpecs as $label => $items) {
        foreach ($ratePatterns as $pattern) {
            $n++;
            $project = ClientCase::factory()->create();
            $project->attachContact($contact, CaseContactRole::Primary);

            $quote = Quote::factory()->for($project, 'case')->create([
                'number' => "AN-V01L-{$n}",
                'status' => QuoteStatus::Draft,
            ]);
            $quote->items()->createMany($items);
            $quote->recalculateTotal();
            $quote->refresh()->snapshotVat();
            $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

            $sumPattern = array_sum($pattern);
            $amounts = $sumPattern < $quote->total
                ? [...$pattern, $quote->total - $sumPattern]
                : $pattern;

            $spec = [];
            foreach ($amounts as $i => $amt) {
                $spec[] = ['amount' => $amt, 'quote_id' => $quote->id, 'due' => sprintf('2026-%02d-01', min(12, $i + 5))];
            }

            [, $rows] = reviewPlan($project, $spec);
            $toInvoice = array_slice($rows, 0, count($pattern));
            $inv = app(IssueInvoice::class)($toInvoice, dispatchRender: false)->fresh(['installments', 'items']);

            $full = InvoiceFigures::forInvoice($inv);
            $breakdown = InvoiceFigures::itemBreakdown($inv, $full);

            $sumByRate = [];
            foreach ($inv->items as $item) {
                $row = $breakdown[$item->id];
                expect($row['gross'])->toBe((int) $item->installment->amount)
                    ->and($row['net'])->toBeGreaterThanOrEqual(0)
                    ->and($row['vat'])->toBeGreaterThanOrEqual(0)
                    ->and($row['net'] + $row['vat'])->toBe($row['gross']);

                foreach ($row['rates'] as $line) {
                    expect($line['net'])->toBeGreaterThanOrEqual(0)
                        ->and($line['vat'])->toBeGreaterThanOrEqual(0);
                    $r = $line['rate'];
                    $sumByRate[$r] ??= ['net' => 0, 'vat' => 0];
                    $sumByRate[$r]['net'] += $line['net'];
                    $sumByRate[$r]['vat'] += $line['vat'];
                }
            }

            foreach ($full->rates as $line) {
                $r = $line['rate'];
                expect($sumByRate[$r]['net'] ?? 0)->toBe($line['net'])
                    ->and($sumByRate[$r]['vat'] ?? 0)->toBe($line['vat']);
            }
        }
    }
});

it('V-02: SettlePaymentPlan retry succeeds when a pending CreditNoteRefundAttempt sits on the front, middle, or rear installment of a combined invoice', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'V02 Kunde', 'email' => 'v02@example.test']);

    foreach (['front' => 0, 'middle' => 1, 'rear' => 2] as $position => $pendingIdx) {
        $project = ClientCase::factory()->create();
        $project->attachContact($contact, CaseContactRole::Primary);

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => "AN-V02-{$position}",
            'status' => QuoteStatus::Draft,
        ]);
        $quote->items()->createMany([
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_001, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 5_003, 'vat_rate' => 700, 'sort_order' => 1],
        ]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        [$plan, $rates] = reviewPlan($project, [
            ['amount' => 6_000, 'quote_id' => $quote->id, 'due' => '2026-07-01'],
            ['amount' => 6_000, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
            ['amount' => 5_254, 'quote_id' => $quote->id, 'due' => '2026-09-01'],
        ]);

        foreach ($rates as $i => $rate) {
            app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Stripe, '2026-07-02', "pi_v02_{$position}_{$i}", checkoutSessionId: "cs_test_v02_{$position}_{$i}");
        }

        $inv = app(IssueInvoice::class)(array_map(fn ($r) => $r->fresh(), $rates), dispatchRender: false)->fresh(['installments', 'items']);

        $pendingRate = $rates[$pendingIdx];
        $pendingItem = $inv->items->firstWhere('payment_installment_id', $pendingRate->id);
        $pendingSettlement = StripeCheckoutSettlement::query()->where('payment_installment_id', $pendingRate->id)->sole();
        $pendingKey = "settle:{$plan->public_id}:{$pendingRate->public_id}";

        CreditNoteRefundAttempt::query()->create([
            'invoice_id' => $inv->id,
            'refund_installment_id' => $pendingRate->id,
            'request_token' => $pendingKey,
            'amount' => $pendingRate->amount,
            'credited_item_ids' => [$pendingItem->id],
            'status' => 'pending',
            'steps' => [[
                'settlement_id' => $pendingSettlement->id,
                'session_id' => "cs_test_v02_{$position}_{$pendingIdx}",
                'payment_intent_id' => "pi_v02_{$position}_{$pendingIdx}",
                'amount' => $pendingRate->amount,
                'step_key' => $pendingKey.':0',
                'status' => 'succeeded',
                'stripe_refund_id' => "re_v02_{$position}_already",
            ]],
        ]);

        // Only the 2 OTHER rates need fresh Stripe refunds; the pending rate is already succeeded at Stripe!
        $responses = [];
        $decisions = [];
        foreach ($rates as $i => $rate) {
            $decisions[$rate->public_id] = ['action' => 'credit', 'amount' => $rate->amount];
            if ($i !== $pendingIdx) {
                $responses[] = ['status' => 200, 'body' => ['id' => "re_v02_{$position}_{$i}", 'object' => 'refund', 'amount' => $rate->amount, 'status' => 'succeeded']];
            }
        }

        $fake = new FakeStripeHttpClient($responses);
        ApiRequestor::setHttpClient($fake);

        $settled = app(SettlePaymentPlan::class)($plan->fresh(), $decisions, $admin);

        expect($settled->isSettled())->toBeTrue()
            ->and($fake->requests)->toHaveCount(2)
            ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(3)
            ->and((int) CreditNote::query()->where('invoice_id', $inv->id)->sum('amount'))->toBe(17_254);
    }
});

it('PO Einbehalt (Greta): retained settlement remainder on a mixed-VAT invoice is final and refused with 422 before document or Stripe across UI, preview, REST, MCP, and without_stripe_refund', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Einbehalt Kunde', 'email' => 'einbehalt@example.test']);

    // Subcase A: #480 combined mixed-VAT invoice (paid r1 = 100 € -> 60 € credited / 40 € Einbehalt; unpaid r2 = 62,37 € cancelled)
    $projectA = ClientCase::factory()->create();
    $projectA->attachContact($contact, CaseContactRole::Primary);
    $quoteA = mixedRateQuoteForReview($projectA, 'AN-EINB-A');

    [$planA, [$ra1, $ra2]] = reviewPlan($projectA, [
        ['amount' => 10_000, 'quote_id' => $quoteA->id, 'due' => '2026-08-01'],
        ['amount' => 6_237, 'quote_id' => $quoteA->id, 'due' => '2026-09-01'],
    ]);
    app(MarkInstallmentPaid::class)($ra1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_einb_a1', checkoutSessionId: 'cs_test_einb_a1');
    $invA = app(IssueInvoice::class)([$ra1->fresh(), $ra2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_einb_a1', 'object' => 'refund', 'amount' => 6_000, 'status' => 'succeeded']],
    ]));
    $settledA = app(SettlePaymentPlan::class)($planA->fresh(), [
        $ra1->public_id => ['action' => 'credit', 'amount' => 6_000],
    ], $admin);
    expect($settledA->isSettled())->toBeTrue();

    // Subcase B: single-rate mixed-VAT invoice (paid r1 = 100 € -> 60 € credited / 40 € Einbehalt; plan settled)
    $projectB = ClientCase::factory()->create();
    $projectB->attachContact($contact, CaseContactRole::Primary);
    $quoteB = mixedRateQuoteForReview($projectB, 'AN-EINB-B');

    [$planB, [$rb1, $rb2Open]] = reviewPlan($projectB, [
        ['amount' => 10_000, 'quote_id' => $quoteB->id, 'due' => '2026-08-01'],
        ['amount' => 162_500, 'quote_id' => $quoteB->id, 'due' => '2026-10-01'],
    ]);
    $invB = app(IssueInvoice::class)($rb1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($rb1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_einb_b1', checkoutSessionId: 'cs_test_einb_b1');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_einb_b1', 'object' => 'refund', 'amount' => 6_000, 'status' => 'succeeded']],
    ]));
    $settledB = app(SettlePaymentPlan::class)($planB->fresh(), [
        $rb1->public_id => ['action' => 'credit', 'amount' => 6_000],
    ], $admin);
    expect($settledB->isSettled())->toBeTrue();

    $counterBefore = NumberCounter::where('document_type', DocumentType::CreditNote->value)->count();
    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    useSurface(Surface::ADMIN);

    foreach ([$invA->fresh(), $invB->fresh()] as $tag => $inv) {
        $props = $this->actingAs($admin, 'staff')
            ->get("/rechnungen/{$inv->public_id}/gutschrift/neu")
            ->assertOk()
            ->viewData('page')['props'];
        expect($props['canCreditFullRemainder'] ?? null)->toBeFalse();

        // UI submit: positions: [1] AND scalar 4_000 (with & without_stripe_refund) -> 422
        $this->actingAs($admin, 'staff')
            ->from("/rechnungen/{$inv->public_id}/gutschrift/neu")
            ->post("/rechnungen/{$inv->public_id}/gutschrift", [
                'positions' => [1],
                'reason' => 'Einbehalt Pos 1',
            ])
            ->assertSessionHasErrors('positions');

        $this->actingAs($admin, 'staff')
            ->from("/rechnungen/{$inv->public_id}/gutschrift/neu")
            ->post("/rechnungen/{$inv->public_id}/gutschrift", [
                'amount' => 4_000,
                'reason' => 'Einbehalt Skalar',
            ])
            ->assertSessionHasErrors();

        $this->actingAs($admin, 'staff')
            ->from("/rechnungen/{$inv->public_id}/gutschrift/neu")
            ->post("/rechnungen/{$inv->public_id}/gutschrift", [
                'amount' => 4_000,
                'reason' => 'Einbehalt ohne Stripe',
                'without_stripe_refund' => true,
            ])
            ->assertSessionHasErrors();

        // Preview -> 422
        $this->actingAs($admin, 'staff')
            ->postJson("/rechnungen/{$inv->public_id}/gutschrift/vorschau", [
                'amount' => 4_000,
                'reason' => 'Vorschau Einbehalt',
            ])
            ->assertUnprocessable();

        // REST API -> 422 (with & without_stripe_refund)
        useSurface(Surface::API);
        Auth::forgetGuards();
        $bearer = 'Bearer '.$admin->createToken("einb-{$tag}", [Capability::ManageContracts->value])->plainTextToken;

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "einb-api-pos-{$tag}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'positions' => [1],
                'reason' => 'API Einbehalt Pos',
            ])
            ->assertUnprocessable();

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "einb-api-scalar-{$tag}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 4_000,
                'reason' => 'API Einbehalt Skalar',
            ])
            ->assertUnprocessable();

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "einb-api-skip-{$tag}")
            ->postJson("/api/invoices/{$inv->public_id}/credit-notes", [
                'amount' => 4_000,
                'reason' => 'API Einbehalt ohne Stripe',
                'without_stripe_refund' => true,
            ])
            ->assertUnprocessable();

        // MCP -> error (with & without_stripe_refund)
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
        $mcpScalar = app()->call([$tool, 'handle'], ['request' => new McpRequest([
            'invoice' => $inv->public_id,
            'amount' => 4_000,
            'reason' => 'MCP Einbehalt',
            'without_stripe_refund' => true,
        ])]);
        expect($mcpScalar->isError())->toBeTrue();

        useSurface(Surface::ADMIN);
        Auth::forgetGuards();
    }

    // Zero Stripe calls, zero new credit notes, zero number counters allocated
    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $invA->id)->count())->toBe(1)
        ->and(CreditNote::query()->where('invoice_id', $invB->id)->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe($counterBefore);
});

it('W-02 (Fund 2): itemBreakdown preserves explicit invoice_items.vat_rate on picked installments alongside free positions without mixing foreign VAT rates', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'W02 Kunde', 'email' => 'w02@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = mixedRateQuoteForReview($project, 'AN-W02');
    [$plan, [$r1, $r2, $r3Open]] = reviewPlan($project, [
        ['amount' => 10_000, 'quote_id' => $quote->id, 'due' => '2026-07-01'],
        ['amount' => 10_000, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
        ['amount' => 152_500, 'quote_id' => $quote->id, 'due' => '2026-10-01'],
    ]);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-07-02', 'UEB-W02-1');
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, '2026-08-02', 'UEB-W02-2');

    // #480 invoice: Pos 1 (r1 @ explicit 19%), Pos 2 (r2 @ explicit 7%), Pos 3 (free 50,00 € net @ 19%)
    $inv = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: $project,
        positions: [
            ['title' => 'Rate 1 (19 %)', 'installment' => $r1->fresh(), 'vat_rate' => 1900],
            ['title' => 'Rate 2 (7 %)', 'installment' => $r2->fresh(), 'vat_rate' => 700],
            ['title' => 'Zusatz 19', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $pos1 = $inv->items->firstWhere('payment_installment_id', $r1->id);
    $pos2 = $inv->items->firstWhere('payment_installment_id', $r2->id);
    $pos3 = $inv->items->firstWhere('payment_installment_id', null);

    expect(InvoiceFigures::forItems($inv, [$pos1->id])->rates)->toBe([['rate' => 1900, 'net' => 8_403, 'vat' => 1_597]])
        ->and(InvoiceFigures::forItems($inv, [$pos2->id])->rates)->toBe([['rate' => 700, 'net' => 9_346, 'vat' => 654]])
        ->and(InvoiceFigures::forItems($inv, [$pos3->id])->rates)->toBe([['rate' => 1900, 'net' => 5_000, 'vat' => 950]]);

    // Manual position credit on mixed-VAT invoice is refused (Greta), while SettlePaymentPlan uses itemBreakdown's pure 19 % rate
    expect(fn () => app(IssueCreditNote::class)($inv->fresh(), 10_000, 'Nur Pos 1 (19 %)', $admin, itemIds: [$pos1->id]))
        ->toThrow(ValidationException::class);

    app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'credit', 'amount' => 10_000],
        $r2->public_id => ['action' => 'keep'],
    ], $admin);
    $note = CreditNote::query()->where('invoice_id', $inv->id)->sole();
    expect($note->tax_lines)->toBe([['rate' => 1900, 'net' => 8_403, 'vat' => 1_597]]);

    // Counter-case: #480 invoice with 2 quote-rate installments (vat_rate = null) + free position still partitions cleanly
    $project2 = ClientCase::factory()->create();
    $project2->attachContact($contact, CaseContactRole::Primary);
    $quote2 = mixedRateQuoteForReview($project2, 'AN-W02-NULL');
    [, [$q1, $q2, $q3Open]] = reviewPlan($project2, [
        ['amount' => 10_000, 'quote_id' => $quote2->id, 'due' => '2026-07-01'],
        ['amount' => 10_000, 'quote_id' => $quote2->id, 'due' => '2026-08-01'],
        ['amount' => 152_500, 'quote_id' => $quote2->id, 'due' => '2026-10-01'],
    ]);
    $inv2 = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: $project2,
        positions: [
            ['title' => 'Anzahlung 1', 'installment' => $q1->fresh()],
            ['title' => 'Anzahlung 2', 'installment' => $q2->fresh()],
            ['title' => 'Zusatz 19', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $bd2 = InvoiceFigures::itemBreakdown($inv2);
    $full2 = InvoiceFigures::forInvoice($inv2);
    $sum2 = [];
    foreach ($inv2->items as $item) {
        foreach ($bd2[$item->id]['rates'] as $line) {
            expect($line['net'])->toBeGreaterThanOrEqual(0)
                ->and($line['vat'])->toBeGreaterThanOrEqual(0);
            $sum2[$line['rate']] = [
                'net' => ($sum2[$line['rate']]['net'] ?? 0) + $line['net'],
                'vat' => ($sum2[$line['rate']]['vat'] ?? 0) + $line['vat'],
            ];
        }
    }
    foreach ($full2->rates as $line) {
        expect($sum2[$line['rate']] ?? null)->toBe(['net' => $line['net'], 'vat' => $line['vat']]);
    }
});

it('W-03 (Fund 3): creditNotePreview uses the same preflight validation as IssueCreditNote (422 for positions on Einbehalt/over-remaining and for amount 0)', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'W03 Kunde', 'email' => 'w03@example.test']);

    // Combined #480 mixed-VAT invoice: r1 = 100 € paid -> 60 € credited / 40 € Einbehalt; r2 = 62,37 € unpaid cancelled
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = mixedRateQuoteForReview($project, 'AN-W03');

    [$plan, [$r1, $r2]] = reviewPlan($project, [
        ['amount' => 10_000, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
        ['amount' => 6_237, 'quote_id' => $quote->id, 'due' => '2026-09-01'],
    ]);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_w03_r1', checkoutSessionId: 'cs_test_w03_r1');
    $invA = app(IssueInvoice::class)([$r1->fresh(), $r2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_w03_r1', 'object' => 'refund', 'amount' => 6_000, 'status' => 'succeeded']],
    ]));
    app(SettlePaymentPlan::class)($plan->fresh(), [$r1->public_id => ['action' => 'credit', 'amount' => 6_000]], $admin);

    // 1. positions: [1] (already credited Pos 1) -> 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invA->public_id}/gutschrift/vorschau", [
            'positions' => [1],
            'reason' => 'Vorschau Pos 1',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');

    // 2. positions: [2] with amount 6_237 (> remaining 4_000) -> 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invA->public_id}/gutschrift/vorschau", [
            'positions' => [2],
            'amount' => 6_237,
            'reason' => 'Vorschau Pos 2',
        ])
        ->assertUnprocessable();

    // 3. amount: 0 (no positions) -> 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invA->public_id}/gutschrift/vorschau", [
            'amount' => 0,
            'reason' => 'Vorschau 0',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // 4. Healthy single-VAT invoice without Einbehalt: valid positions -> 200 OK, amount: 0 -> 422
    $healthy = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Reportage B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($healthy->installments()->sole(), SettledVia::Transfer, '2026-12-10', null);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$healthy->public_id}/gutschrift/vorschau", [
            'positions' => [1],
            'amount' => 11_900,
            'reason' => 'Gültige Vorschau',
        ])
        ->assertOk();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$healthy->public_id}/gutschrift/vorschau", [
            'amount' => 0,
            'reason' => 'Null-Vorschau',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // 5. Single-VAT invoice after partial scalar credit: position gross > remaining open balance -> 422 on amount
    app(IssueCreditNote::class)($healthy->fresh(), 15_000, 'Teilgutschrift', $admin);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$healthy->public_id}/gutschrift/vorschau", [
            'positions' => [1],
            'amount' => 11_900,
            'reason' => 'Über offenem Rest',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');
});

it('W-04 (Fund 4 & v0.27.2 settlement_key): hasSettledPlanRetention matches by settlement_key so 100%-credited rates are not blocked while v0.27.2 partial retentions are blocked', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'W04 Kunde', 'email' => 'w04@example.test']);

    // Subcase A (Fund 4): r1 100% refunded across GS-1 (credited_item_ids = null) + GS-2 (:part:2, credited_item_ids = [$item1->id]); r2 kept
    $projectA = ClientCase::factory()->create();
    $projectA->attachContact($contact, CaseContactRole::Primary);
    $quoteA = mixedRateQuoteForReview($projectA, 'AN-W04-A');

    [$planA, [$ra1, $ra2]] = reviewPlan($projectA, [
        ['amount' => 10_000, 'quote_id' => $quoteA->id, 'due' => '2026-08-01'],
        ['amount' => 10_000, 'quote_id' => $quoteA->id, 'due' => '2026-09-01'],
    ]);
    app(MarkInstallmentPaid::class)($ra1->fresh(), SettledVia::Transfer, '2026-08-02', 'UEB-W04-1');
    app(MarkInstallmentPaid::class)($ra2->fresh(), SettledVia::Transfer, '2026-09-02', 'UEB-W04-2');
    $invA = app(IssueInvoice::class)([$ra1->fresh(), $ra2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);
    $item1 = $invA->items->firstWhere('payment_installment_id', $ra1->id);
    $pos1Fig = InvoiceFigures::forItems($invA, [$item1->id]);
    $part1Fig = $pos1Fig->share(6_000);
    $part2Fig = InvoiceFigures::forInvoice((new Invoice)->forceFill([
        'imported_at' => now(),
        'tax_lines' => array_values(array_map(
            fn (array $line, int $i) => [
                'rate' => $line['rate'],
                'net' => $line['net'] - $part1Fig->rates[$i]['net'],
                'vat' => $line['vat'] - $part1Fig->rates[$i]['vat'],
            ],
            $pos1Fig->rates,
            array_keys($pos1Fig->rates),
        )),
    ]));

    $baseKey = "settle:{$planA->public_id}:{$ra1->public_id}";
    CreditNote::query()->create([
        'invoice_id' => $invA->id,
        'number' => 'GS-2026-W04-1',
        'issued_at' => now()->subDays(2),
        'amount' => 6_000,
        'credited_item_ids' => null,
        'tax_lines' => $part1Fig->rates,
        'settlement_key' => $baseKey,
        'reason' => 'Vor-R02 Teil 1',
    ]);
    CreditNote::query()->create([
        'invoice_id' => $invA->id,
        'number' => 'GS-2026-W04-2',
        'issued_at' => now()->subDay(),
        'amount' => 4_000,
        'credited_item_ids' => [$item1->id],
        'tax_lines' => $part2Fig->rates,
        'settlement_key' => $baseKey.':part:2',
        'reason' => 'Teil 2',
    ]);
    $planA->forceFill(['settled_at' => now()])->save();

    $invAFresh = $invA->fresh(['creditNotes', 'items', 'installments.plan']);
    expect(IssueCreditNote::hasSettledPlanRetention($invAFresh, $invAFresh->creditNotes))->toBeFalse();

    // Crediting the remaining 10_000 (for kept r2) succeeds cleanly
    $cnRest = app(IssueCreditNote::class)($invAFresh, 10_000, 'Rest r2', $admin);
    expect((int) $cnRest->amount)->toBe(10_000);

    // Subcase B (v0.27.2 settled plan retention with credited_item_ids = null): MUST be detected & refused with 422
    $projectB = ClientCase::factory()->create();
    $projectB->attachContact($contact, CaseContactRole::Primary);
    $quoteB = mixedRateQuoteForReview($projectB, 'AN-W04-B');

    [$planB, [$rb1, $rb2Open]] = reviewPlan($projectB, [
        ['amount' => 10_000, 'quote_id' => $quoteB->id, 'due' => '2026-08-01'],
        ['amount' => 162_500, 'quote_id' => $quoteB->id, 'due' => '2026-10-01'],
    ]);
    $invB = app(IssueInvoice::class)($rb1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($rb1->fresh(), SettledVia::Transfer, '2026-08-02', 'UEB-W04-B1');
    $fullB = InvoiceFigures::forInvoice($invB);
    $v0272Part = $fullB->share(6_000);

    CreditNote::query()->create([
        'invoice_id' => $invB->id,
        'number' => 'GS-2026-V0272-RET',
        'issued_at' => now()->subDays(5),
        'amount' => 6_000,
        'credited_item_ids' => null,
        'tax_lines' => null,
        'settlement_key' => "settle:{$planB->public_id}:{$rb1->public_id}",
        'pdf_path' => 'credit-notes/test/v0272-ret.pdf',
        'reason' => 'v0.27.2 Plan-Einbehalt',
    ]);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor('credit-notes/test/v0272-ret.pdf'), json_encode([
        'creditNote' => [
            'vatLines' => array_map(fn (array $line) => [
                'rate' => ($line['rate'] / 100).' %',
                'net' => number_format($line['net'] / 100, 2, ',', '.').' €',
                'vat' => number_format($line['vat'] / 100, 2, ',', '.').' €',
            ], $v0272Part->rates),
            'smallBusiness' => false,
        ],
    ], JSON_THROW_ON_ERROR));
    $planB->forceFill(['settled_at' => now()])->save();

    $invBFresh = $invB->fresh(['creditNotes', 'items', 'installments.plan']);
    expect(IssueCreditNote::hasSettledPlanRetention($invBFresh, $invBFresh->creditNotes))->toBeTrue();
    expect(fn () => app(IssueCreditNote::class)($invBFresh, 4_000, 'Einbehalt v0.27.2', $admin))
        ->toThrow(ValidationException::class);
});

it('X-Greta: mixed-VAT invoices allow only full open remainder without positions (UI, preview, REST, MCP), allow remainder recovery after mid-Stripe partial failure, and keep SettlePaymentPlan with Einbehalt working', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Greta Mixed', 'email' => 'greta.mixed@example.test']);

    $mixed = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $inst = $mixed->installments()->sole();
    app(MarkInstallmentPaid::class)($inst, SettledVia::Stripe, '2026-12-20', 'pi_greta_s1', checkoutSessionId: 'cs_test_greta_s1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $inst->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $inst->id,
        'session_id' => 'cs_test_greta_s1',
        'payment_intent_id' => 'pi_greta_s1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $inst->id,
        'session_id' => 'cs_test_greta_s2',
        'payment_intent_id' => 'pi_greta_s2',
        'amount' => 7_600,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $fakeEmpty = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeEmpty);

    // 1. UI form forces remainderOnly on every mixed-VAT invoice (even with 0 prior credit notes)
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$mixed->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($props['remainderOnly'])->toBeTrue()
        ->and($props['canCreditFullRemainder'])->toBeTrue();

    // 2. Preview rejects positions ([1] and [1, 2]) and partial scalar, accepts full scalar without positions
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$mixed->public_id}/gutschrift/vorschau", [
            'positions' => [1],
            'amount' => 11_900,
            'reason' => 'Pos 1 Vorschau',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$mixed->public_id}/gutschrift/vorschau", [
            'positions' => [1, 2],
            'amount' => 22_600,
            'reason' => 'Alle Pos Vorschau',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$mixed->public_id}/gutschrift/vorschau", [
            'amount' => 10_700,
            'reason' => 'Teilbetrag Vorschau',
        ])
        ->assertUnprocessable();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$mixed->public_id}/gutschrift/vorschau", [
            'amount' => 22_600,
            'reason' => 'Vollgutschrift Vorschau',
        ])
        ->assertOk();

    // 3. UI submit rejects positions (both with and without without_stripe_refund)
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$mixed->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$mixed->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 10_700,
            'reason' => 'UI Pos 2',
            'without_stripe_refund' => true,
        ])
        ->assertSessionHasErrors('positions');

    // 4. REST API & MCP reject positions (partial and full) and partial scalar before Stripe/numbering
    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('greta-mixed-api', [Capability::ManageContracts->value])->plainTextToken;

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'greta-pos-1')
        ->postJson("/api/invoices/{$mixed->public_id}/credit-notes", [
            'positions' => [1],
            'reason' => 'API Pos 1',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'greta-pos-all')
        ->postJson("/api/invoices/{$mixed->public_id}/credit-notes", [
            'positions' => [1, 2],
            'reason' => 'API Alle Pos',
            'without_stripe_refund' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');

    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
    $mcpPos = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $mixed->public_id,
        'positions' => [2],
        'reason' => 'MCP Pos 2',
    ])]);
    expect($mcpPos->isError())->toBeTrue();

    expect($fakeEmpty->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $mixed->id)->count())->toBe(0)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0);

    // 5. Full credit note aborts mid-Stripe (150 € succeeded, 76 € card_error) -> remaining 76 € (complete open remainder) MUST still be creditable!
    useSurface(Surface::ADMIN);
    Auth::forgetGuards();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_greta_s1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'declined']]],
    ]));
    expect(fn () => app(IssueCreditNote::class)($mixed->fresh(), 22_600, 'Vollgutschrift Lauf 1', $admin))
        ->toThrow(ValidationException::class);

    $partial = CreditNote::query()->where('invoice_id', $mixed->id)->sole();
    expect((int) $partial->amount)->toBe(15_000)
        ->and($partial->credited_item_ids)->toBeNull();

    // Partial scalar below the remaining 76 € is refused with 422
    expect(fn () => app(IssueCreditNote::class)($mixed->fresh(), 5_000, 'Nur Teil vom Rest', $admin))
        ->toThrow(ValidationException::class);

    // Complete open remainder (76 €) without positions succeeds cleanly and sums exactly to invoice tax_lines
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_greta_s2', 'object' => 'refund', 'amount' => 7_600, 'status' => 'succeeded']],
    ]));
    $rest = app(IssueCreditNote::class)($mixed->fresh(), 7_600, 'Offener Rest', $admin);
    expect((int) $rest->amount)->toBe(7_600)
        ->and(CreditNote::query()->where('invoice_id', $mixed->id)->count())->toBe(2);

    $fullFig = InvoiceFigures::forInvoice($mixed->fresh());
    $f1 = InvoiceFigures::forCreditNote($partial->fresh('invoice'));
    $f2 = InvoiceFigures::forCreditNote($rest->fresh('invoice'));
    expect($f1->net + $f2->net)->toBe($fullFig->net)
        ->and($f1->vat + $f2->vat)->toBe($fullFig->vat);
});

it('X-F01: itemBreakdown and invoice views never crash with Undefined variable $pickedGross on imported mixed-VAT invoices or #480 invoices after a later quote-item invoice', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'F01 Kunde', 'email' => 'f01@example.test']);

    // Repro A: Imported mixed-VAT invoice with 2 items (vat_rate = null) and explicit tax_lines
    $imported = app(ImportInvoice::class)([
        'number' => 'RE-IMP-F01',
        'issued_on' => '2026-06-01',
        'due_on' => '2026-06-15',
        'total' => 11_900,
        'vat_rate' => 1900,
        'items' => [
            ['title' => 'Leistung A', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => null],
            ['title' => 'Leistung B', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => null],
        ],
        'tax_lines' => [
            ['rate' => 1900, 'net' => 9_000, 'vat' => 1_710],
            ['rate' => 700, 'net' => 1_112, 'vat' => 78],
        ],
        'payments' => [
            ['amount' => 11_900, 'paid_on' => '2026-06-05'],
        ],
    ], $contact, null, null, $admin);

    $imported = $imported->fresh(['items', 'installments', 'creditNotes', 'contact']);
    $bdImp = InvoiceFigures::itemBreakdown($imported);
    expect($bdImp)->toHaveCount(2)
        ->and(array_sum(array_column($bdImp, 'gross')))->toBe(11_900);

    $detailImp = InvoiceDetailData::fromModel($imported);
    expect($detailImp->gross)->toBe(11_900);

    $this->actingAs($admin, 'staff')->get("/rechnungen/{$imported->public_id}")->assertOk();
    $this->actingAs($admin, 'staff')->get("/rechnungen/{$imported->public_id}/gutschrift/neu")->assertOk();

    // Repro B: Own #480 mixed-VAT invoice with 1 shared plan rate (vat_rate = null) + 1 free position (1900 or 700),
    // after a second invoice bills the 7 % quote_item_id
    foreach ([1900, 700] as $freeRate) {
        $project = ClientCase::factory()->create();
        $project->attachContact($contact, CaseContactRole::Primary);

        $quote = Quote::factory()->for($project, 'case')->create([
            'number' => "AN-F01-{$freeRate}",
            'status' => QuoteStatus::Draft,
        ]);
        $quote->items()->createMany([
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0],
            ['title' => 'Album 7', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 700, 'sort_order' => 1],
        ]);
        $quote->recalculateTotal();
        $quote->refresh()->snapshotVat();
        $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

        $albumItem = $quote->items()->where('title', 'Album 7')->sole();

        [, [$r1, $r2Open]] = reviewPlan($project, [
            ['amount' => 10_000, 'quote_id' => $quote->id, 'due' => '2026-07-01'],
            ['amount' => 7_250, 'quote_id' => $quote->id, 'due' => '2026-09-01'],
        ]);

        $inv1 = app(IssueInvoice::class)->positions(
            contact: $contact,
            project: $project,
            positions: [
                ['title' => 'Anzahlung', 'installment' => $r1->fresh()],
                ['title' => 'Zusatz', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => $freeRate],
            ],
            dueOn: '2026-12-31',
            dispatchRender: false,
        )->fresh(['installments', 'items']);

        $frozenBreakdownBefore = InvoiceFigures::itemBreakdown($inv1);

        // Inv2 bills the 7 % quote item, shifting QuoteLines::remainingForFinal($quote, null) to pure 19 %
        app(IssueInvoice::class)->positions(
            contact: $contact,
            project: $project,
            positions: [
                ['title' => 'Album 7', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 700, 'quote_item_id' => $albumItem->id],
            ],
            dueOn: '2026-12-31',
            dispatchRender: false,
        );

        $inv1Reloaded = $inv1->fresh(['items.installment', 'installments.plan.case', 'creditNotes', 'contact']);
        $breakdownAfter = InvoiceFigures::itemBreakdown($inv1Reloaded);

        expect($breakdownAfter)->toBe($frozenBreakdownBefore)
            ->and(InvoiceDetailData::fromModel($inv1Reloaded)->gross)->toBe($inv1Reloaded->amount());

        $this->actingAs($admin, 'staff')->get("/rechnungen/{$inv1Reloaded->public_id}")->assertOk();
    }
});

it('X-F02: itemBreakdown matches forInvoice() on #480 invoices without free positions even with explicit vat_rate, so SettlePaymentPlan never aborts or creates negative VAT buckets', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'F02 Kunde', 'email' => 'f02@example.test']);

    // Repro A: r1 @ explicit 1900, r2 @ null, NO free positions -> both credit must succeed without 422
    $projectA = ClientCase::factory()->create();
    $projectA->attachContact($contact, CaseContactRole::Primary);
    $quoteA = Quote::factory()->for($projectA, 'case')->create(['number' => 'AN-F02-A', 'status' => QuoteStatus::Draft]);
    $quoteA->items()->createMany([
        ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Album 7', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    [$planA, [$ra1, $ra2]] = reviewPlan($projectA, [
        ['amount' => 10_000, 'quote_id' => $quoteA->id, 'due' => '2026-07-01'],
        ['amount' => 7_250, 'quote_id' => $quoteA->id, 'due' => '2026-08-01'],
    ]);
    app(MarkInstallmentPaid::class)($ra1->fresh(), SettledVia::Transfer, '2026-07-02', 'UEB-F02-A1');
    app(MarkInstallmentPaid::class)($ra2->fresh(), SettledVia::Transfer, '2026-08-02', 'UEB-F02-A2');

    $invA = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: $projectA,
        positions: [
            ['title' => 'Rate 1', 'installment' => $ra1->fresh(), 'vat_rate' => 1900],
            ['title' => 'Rate 2', 'installment' => $ra2->fresh(), 'vat_rate' => null],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $fullA = InvoiceFigures::forInvoice($invA);
    $bdA = InvoiceFigures::itemBreakdown($invA, $fullA);
    $sumA = [];
    foreach ($bdA as $entry) {
        foreach ($entry['rates'] as $line) {
            $sumA[$line['rate']] = [
                'net' => ($sumA[$line['rate']]['net'] ?? 0) + $line['net'],
                'vat' => ($sumA[$line['rate']]['vat'] ?? 0) + $line['vat'],
            ];
        }
    }
    foreach ($fullA->rates as $line) {
        expect($sumA[$line['rate']] ?? null)->toBe(['net' => $line['net'], 'vat' => $line['vat']]);
    }

    $settledA = app(SettlePaymentPlan::class)($planA->fresh(), [
        $ra1->public_id => ['action' => 'credit', 'amount' => 10_000],
        $ra2->public_id => ['action' => 'credit', 'amount' => 7_250],
    ], $admin);
    expect($settledA->isSettled())->toBeTrue()
        ->and(CreditNote::query()->where('invoice_id', $invA->id)->count())->toBe(2);

    // Repro B: r1 @ explicit 700, r2 @ null, NO free positions -> r1 credit + r2 keep must NOT create a negative 7 % bucket
    $projectB = ClientCase::factory()->create();
    $projectB->attachContact($contact, CaseContactRole::Primary);
    $quoteB = Quote::factory()->for($projectB, 'case')->create(['number' => 'AN-F02-B', 'status' => QuoteStatus::Draft]);
    $quoteB->items()->createMany([
        ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Album 7', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quoteB->recalculateTotal();
    $quoteB->refresh()->snapshotVat();
    $quoteB->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    [$planB, [$rb1, $rb2]] = reviewPlan($projectB, [
        ['amount' => 10_000, 'quote_id' => $quoteB->id, 'due' => '2026-07-01'],
        ['amount' => 7_250, 'quote_id' => $quoteB->id, 'due' => '2026-08-01'],
    ]);
    app(MarkInstallmentPaid::class)($rb1->fresh(), SettledVia::Transfer, '2026-07-02', 'UEB-F02-B1');
    app(MarkInstallmentPaid::class)($rb2->fresh(), SettledVia::Transfer, '2026-08-02', 'UEB-F02-B2');

    $invB = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: $projectB,
        positions: [
            ['title' => 'Rate 1', 'installment' => $rb1->fresh(), 'vat_rate' => 700],
            ['title' => 'Rate 2', 'installment' => $rb2->fresh(), 'vat_rate' => null],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $settledB = app(SettlePaymentPlan::class)($planB->fresh(), [
        $rb1->public_id => ['action' => 'credit', 'amount' => 10_000],
        $rb2->public_id => ['action' => 'keep'],
    ], $admin);
    expect($settledB->isSettled())->toBeTrue();

    $invBFresh = $invB->fresh(['creditNotes', 'items', 'installments.plan']);
    $gsB = $invBFresh->creditNotes->sole();
    $vat7OnGs = collect($gsB->tax_lines)->firstWhere('rate', 700);
    expect((int) ($vat7OnGs['net'] ?? 0))->toBeLessThanOrEqual(5_000)
        ->and((int) ($vat7OnGs['vat'] ?? 0))->toBeLessThanOrEqual(350)
        ->and(InvoiceFigures::taxBucketsAllowCredit($invBFresh, $invBFresh->creditNotes))->toBeTrue();
});

it('X-F03: creditNotePreview honors own pending refund_token identically to creditNote() on single-VAT and mixed-VAT invoices', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'F03 Kunde', 'email' => 'f03@example.test']);

    // 1. Single-VAT invoice with pending UI attempt for positions: [1]
    $single = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Leistung A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Leistung B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    $singleInst = $single->installments()->sole();
    app(MarkInstallmentPaid::class)($singleInst, SettledVia::Stripe, '2026-12-20', 'pi_f03_s1', checkoutSessionId: 'cs_test_f03_s1');
    $singleSettlement = StripeCheckoutSettlement::query()->where('payment_installment_id', $singleInst->id)->sole();
    $item1 = $single->items->sortBy('sort_order')->first();

    CreditNoteRefundAttempt::query()->create([
        'invoice_id' => $single->id,
        'refund_installment_id' => null,
        'request_token' => 'tok-f03-single',
        'amount' => 11_900,
        'credited_item_ids' => [$item1->id],
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $singleSettlement->id,
            'session_id' => 'cs_test_f03_s1',
            'payment_intent_id' => 'pi_f03_s1',
            'amount' => 11_900,
            'step_key' => 'tok-f03-single',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    // Preview with matching refund_token -> 200 OK
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$single->public_id}/gutschrift/vorschau", [
            'positions' => [1],
            'amount' => 11_900,
            'refund_token' => 'tok-f03-single',
            'reason' => 'Wiederaufnahme Pos 1',
        ])
        ->assertOk();

    // Preview with mismatched selection under same refund_token -> 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$single->public_id}/gutschrift/vorschau", [
            'positions' => [2],
            'amount' => 11_900,
            'refund_token' => 'tok-f03-single',
            'reason' => 'Falsch',
        ])
        ->assertUnprocessable();

    // 2. Mixed-VAT invoice with pending UI full-credit attempt (credited_item_ids = null)
    $mixed = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        dueOn: '2026-12-31',
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    $mixedInst = $mixed->installments()->sole();
    app(MarkInstallmentPaid::class)($mixedInst, SettledVia::Stripe, '2026-12-20', 'pi_f03_m1', checkoutSessionId: 'cs_test_f03_m1');
    $mixedSettlement = StripeCheckoutSettlement::query()->where('payment_installment_id', $mixedInst->id)->sole();

    CreditNoteRefundAttempt::query()->create([
        'invoice_id' => $mixed->id,
        'refund_installment_id' => null,
        'request_token' => 'tok-f03-mixed',
        'amount' => 22_600,
        'credited_item_ids' => null,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $mixedSettlement->id,
            'session_id' => 'cs_test_f03_m1',
            'payment_intent_id' => 'pi_f03_m1',
            'amount' => 22_600,
            'step_key' => 'tok-f03-mixed',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$mixed->public_id}/gutschrift/vorschau", [
            'amount' => 22_600,
            'refund_token' => 'tok-f03-mixed',
            'reason' => 'Wiederaufnahme Vollgutschrift',
        ])
        ->assertOk();
});

it('X-F04: Stripe transport error leaves pending attempt without 500, SettlePaymentPlan refuses keep while pending exists, and resuming with credit closes cleanly without double refund', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'F04 Kunde', 'email' => 'f04@example.test']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = mixedRateQuoteForReview($project, 'AN-F04');

    [$plan, [$r1, $r2Open]] = reviewPlan($project, [
        ['amount' => 10_000, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
        ['amount' => 162_500, 'quote_id' => $quote->id, 'due' => '2026-10-01'],
    ]);
    $inv = app(IssueInvoice::class)($r1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_f04_s1', checkoutSessionId: 'cs_test_f04_s1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_f04_s1',
        'payment_intent_id' => 'pi_f04_s1',
        'amount' => 6_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $r1->id,
        'session_id' => 'cs_test_f04_s2',
        'payment_intent_id' => 'pi_f04_s2',
        'amount' => 4_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    // Step 1 succeeds (6_000), Step 2 throws ApiConnectionException (uncaught transport error previously)
    $transportClient = new class implements ClientInterface
    {
        public int $calls = 0;

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->calls++;
            if ($this->calls === 1) {
                return [json_encode(['id' => 're_f04_step1', 'object' => 'refund', 'amount' => 6_000, 'status' => 'succeeded']), 200, []];
            }

            throw ApiConnectionException::factory('Connection reset by peer');
        }
    };
    ApiRequestor::setHttpClient($transportClient);

    // Must throw ValidationException (422), NOT raw ApiConnectionException (500)
    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'credit', 'amount' => 10_000],
    ], $admin))->toThrow(ValidationException::class);

    $attempt = CreditNoteRefundAttempt::query()->where('invoice_id', $inv->id)->sole();
    expect($attempt->status)->toBe('pending')
        ->and($attempt->steps[0]['status'])->toBe('succeeded')
        ->and($attempt->steps[0]['stripe_refund_id'])->toBe('re_f04_step1')
        ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(0)
        ->and($plan->fresh()->isSettled())->toBeFalse();

    // Trying to close the plan with keep (or empty decisions) MUST fail with 422 while attempt is pending
    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'keep'],
    ], $admin))->toThrow(ValidationException::class);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [], $admin))
        ->toThrow(ValidationException::class);

    expect($plan->fresh()->isSettled())->toBeFalse();

    // Way out (no permanent deadlock): resuming with credit (10_000) reconciles Step 2 against Stripe,
    // documents Step 1 (6_000), refunds ONLY Step 2 (4_000), and closes the plan without double refund
    $resumeFake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_f04_step2', 'object' => 'refund', 'amount' => 4_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($resumeFake);

    $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
        $r1->public_id => ['action' => 'credit', 'amount' => 10_000],
    ], $admin);

    $notes = CreditNote::query()->where('invoice_id', $inv->id)->orderBy('id')->get();
    expect($settled->isSettled())->toBeTrue()
        ->and((int) $notes->sum('amount'))->toBe(10_000)
        ->and($notes->pluck('stripe_refund_id')->all())->toBe(['re_f04_step1', 're_f04_step2'])
        ->and($attempt->fresh()->status)->toBe('completed');
});

it('X-F05: creditNotePreview validates issued_on against notBeforeLatestCreditNote just like creditNote()', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'F05 Kunde', 'email' => 'f05@example.test']);

    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Leistung A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Leistung B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        attributes: ['issued_on' => now()->subDays(5)->toDateString()],
        dispatchRender: false,
    )->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, now()->subDays(4)->toDateString(), null);

    // 1. Before invoice issued_at -> 422 on issued_on
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/gutschrift/vorschau", [
            'positions' => [1],
            'amount' => 11_900,
            'issued_on' => now()->subDays(10)->toDateString(),
            'reason' => 'Vor Rechnung',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('issued_on');

    // Issue a credit note dated 2 days ago
    app(IssueCreditNote::class)($invoice->fresh(), 11_900, 'Pos 1', $admin, issuedOn: now()->subDays(2)->toDateString(), itemIds: [$invoice->items->first()->id]);

    // 2. Before latest credit note (3 days ago, even though after invoice date) -> 422 on issued_on
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/gutschrift/vorschau", [
            'positions' => [2],
            'amount' => 11_900,
            'issued_on' => now()->subDays(3)->toDateString(),
            'reason' => 'Vor letzter Gutschrift',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('issued_on');

    // 3. On or after latest credit note (yesterday) -> 200 OK
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/gutschrift/vorschau", [
            'positions' => [2],
            'amount' => 11_900,
            'issued_on' => now()->subDay()->toDateString(),
            'reason' => 'Nach letzter Gutschrift',
        ])
        ->assertOk();
});

it('Y-01 (Fund 1): SettlePaymentPlan reconciles pending attempts against Stripe before validation so 0-EUR transport failures unblock keep, changed Einbehalt, and dead UI attempts while preserving refunded amounts', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Y01 Kunde', 'email' => 'y01@example.test']);

    // Case A: 0-EUR transport failure on Step 1 -> Stripe returns [] -> keep succeeds and changed Einbehalt succeeds
    foreach (['keep', 'changed_einbehalt'] as $mode) {
        $project = ClientCase::factory()->create();
        $project->attachContact($contact, CaseContactRole::Primary);
        $quote = mixedRateQuoteForReview($project, "AN-Y01-{$mode}");

        [$plan, [$r1, $r2Open]] = reviewPlan($project, [
            ['amount' => 10_000, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
            ['amount' => 162_500, 'quote_id' => $quote->id, 'due' => '2026-10-01'],
        ]);
        $inv = app(IssueInvoice::class)($r1, dispatchRender: false)->fresh(['installments', 'items']);
        app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-02', "pi_y01_{$mode}", checkoutSessionId: "cs_test_y01_{$mode}");

        // Step 1 throws ApiConnectionException before Stripe ever received the refund
        ApiRequestor::setHttpClient(new class implements ClientInterface
        {
            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                throw ApiConnectionException::factory('Network unreachable');
            }
        });

        expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
            $r1->public_id => ['action' => 'credit', 'amount' => 10_000],
        ], $admin))->toThrow(ValidationException::class);

        expect(CreditNoteRefundAttempt::query()->where('invoice_id', $inv->id)->where('status', 'pending')->count())->toBe(1);

        // Stripe is reachable again and confirms 0 refunds exist
        if ($mode === 'keep') {
            $fake = new FakeStripeHttpClient([
                ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
            ]);
            ApiRequestor::setHttpClient($fake);

            $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
                $r1->public_id => ['action' => 'keep'],
            ], $admin);

            expect($settled->isSettled())->toBeTrue()
                ->and(CreditNote::query()->where('invoice_id', $inv->id)->count())->toBe(0)
                ->and(CreditNoteRefundAttempt::query()->where('invoice_id', $inv->id)->where('status', 'pending')->count())->toBe(0)
                ->and($fake->requests)->toHaveCount(1)
                ->and($fake->requests[0]['method'])->toBe('get');
        } else {
            $fake = new FakeStripeHttpClient([
                ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
                ['status' => 200, 'body' => ['id' => 're_y01_6k', 'object' => 'refund', 'amount' => 6_000, 'status' => 'succeeded']],
            ]);
            ApiRequestor::setHttpClient($fake);

            $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
                $r1->public_id => ['action' => 'credit', 'amount' => 6_000],
            ], $admin);

            $note = CreditNote::query()->where('invoice_id', $inv->id)->sole();
            expect($settled->isSettled())->toBeTrue()
                ->and((int) $note->amount)->toBe(6_000)
                ->and($note->stripe_refund_id)->toBe('re_y01_6k');
        }
    }

    // Case B: Step 1 (6_000) succeeded, Step 2 (4_000) had transport error -> studio stops at 6_000 (4_000 Einbehalt)
    // while keep (0 €) is still refused because 6_000 was already refunded
    $projectB = ClientCase::factory()->create();
    $projectB->attachContact($contact, CaseContactRole::Primary);
    $quoteB = mixedRateQuoteForReview($projectB, 'AN-Y01-B');
    [$planB, [$rb1, $rb2Open]] = reviewPlan($projectB, [
        ['amount' => 10_000, 'quote_id' => $quoteB->id, 'due' => '2026-08-01'],
        ['amount' => 162_500, 'quote_id' => $quoteB->id, 'due' => '2026-10-01'],
    ]);
    $invB = app(IssueInvoice::class)($rb1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($rb1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_y01_b1', checkoutSessionId: 'cs_test_y01_b1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $rb1->id)->delete();
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $rb1->id,
        'session_id' => 'cs_test_y01_b1',
        'payment_intent_id' => 'pi_y01_b1',
        'amount' => 6_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $rb1->id,
        'session_id' => 'cs_test_y01_b2',
        'payment_intent_id' => 'pi_y01_b2',
        'amount' => 4_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    ApiRequestor::setHttpClient(new class implements ClientInterface
    {
        public int $calls = 0;

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->calls++;
            if ($this->calls === 1) {
                return [json_encode(['id' => 're_y01_b1', 'object' => 'refund', 'amount' => 6_000, 'status' => 'succeeded']), 200, []];
            }

            throw ApiConnectionException::factory('Reset on step 2');
        }
    });

    expect(fn () => app(SettlePaymentPlan::class)($planB->fresh(), [
        $rb1->public_id => ['action' => 'credit', 'amount' => 10_000],
    ], $admin))->toThrow(ValidationException::class);

    // Trying keep reconciles Step 1 into GS-1 (6_000) and STILL refuses keep (422) so plan stays open
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
    ]));
    expect(fn () => app(SettlePaymentPlan::class)($planB->fresh(), [
        $rb1->public_id => ['action' => 'keep'],
    ], $admin))->toThrow(ValidationException::class);
    expect($planB->fresh()->isSettled())->toBeFalse()
        ->and((int) CreditNote::query()->where('invoice_id', $invB->id)->sole()->amount)->toBe(6_000);

    // Confirming credit: 6_000 closes the plan with 0 additional Stripe calls
    $fakeZero = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeZero);
    $settledB = app(SettlePaymentPlan::class)($planB->fresh(), [
        $rb1->public_id => ['action' => 'credit', 'amount' => 6_000],
    ], $admin);
    expect($settledB->isSettled())->toBeTrue()
        ->and($fakeZero->requests)->toBeEmpty();

    // Case C: Dead 0-EUR manual UI pending attempt does not block SettlePaymentPlan
    $projectC = ClientCase::factory()->create();
    $projectC->attachContact($contact, CaseContactRole::Primary);
    $quoteC = mixedRateQuoteForReview($projectC, 'AN-Y01-C');
    [$planC, [$rc1, $rc2Open]] = reviewPlan($projectC, [
        ['amount' => 10_000, 'quote_id' => $quoteC->id, 'due' => '2026-08-01'],
        ['amount' => 162_500, 'quote_id' => $quoteC->id, 'due' => '2026-10-01'],
    ]);
    $invC = app(IssueInvoice::class)($rc1, dispatchRender: false)->fresh(['installments', 'items']);
    app(MarkInstallmentPaid::class)($rc1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_y01_c1', checkoutSessionId: 'cs_test_y01_c1');
    $settC = StripeCheckoutSettlement::query()->where('payment_installment_id', $rc1->id)->sole();

    CreditNoteRefundAttempt::query()->create([
        'invoice_id' => $invC->id,
        'refund_installment_id' => null,
        'request_token' => 'tok-dead-ui-c',
        'amount' => 10_000,
        'credited_item_ids' => null,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $settC->id,
            'session_id' => 'cs_test_y01_c1',
            'payment_intent_id' => 'pi_y01_c1',
            'amount' => 10_000,
            'step_key' => 'tok-dead-ui-c',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_y01_c1', 'object' => 'refund', 'amount' => 10_000, 'status' => 'succeeded']],
    ]));
    $settledC = app(SettlePaymentPlan::class)($planC->fresh(), [
        $rc1->public_id => ['action' => 'credit', 'amount' => 10_000],
    ], $admin);
    expect($settledC->isSettled())->toBeTrue()
        ->and((int) CreditNote::query()->where('invoice_id', $invC->id)->sole()->amount)->toBe(10_000);
});

it('Y-02 (Fund 2): resuming a half-refunded pending attempt with without_stripe_refund=true sends zero Stripe refunds, records the prior refund ID and marks skipped', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Y02 Kunde', 'email' => 'y02@example.test']);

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

    $inst = $invoice->installments()->sole();
    app(MarkInstallmentPaid::class)($inst, SettledVia::Stripe, '2026-12-20', 'pi_y02_1', checkoutSessionId: 'cs_test_y02_1');
    StripeCheckoutSettlement::query()->where('payment_installment_id', $inst->id)->delete();
    $s1 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $inst->id,
        'session_id' => 'cs_test_y02_1',
        'payment_intent_id' => 'pi_y02_1',
        'amount' => 15_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);
    $s2 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $inst->id,
        'session_id' => 'cs_test_y02_2',
        'payment_intent_id' => 'pi_y02_2',
        'amount' => 7_600,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    // Run 1: Step 1 succeeds (re_sb_1), Step 2 throws ApiConnectionException -> 422, pending attempt kept
    ApiRequestor::setHttpClient(new class implements ClientInterface
    {
        public int $calls = 0;

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->calls++;
            if ($this->calls === 1) {
                return [json_encode(['id' => 're_sb_1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']), 200, []];
            }

            throw ApiConnectionException::factory('Timeout on step 2');
        }
    });

    expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 22_600, 'Vollstorno', $admin, idempotencyKey: 'tok-ui-y02'))
        ->toThrow(ValidationException::class);

    // Run 2: Studio refunded 7_600 manually in Stripe Dashboard and submits with without_stripe_refund = true
    $fakeShouldNotPost = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_sb_2_double_refund', 'object' => 'refund', 'amount' => 7_600, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeShouldNotPost);

    $note = app(IssueCreditNote::class)(
        $invoice->fresh(),
        22_600,
        'Vollstorno Rest manuell erstattet',
        $admin,
        idempotencyKey: 'tok-ui-y02',
        skipStripeRefund: true,
    );

    expect($fakeShouldNotPost->requests)->toBeEmpty()
        ->and((int) $note->amount)->toBe(22_600)
        ->and($note->stripe_refund_id)->toBe('re_sb_1')
        ->and($note->stripe_refund_skipped_at)->not->toBeNull()
        ->and($note->stripe_refund_skipped_by)->toBe($admin->id)
        ->and((int) $s1->fresh()->refunded_amount)->toBe(15_000)
        ->and((int) $s2->fresh()->refunded_amount)->toBe(0)
        ->and(CreditNoteRefundAttempt::query()->where('request_token', 'tok-ui-y02')->value('status'))->toBe('completed');

    // Idempotent replay returns the same note without calling Stripe
    $replay = app(IssueCreditNote::class)(
        $invoice->fresh(),
        22_600,
        'Vollstorno Rest manuell erstattet',
        $admin,
        idempotencyKey: 'tok-ui-y02',
        skipStripeRefund: true,
    );
    expect($replay->id)->toBe($note->id)
        ->and($fakeShouldNotPost->requests)->toBeEmpty();
});

it('Y-03 (Fund 3 Greta A): partially paid mixed-VAT invoice refuses credit note and cancel before document or Stripe with outside-Auri message, and direct Stripe refund webhook neither reopens nor double-refunds', function () {
    Bus::fake([RenderCreditNoteJob::class]);

    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Y03 Kunde', 'email' => 'y03@example.test']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = mixedRateQuoteForReview($project, 'AN-Y03');

    [$plan, [$k1, $k2]] = reviewPlan($project, [
        ['amount' => 50_000, 'quote_id' => $quote->id, 'due' => '2026-08-01'],
        ['amount' => 50_000, 'quote_id' => $quote->id, 'due' => '2026-09-01'],
    ]);
    app(MarkInstallmentPaid::class)($k1->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_y03_k1', checkoutSessionId: 'cs_test_y03_k1');
    $kombi = app(IssueInvoice::class)([$k1->fresh(), $k2->fresh()], dispatchRender: false)->fresh(['installments', 'items']);

    // Settle plan keeping k1 (k2 is cancelled -> paidAmount 50_000 < gross 100_000)
    $settled = app(SettlePaymentPlan::class)($plan->fresh(), [
        $k1->public_id => ['action' => 'keep'],
    ], $admin);
    expect($settled->isSettled())->toBeTrue();

    $fakeZero = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeZero);

    // 1. UI form shows outside-Auri block message
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$kombi->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($props['ownCreditBlockedMessage'] ?? '')->toContain('außerhalb von Auri');

    // 2. Credit note (UI, preview, REST, MCP, without_stripe_refund) -> 422 with outside-Auri message before Stripe/numbering
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$kombi->public_id}/gutschrift/vorschau", [
            'amount' => 50_000,
            'reason' => 'Vorschau teilbezahlt',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.amount.0', fn ($msg) => str_contains((string) $msg, 'außerhalb von Auri'));

    expect(fn () => app(IssueCreditNote::class)($kombi->fresh(), 50_000, 'Direkt', $admin, skipStripeRefund: true))
        ->toThrow(ValidationException::class, 'außerhalb von Auri');

    // 3. CancelInvoice -> 422 with outside-Auri message (not misleading "Gutschrift statt Storno")
    expect(fn () => app(CancelInvoice::class)($kombi->fresh(), CancellationKind::Void, 'Storno Versuch', $admin))
        ->toThrow(ValidationException::class, 'außerhalb von Auri');

    expect($fakeZero->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $kombi->id)->count())->toBe(0)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0)
        ->and($kombi->fresh()->isCancelled())->toBeFalse();

    // 4. Direct refund in Stripe Dashboard (charge.refunded / refund.created webhook) neither reopens the invoice nor refunds again
    app()->call([new ProcessStripeWebhookEvent([
        'id' => 'evt_y03_refund',
        'type' => 'charge.refunded',
        'data' => [
            'object' => [
                'id' => 'ch_y03_1',
                'payment_intent' => 'pi_y03_k1',
                'amount_refunded' => 50_000,
            ],
        ],
    ]), 'handle']);

    expect($k1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $k1->fresh()->paid_amount)->toBe(50_000)
        ->and($k2->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled)
        ->and($kombi->fresh()->isCancelled())->toBeFalse()
        ->and($fakeZero->requests)->toBeEmpty();
});

it('Y-04 (Restfund 2): partially paid imported mixed-VAT invoice shows the import hint instead of outside-Auri across UI, preview, credit note, and cancel', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Y04 Kunde', 'email' => 'y04@example.test']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $imported = app(ImportInvoice::class)(
        [
            'number' => 'IMP-MIX-Y04',
            'issued_on' => '2026-06-01',
            'due_on' => '2026-06-15',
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
        $project,
        null,
        $admin,
    );

    $installment = $imported->installments()->sole();
    app(MarkInstallmentPaid::class)($installment, SettledVia::Transfer, '2026-06-05', 'BANK-Y04', $admin, amount: 10_000);
    $imported = $imported->fresh(['installments', 'items', 'creditNotes']);

    // 1. UI form shows import hint (not outside-Auri)
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$imported->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($props['ownCreditBlockedMessage'] ?? '')
        ->toContain('importieren')
        ->not->toContain('außerhalb von Auri');

    // 2. Preview and IssueCreditNote return 422 with import hint before numbering
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$imported->public_id}/gutschrift/vorschau", [
            'amount' => 10_000,
            'reason' => 'Teilbezahlt importiert',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.amount.0', fn ($msg) => str_contains((string) $msg, 'importieren') && ! str_contains((string) $msg, 'außerhalb von Auri'));

    expect(fn () => app(IssueCreditNote::class)($imported->fresh(), 10_000, 'Direkt', $admin))
        ->toThrow(ValidationException::class, 'importieren');

    // 3. CancelInvoice also shows import hint (not outside-Auri)
    expect(fn () => app(CancelInvoice::class)($imported->fresh(), CancellationKind::Void, 'Storno', $admin))
        ->toThrow(ValidationException::class, 'importieren');

    expect(CreditNote::query()->where('invoice_id', $imported->id)->count())->toBe(0)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0);
});
