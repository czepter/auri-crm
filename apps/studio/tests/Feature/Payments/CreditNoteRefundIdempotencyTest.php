<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\CreditNoteSent;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request as McpRequest;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake([RenderCreditNoteJob::class]);
    Cache::store('redis')->flush();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_refund_idemp',
    ]);
    StudioSettings::forgetCurrent();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

function stripeCreditInvoice(string $intent = 'pi_refund_1', string $session = 'cs_refund_1'): Invoice
{
    $installment = creditableInstallment(SettledVia::Stripe, $intent, $session);
    $installment->invoice->contact->update(['email' => fake()->unique()->safeEmail()]);

    return $installment->invoice->fresh(['installments.stripeCheckoutSettlements', 'items']);
}

it('runs Stripe refund outside the DB transaction with metadata, never double-refunds on retry after >24h, and completes the credit note cleanly', function () {
    $invoice = stripeCreditInvoice('pi_retry_24h', 'cs_retry_24h');
    $admin = staffMember(StaffRole::Admin);

    $txBefore = DB::transactionLevel();
    $txDuringStripe = [];
    $stripeCalls = [];

    ApiRequestor::setHttpClient(new class($txDuringStripe, $stripeCalls) implements ClientInterface
    {
        public function __construct(public array &$txDuringStripe, public array &$stripeCalls) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->txDuringStripe[] = DB::transactionLevel();
            $this->stripeCalls[] = compact('method', 'absUrl', 'headers', 'params');

            return [json_encode([
                'id' => 're_tx2_fail_1',
                'object' => 'refund',
                'amount' => 20_000,
                'status' => 'succeeded',
            ]), 200, []];
        }
    });

    // Fail Tx2 right after Stripe succeeded (before CreditNote commits).
    $failAuditOnce = true;
    AuditLog::creating(function () use (&$failAuditOnce) {
        if ($failAuditOnce) {
            $failAuditOnce = false;
            throw new RuntimeException('DB write lost during credit note finalization');
        }
    });

    expect(fn () => app(IssueCreditNote::class)(
        $invoice,
        20_000,
        'Teilleistung entfallen',
        $admin,
        idempotencyKey: 'tok-partial-24h',
    ))->toThrow(RuntimeException::class, 'DB write lost during credit note finalization');

    expect($txDuringStripe)->toBe([$txBefore])
        ->and($stripeCalls)->toHaveCount(1)
        ->and($stripeCalls[0]['params']['metadata']['auri_refund_key'] ?? null)->toBe('tok-partial-24h')
        ->and(CreditNote::count())->toBe(0);

    // >24h later (past Stripe's 24h idempotency window): retry must make ZERO Stripe calls and finalize cleanly.
    $this->travel(25)->hours();

    $retryFake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($retryFake);

    $note = app(IssueCreditNote::class)(
        $invoice->fresh(),
        20_000,
        'Teilleistung entfallen',
        $admin,
        idempotencyKey: 'tok-partial-24h',
    );

    expect($retryFake->requests)->toHaveCount(0)
        ->and(CreditNote::count())->toBe(1)
        ->and($note->stripe_refund_id)->toBe('re_tx2_fail_1')
        ->and((int) $note->amount)->toBe(20_000)
        ->and((int) StripeCheckoutSettlement::query()->sole()->refunded_amount)->toBe(20_000);
});

it('reconciles across all Stripe refund pages after a crash between Stripe response and DB save (>24h), aborts without refunding when reconciliation fails, and finishes once reachable', function () {
    $invoice = stripeCreditInvoice('pi_crash_save', 'cs_crash_save');
    $admin = staffMember(StaffRole::Admin);

    $capturedKey = null;

    // Simulate process dying right after Stripe accepted POST /v1/refunds (before our code can persist re_page2).
    ApiRequestor::setHttpClient(new class($capturedKey) implements ClientInterface
    {
        public function __construct(public ?string &$capturedKey) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->capturedKey = $params['metadata']['auri_refund_key'] ?? null;
            Fiber::suspend();
        }
    });

    (new Fiber(fn () => app(IssueCreditNote::class)(
        $invoice,
        20_000,
        'Teilleistung nach Absturz',
        $admin,
        idempotencyKey: 'tok-crash-mid-save',
    )))->start();

    expect($capturedKey)->toBe('tok-crash-mid-save')
        ->and(CreditNote::count())->toBe(0);

    // >24h later: first retry hits Stripe 500 during reconciliation -> MUST abort with ValidationException and make ZERO POST /v1/refunds calls.
    $this->travel(26)->hours();

    $unreachableFake = new FakeStripeHttpClient([
        ['status' => 500, 'body' => ['error' => ['type' => 'api_error', 'message' => 'Stripe temporarily unavailable']]],
    ]);
    ApiRequestor::setHttpClient($unreachableFake);

    expect(fn () => app(IssueCreditNote::class)(
        $invoice->fresh(),
        20_000,
        'Teilleistung nach Absturz',
        $admin,
        idempotencyKey: 'tok-crash-mid-save',
    ))->toThrow(ValidationException::class);

    expect($unreachableFake->requests)->toHaveCount(1)
        ->and(strtolower($unreachableFake->requests[0]['method']))->toBe('get')
        ->and(CreditNote::count())->toBe(0);

    // Next retry: Stripe returns 2 pages of refunds; matching refund sits on page 2 -> MUST paginate, make ZERO POST /v1/refunds calls, and finalize CreditNote.
    $pagedFake = new FakeStripeHttpClient([
        [
            'status' => 200,
            'body' => [
                'object' => 'list',
                'has_more' => true,
                'data' => [
                    ['id' => 're_unrelated_1', 'object' => 'refund', 'amount' => 5_000, 'status' => 'succeeded', 'metadata' => ['auri_refund_key' => 'other-tok']],
                ],
            ],
        ],
        [
            'status' => 200,
            'body' => [
                'object' => 'list',
                'has_more' => false,
                'data' => [
                    ['id' => 're_page2_recovered', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded', 'metadata' => ['auri_refund_key' => 'tok-crash-mid-save']],
                ],
            ],
        ],
    ]);
    ApiRequestor::setHttpClient($pagedFake);

    // Studio reopening the form >24h later receives the pending refundToken so UI retry finishes without double-refunding.
    $formProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($formProps['refundToken'])->toBe('tok-crash-mid-save');

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Teilleistung nach Absturz',
            'refund_token' => $formProps['refundToken'],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($pagedFake->requests)->toHaveCount(2)
        ->and(strtolower($pagedFake->requests[0]['method']))->toBe('get')
        ->and(strtolower($pagedFake->requests[1]['method']))->toBe('get')
        ->and($pagedFake->requests[1]['params']['starting_after'] ?? null)->toBe('re_unrelated_1');

    $note = CreditNote::query()->sole();
    expect($note->stripe_refund_id)->toBe('re_page2_recovered')
        ->and((int) $note->amount)->toBe(20_000)
        ->and((int) StripeCheckoutSettlement::query()->sole()->refunded_amount)->toBe(20_000);
});

it('refunds two deliberately separate partial credit notes for the exact same amount through Stripe, even >24h apart', function () {
    $invoice = stripeCreditInvoice('pi_two_same', 'cs_two_same');
    $admin = staffMember(StaffRole::Admin);

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_same_amt_1', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_same_amt_2', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $props1 = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Erste Teilgutschrift',
            'refund_token' => $props1['refundToken'],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->travel(26)->hours();

    $props2 = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props2['refundToken'])->not->toBe($props1['refundToken']);

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Zweite Teilgutschrift',
            'refund_token' => $props2['refundToken'],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($fake->requests)->toHaveCount(2)
        ->and(CreditNote::query()->orderBy('id')->pluck('stripe_refund_id')->all())->toBe(['re_same_amt_1', 're_same_amt_2'])
        ->and((int) StripeCheckoutSettlement::query()->sole()->refunded_amount)->toBe(40_000);
});

it('guards against parallel clicks with the same token and reserves pending refund amounts against concurrent different-token requests', function () {
    $invoice = stripeCreditInvoice('pi_parallel', 'cs_parallel');
    $admin = staffMember(StaffRole::Admin);

    // 1. Same token submitted twice: 1 Stripe refund, 1 CreditNote.
    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_par_1', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $first = app(IssueCreditNote::class)($invoice, 20_000, 'Doppelklick', $admin, idempotencyKey: 'tok-double-click');
    $second = app(IssueCreditNote::class)($invoice->fresh(), 20_000, 'Doppelklick', $admin, idempotencyKey: 'tok-double-click');

    expect($second->id)->toBe($first->id)
        ->and($fake->requests)->toHaveCount(1)
        ->and(CreditNote::count())->toBe(1);

    // 2. Pending attempt reserves all but 5_000 of remaining -> parallel different-token request for 10_000 MUST be refused before touching Stripe.
    $reserveAmount = $invoice->paidAmount() - 25_000;
    ApiRequestor::setHttpClient(new class implements ClientInterface
    {
        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            Fiber::suspend();
        }
    });

    (new Fiber(fn () => app(IssueCreditNote::class)(
        $invoice->fresh(),
        $reserveAmount,
        'Hängender Versuch',
        $admin,
        idempotencyKey: 'tok-pending-reserve',
    )))->start();

    $uncheckableFake = new FakeStripeHttpClient([
        ['status' => 500, 'body' => ['error' => ['type' => 'api_error', 'message' => 'Stripe temporarily unavailable']]],
    ]);
    ApiRequestor::setHttpClient($uncheckableFake);

    expect(fn () => app(IssueCreditNote::class)(
        $invoice->fresh(),
        10_000,
        'Konkurrierender Tab',
        $admin,
        idempotencyKey: 'tok-other-tab',
    ))->toThrow(ValidationException::class);

    $postCalls = array_filter($uncheckableFake->requests, fn (array $r) => strtolower($r['method']) === 'post');
    expect($postCalls)->toBeEmpty();
});

it('handles manual-only and mixed Stripe plus transfer payments without double-refunding', function () {
    $admin = staffMember(StaffRole::Admin);

    // Part A: manual-only payment (transfer) — double-click deduplicates, two separate same-amount credits both succeed, zero Stripe calls.
    $manualInstallment = creditableInstallment(SettledVia::Transfer);
    $manualInstallment->invoice->contact->update(['email' => fake()->unique()->safeEmail()]);
    $manualInvoice = $manualInstallment->invoice;
    $noStripe = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($noStripe);

    $m1 = app(IssueCreditNote::class)($manualInvoice, 20_000, 'Manuell 1', $admin, idempotencyKey: 'tok-manual-1');
    $m1Dup = app(IssueCreditNote::class)($manualInvoice->fresh(), 20_000, 'Manuell 1', $admin, idempotencyKey: 'tok-manual-1');
    $m2 = app(IssueCreditNote::class)($manualInvoice->fresh(), 20_000, 'Manuell 2', $admin, idempotencyKey: 'tok-manual-2');

    expect($m1Dup->id)->toBe($m1->id)
        ->and($m2->id)->not->toBe($m1->id)
        ->and($noStripe->requests)->toHaveCount(0)
        ->and($manualInvoice->fresh()->creditNotes()->count())->toBe(2);

    // Part B: mixed invoice (30_000 Stripe + 20_000 transfer = 50_000) — Tx2 fails after Stripe refunds 30_000, retry >24h makes ZERO Stripe calls.
    $plan = invoiceablePlan()->plan;
    $plan->installments()->delete();
    $plan->forceFill(['total' => 50_000])->save();
    $rStripe = $plan->installments()->create(['amount' => 30_000, 'due_on' => '2026-09-01', 'sort_order' => 0]);
    $rManual = $plan->installments()->create(['amount' => 20_000, 'due_on' => '2026-10-01', 'sort_order' => 1]);
    $mixedInvoice = app(IssueInvoice::class)(collect([$rStripe, $rManual]));
    $rStripe->fresh()->update(['status' => PaymentInstallmentStatus::Paid, 'settled_via' => SettledVia::Stripe, 'paid_on' => '2026-09-01', 'paid_amount' => 30_000, 'payment_reference' => 'pi_mixed_300']);
    $rManual->fresh()->update(['status' => PaymentInstallmentStatus::Paid, 'settled_via' => SettledVia::Transfer, 'paid_on' => '2026-09-02', 'paid_amount' => 20_000]);
    StripeCheckoutSettlement::create(['session_id' => 'cs_mixed_300', 'payment_installment_id' => $rStripe->id, 'payment_intent_id' => 'pi_mixed_300', 'amount' => 30_000, 'applied' => true]);

    $mixFake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_mixed_300', 'object' => 'refund', 'amount' => 30_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($mixFake);

    $failOnce = true;
    AuditLog::creating(function () use (&$failOnce) {
        if ($failOnce) {
            $failOnce = false;
            throw new RuntimeException('Tx2 failure on mixed credit note');
        }
    });

    expect(fn () => app(IssueCreditNote::class)($mixedInvoice->fresh(), 40_000, 'Mischgutschrift', $admin, idempotencyKey: 'tok-mix-1'))
        ->toThrow(RuntimeException::class);

    $this->travel(25)->hours();
    $zeroFake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($zeroFake);

    $mixedNote = app(IssueCreditNote::class)($mixedInvoice->fresh(), 40_000, 'Mischgutschrift', $admin, idempotencyKey: 'tok-mix-1');
    $remainingManualNote = app(IssueCreditNote::class)($mixedInvoice->fresh(), 10_000, 'Rest manuell', $admin, idempotencyKey: 'tok-mix-2');

    expect($zeroFake->requests)->toHaveCount(0)
        ->and($mixedNote->stripe_refund_id)->toBe('re_mixed_300')
        ->and($remainingManualNote->stripe_refund_id)->toBeNull();
});

it('prevents double Stripe refunds on API and MCP retries (>24h) while allowing two separate same-amount partial credit notes', function () {
    $admin = staffMember(StaffRole::Admin);
    $invoice = stripeCreditInvoice('pi_api_cn', 'cs_api_cn');

    useSurface(Surface::API);
    $bearer = 'Bearer '.$admin->createToken('mcp', [Capability::ManageContracts->value])->plainTextToken;

    // 1. API: Stripe succeeds, Tx2 fails -> EnsureIdempotentWrite drops claim -> retry >24h with same Idempotency-Key makes ZERO Stripe calls.
    $apiFake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_api_1', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_api_2', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($apiFake);

    $failApiOnce = true;
    AuditLog::creating(function () use (&$failApiOnce) {
        if ($failApiOnce) {
            $failApiOnce = false;
            throw new RuntimeException('DB lost after API Stripe refund');
        }
    });

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'api-cn-k1')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 20_000,
            'reason' => 'API Teilgutschrift 1',
        ])
        ->assertStatus(500);

    $this->travel(25)->hours();

    $retryRes = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'api-cn-k1')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 20_000,
            'reason' => 'API Teilgutschrift 1',
        ])
        ->assertCreated();

    expect($apiFake->requests)->toHaveCount(1)
        ->and($retryRes->json('data.amount'))->toBe(20_000)
        ->and(CreditNote::query()->where('invoice_id', $invoice->id)->sole()->stripe_refund_id)->toBe('re_api_1');

    // Second deliberately separate API partial credit note for the exact same amount with a new Idempotency-Key refunds again.
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'api-cn-k2')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 20_000,
            'reason' => 'API Teilgutschrift 2',
        ])
        ->assertCreated();

    expect($apiFake->requests)->toHaveCount(2)
        ->and(CreditNote::query()->where('invoice_id', $invoice->id)->orderBy('id')->pluck('stripe_refund_id')->all())
        ->toBe(['re_api_1', 're_api_2']);

    // 2. MCP issue_credit_note: retry >24h after partial failure never double-refunds; separate call for same amount refunds again.
    $mcpInvoice = stripeCreditInvoice('pi_mcp_cn', 'cs_mcp_cn');
    $mcpFake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_mcp_1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_mcp_2', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($mcpFake);
    request()->headers->set('Authorization', $bearer);

    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));

    $failMcpOnce = true;
    AuditLog::creating(function () use (&$failMcpOnce) {
        if ($failMcpOnce) {
            $failMcpOnce = false;
            throw new RuntimeException('DB lost after MCP Stripe refund');
        }
    });

    $mcpArgs = [
        'invoice' => $mcpInvoice->public_id,
        'amount' => 15_000,
        'reason' => 'MCP Teilgutschrift 1',
    ];

    $firstMcp = app()->call([$tool, 'handle'], ['request' => new McpRequest($mcpArgs)]);
    expect($firstMcp->isError())->toBeTrue();

    $this->travel(25)->hours();

    $retryMcp = app()->call([$tool, 'handle'], ['request' => new McpRequest($mcpArgs)]);
    expect($retryMcp->getStructuredContent()['created'] ?? null)->toBeTrue()
        ->and($mcpFake->requests)->toHaveCount(1)
        ->and(CreditNote::query()->where('invoice_id', $mcpInvoice->id)->sole()->stripe_refund_id)->toBe('re_mcp_1');

    $secondMcp = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $mcpInvoice->public_id,
        'amount' => 15_000,
        'reason' => 'MCP Teilgutschrift 2',
    ])]);
    expect($secondMcp->getStructuredContent()['created'] ?? null)->toBeTrue()
        ->and($mcpFake->requests)->toHaveCount(2)
        ->and(CreditNote::query()->where('invoice_id', $mcpInvoice->id)->orderBy('id')->pluck('stripe_refund_id')->all())
        ->toBe(['re_mcp_1', 're_mcp_2']);
});

it('A1: reconciles every pending attempt on the invoice under lock (release unrefunded, finalize refunded without mail, record partial multi-settlement, keep blocked if uncheckable)', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // 1. Unrefunded foreign pending attempt from SettlePaymentPlan (refund_installment_id != null) does NOT lock Studio form or new tokens.
    $inv1 = stripeCreditInvoice('pi_a1_unrefunded', 'cs_a1_unrefunded');
    $rate1 = $inv1->installments->firstOrFail();
    $settlement1 = $rate1->stripeCheckoutSettlements->firstOrFail();

    CreditNoteRefundAttempt::query()->create([
        'request_token' => 'settle:plan1:rate1',
        'invoice_id' => $inv1->id,
        'refund_installment_id' => $rate1->id,
        'amount' => 75_000,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $settlement1->id,
            'payment_intent_id' => 'pi_a1_unrefunded',
            'amount' => 75_000,
            'step_key' => 'settle:plan1:rate1',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    // Studio form must NOT inject the SettlePaymentPlan token.
    $formProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv1->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($formProps['refundToken'])->not->toBe('settle:plan1:rate1');

    // Stripe confirms 0 refunds for settle:plan1:rate1 -> stale reservation is freed and Studio full credit note succeeds.
    $fake1 = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['object' => 'list', 'data' => [], 'has_more' => false]],
        ['status' => 200, 'body' => ['id' => 're_a1_studio_full', 'object' => 'refund', 'amount' => 75_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake1);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$inv1->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$inv1->public_id}/gutschrift", [
            'amount' => 75_000,
            'reason' => 'Vollgutschrift nach verwaistem Plan-Versuch',
            'refund_token' => $formProps['refundToken'],
            'send' => false,
        ])
        ->assertSessionHasNoErrors();

    expect(CreditNoteRefundAttempt::query()->where('request_token', 'settle:plan1:rate1')->exists())->toBeFalse()
        ->and(CreditNote::query()->where('invoice_id', $inv1->id)->sole()->stripe_refund_id)->toBe('re_a1_studio_full')
        ->and($settlement1->fresh()->refunded_amount)->toBe(75_000);

    // 2. Foreign pending attempt ALREADY refunded at Stripe: reconciler finalizes it (no second refund, no client mail) and lets subsequent credit note use only remaining balance.
    $inv2 = stripeCreditInvoice('pi_a1_refunded', 'cs_a1_refunded');
    $settlement2 = $inv2->installments->firstOrFail()->stripeCheckoutSettlements->firstOrFail();

    CreditNoteRefundAttempt::query()->create([
        'request_token' => 'api:foreign-crashed-tok',
        'invoice_id' => $inv2->id,
        'amount' => 30_000,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $settlement2->id,
            'payment_intent_id' => 'pi_a1_refunded',
            'amount' => 30_000,
            'step_key' => 'api:foreign-crashed-tok',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    $fake2 = new FakeStripeHttpClient([
        ['status' => 200, 'body' => [
            'object' => 'list',
            'data' => [[
                'id' => 're_a1_foreign_300',
                'object' => 'refund',
                'amount' => 30_000,
                'status' => 'succeeded',
                'metadata' => ['auri_refund_key' => 'api:foreign-crashed-tok'],
            ]],
            'has_more' => false,
        ]],
        ['status' => 200, 'body' => ['id' => 're_a1_followup_200', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake2);

    $followup = app(IssueCreditNote::class)($inv2->fresh(), 20_000, 'Weitere Teilgutschrift', $admin, idempotencyKey: 'tok-a1-followup');

    $notes2 = CreditNote::query()->where('invoice_id', $inv2->id)->orderBy('id')->get();
    expect($notes2)->toHaveCount(2)
        ->and($notes2[0]->amount)->toBe(30_000)
        ->and($notes2[0]->stripe_refund_id)->toBe('re_a1_foreign_300')
        ->and($notes2[1]->id)->toBe($followup->id)
        ->and($notes2[1]->stripe_refund_id)->toBe('re_a1_followup_200')
        ->and($settlement2->fresh()->refunded_amount)->toBe(50_000);
    Notification::assertNotSentTo($inv2->contact, CreditNoteSent::class);

    // 3. Multi-settlement partial success: S1 refunded (40_000), S2 throws CardException (402) -> S1 is immediately booked as CreditNote and S2 is not stuck.
    $inv3 = stripeCreditInvoice('pi_a1_ms1', 'cs_a1_ms1');
    $rate3 = $inv3->installments->firstOrFail();
    $s3a = $rate3->stripeCheckoutSettlements->firstOrFail();
    $s3a->update(['amount' => 40_000]);
    $s3b = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $rate3->id,
        'session_id' => 'cs_a1_ms2',
        'payment_intent_id' => 'pi_a1_ms2',
        'amount' => 35_000,
        'applied' => true,
    ]);

    $fake3 = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_a1_ms1', 'object' => 'refund', 'amount' => 40_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'Charge already disputed']]],
        ['status' => 200, 'body' => ['id' => 're_a1_ms2_later', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake3);

    expect(fn () => app(IssueCreditNote::class)($inv3->fresh(), 60_000, 'Multi-Settlement', $admin, idempotencyKey: 'tok-a1-ms'))
        ->toThrow(ValidationException::class);

    $partialNote3 = CreditNote::query()->where('invoice_id', $inv3->id)->sole();
    expect($partialNote3->amount)->toBe(40_000)
        ->and($partialNote3->stripe_refund_id)->toBe('re_a1_ms1')
        ->and($s3a->fresh()->refunded_amount)->toBe(40_000)
        ->and($s3b->fresh()->refunded_amount)->toBe(0)
        ->and(CreditNoteRefundAttempt::query()->where('invoice_id', $inv3->id)->where('status', 'pending')->exists())->toBeFalse();

    // Remaining balance on S2 is immediately usable for a new credit note.
    $laterNote3 = app(IssueCreditNote::class)($inv3->fresh(), 15_000, 'Rest auf S2', $admin, idempotencyKey: 'tok-a1-ms-rest');
    expect($laterNote3->stripe_refund_id)->toBe('re_a1_ms2_later')
        ->and($s3b->fresh()->refunded_amount)->toBe(15_000);

    // 4. Uncheckable pending attempt (Stripe 500 on refunds->all): stays locked with clear ValidationException, ZERO POST /v1/refunds.
    $inv4 = stripeCreditInvoice('pi_a1_down', 'cs_a1_down');
    $settlement4 = $inv4->installments->firstOrFail()->stripeCheckoutSettlements->firstOrFail();

    CreditNoteRefundAttempt::query()->create([
        'request_token' => 'tok-a1-down-pending',
        'invoice_id' => $inv4->id,
        'amount' => 25_000,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $settlement4->id,
            'payment_intent_id' => 'pi_a1_down',
            'amount' => 25_000,
            'step_key' => 'tok-a1-down-pending',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    $fake4 = new FakeStripeHttpClient([
        ['status' => 500, 'body' => ['error' => ['type' => 'api_error', 'message' => 'Stripe down']]],
    ]);
    ApiRequestor::setHttpClient($fake4);

    expect(fn () => app(IssueCreditNote::class)($inv4->fresh(), 10_000, 'Neuer Versuch bei Ausfall', $admin, idempotencyKey: 'tok-a1-new'))
        ->toThrow(ValidationException::class);

    $postCalls4 = array_filter($fake4->requests, fn (array $r) => strtolower($r['method']) === 'post');
    expect($postCalls4)->toBeEmpty()
        ->and(CreditNoteRefundAttempt::query()->where('request_token', 'tok-a1-down-pending')->value('status'))->toBe('pending');
});

it('A3: detects replays under lock before max-amount validation (including 100% refunds) and sends CreditNoteSent only once', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // 1. Studio 100% credit note replay with same refund_token + send=true must succeed without 422 or duplicate mail.
    $invFull = stripeCreditInvoice('pi_a3_full', 'cs_a3_full');
    $fakeFull = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_a3_full', 'object' => 'refund', 'amount' => 75_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeFull);

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invFull->public_id}/gutschrift", [
            'amount' => 75_000,
            'reason' => 'Vollgutschrift',
            'refund_token' => 'tok-a3-full',
            'send' => true,
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invFull->public_id}/gutschrift", [
            'amount' => 75_000,
            'reason' => 'Vollgutschrift',
            'refund_token' => 'tok-a3-full',
            'send' => true,
        ])
        ->assertSessionHasNoErrors();

    expect($fakeFull->requests)->toHaveCount(1)
        ->and(CreditNote::query()->where('invoice_id', $invFull->id)->count())->toBe(1);
    Notification::assertSentToTimes($invFull->contact, CreditNoteSent::class, 1);

    // 2. Studio <=50% credit note replay with send=true must not send CreditNoteSent a second time.
    $invHalf = stripeCreditInvoice('pi_a3_half', 'cs_a3_half');
    $fakeHalf = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_a3_half', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeHalf);

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invHalf->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Teilgutschrift',
            'refund_token' => 'tok-a3-half',
            'send' => true,
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invHalf->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Teilgutschrift',
            'refund_token' => 'tok-a3-half',
            'send' => true,
        ])
        ->assertSessionHasNoErrors();

    Notification::assertSentToTimes($invHalf->contact, CreditNoteSent::class, 1);

    // 3. API 100% credit note replay >24h later (after EnsureIdempotentWrite window) succeeds without 422, duplicate refund, or duplicate mail.
    $invApi = stripeCreditInvoice('pi_a3_api', 'cs_a3_api');
    $fakeApi = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_a3_api', 'object' => 'refund', 'amount' => 75_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeApi);

    useSurface(Surface::API);
    $bearer = 'Bearer '.$admin->createToken('a3-api', [Capability::ManageContracts->value])->plainTextToken;

    $firstApi = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'api-a3-full')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'amount' => 75_000,
            'reason' => 'API Vollgutschrift',
            'send' => true,
        ])
        ->assertCreated();

    $this->travel(25)->hours();

    $replayApi = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'api-a3-full')
        ->postJson("/api/invoices/{$invApi->public_id}/credit-notes", [
            'amount' => 75_000,
            'reason' => 'API Vollgutschrift',
            'send' => true,
        ])
        ->assertCreated();

    expect($replayApi->json('data.id'))->toBe($firstApi->json('data.id'))
        ->and($fakeApi->requests)->toHaveCount(1);
    Notification::assertSentToTimes($invApi->contact, CreditNoteSent::class, 1);
});

it('A4: supports optional request_token on MCP issue_credit_note and clearly reports replays (<=24h and >24h) without refunding twice', function () {
    $admin = staffMember(StaffRole::Admin);
    $invoice = stripeCreditInvoice('pi_a4_mcp', 'cs_a4_mcp');
    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_a4_1', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_a4_2', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    useSurface(Surface::API);
    $bearer = 'Bearer '.$admin->createToken('a4-mcp', [Capability::ManageContracts->value])->plainTextToken;
    request()->headers->set('Authorization', $bearer);

    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
    $properties = $tool->toArray()['inputSchema']['properties'] ?? [];
    expect($properties)->toHaveKey('request_token');

    $baseArgs = [
        'invoice' => $invoice->public_id,
        'amount' => 15_000,
        'reason' => 'Kulanz',
    ];

    // 1. First call without request_token creates CreditNote #1 and refunds once.
    $call1 = app()->call([$tool, 'handle'], ['request' => new McpRequest($baseArgs)]);
    $data1 = $call1->getStructuredContent();
    expect($data1['created'] ?? null)->toBeTrue()
        ->and($fake->requests)->toHaveCount(1);

    // 2. Identical repeat within 24h: NO second refund, created=false, clear notice pointing to request_token.
    $call2 = app()->call([$tool, 'handle'], ['request' => new McpRequest($baseArgs)]);
    $data2 = $call2->getStructuredContent();
    expect($fake->requests)->toHaveCount(1)
        ->and($data2['created'] ?? null)->toBeFalse()
        ->and($data2['creditNote']['id'] ?? null)->toBe($data1['creditNote']['id'])
        ->and($data2['notice'] ?? '')->toContain('request_token');

    // 3. Identical repeat >24h later (72h): STILL NO second refund, created=false, clear notice pointing to request_token.
    $this->travel(72)->hours();
    $call3 = app()->call([$tool, 'handle'], ['request' => new McpRequest($baseArgs)]);
    $data3 = $call3->getStructuredContent();
    expect($fake->requests)->toHaveCount(1)
        ->and($data3['created'] ?? null)->toBeFalse()
        ->and($data3['creditNote']['id'] ?? null)->toBe($data1['creditNote']['id'])
        ->and($data3['notice'] ?? '')->toContain('request_token');

    // 4. Deliberately separate second partial credit note with identical amount & reason + distinct request_token refunds a second time.
    $call4 = app()->call([$tool, 'handle'], ['request' => new McpRequest($baseArgs + ['request_token' => 'kulanz-2'])]);
    $data4 = $call4->getStructuredContent();
    expect($fake->requests)->toHaveCount(2)
        ->and($data4['created'] ?? null)->toBeTrue()
        ->and($data4['creditNote']['id'] ?? null)->not->toBe($data1['creditNote']['id'])
        ->and(CreditNote::query()->where('invoice_id', $invoice->id)->orderBy('id')->pluck('stripe_refund_id')->all())
        ->toBe(['re_a4_1', 're_a4_2']);

    // 5. Repeat of request_token='kulanz-2' >24h later replays cleanly without a third refund.
    $this->travel(25)->hours();
    $call5 = app()->call([$tool, 'handle'], ['request' => new McpRequest($baseArgs + ['request_token' => 'kulanz-2'])]);
    $data5 = $call5->getStructuredContent();
    expect($fake->requests)->toHaveCount(2)
        ->and($data5['created'] ?? null)->toBeFalse()
        ->and($data5['creditNote']['id'] ?? null)->toBe($data4['creditNote']['id'])
        ->and($data5['notice'] ?? '')->toContain('request_token');
});

it('Fund 1: never reuses a completed old refund_token in creditNoteForm across multi-settlement partial success (R==X and R!=X) or crash-plus-changed-selection while keeping true replays idempotent', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // 1. Multi-settlement partial success with R == X (20_000 finalized, 20_000 remaining): must mint fresh token and refund second 20_000 instead of silently swallowing it.
    $invEq = stripeCreditInvoice('pi_f1_eq_1', 'cs_f1_eq_1');
    $rateEq = $invEq->installments->firstOrFail();
    $sEq1 = $rateEq->stripeCheckoutSettlements->firstOrFail();
    $sEq1->update(['amount' => 20_000]);
    $sEq2 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $rateEq->id,
        'session_id' => 'cs_f1_eq_2',
        'payment_intent_id' => 'pi_f1_eq_2',
        'amount' => 55_000,
        'applied' => true,
    ]);

    $formEq0 = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invEq->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    $tokEq1 = $formEq0['refundToken'];

    $fakeEq = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_f1_eq_1', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'Temporary card error']]],
        ['status' => 200, 'body' => ['id' => 're_f1_eq_2', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeEq);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invEq->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invEq->public_id}/gutschrift", [
            'amount' => 40_000,
            'reason' => 'Zwei Positionen',
            'refund_token' => $tokEq1,
        ])
        ->assertRedirect("/rechnungen/{$invEq->public_id}/gutschrift/neu")
        ->assertSessionHasErrors('amount');

    $formEq1 = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invEq->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    expect($formEq1['refundToken'])->not->toBe($tokEq1);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invEq->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invEq->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Restposition R == X',
            'refund_token' => $formEq1['refundToken'],
        ])
        ->assertSessionHasNoErrors();

    expect(CreditNote::query()->where('invoice_id', $invEq->id)->orderBy('id')->pluck('stripe_refund_id')->all())
        ->toBe(['re_f1_eq_1', 're_f1_eq_2'])
        ->and($sEq1->fresh()->refunded_amount)->toBe(20_000)
        ->and($sEq2->fresh()->refunded_amount)->toBe(20_000);

    // 2. Multi-settlement partial success with R != X (50_000 finalized, 25_000 remaining): must mint fresh token and avoid 422 loop.
    $invNeq = stripeCreditInvoice('pi_f1_neq_1', 'cs_f1_neq_1');
    $rateNeq = $invNeq->installments->firstOrFail();
    $sNeq1 = $rateNeq->stripeCheckoutSettlements->firstOrFail();
    $sNeq1->update(['amount' => 50_000]);
    $sNeq2 = StripeCheckoutSettlement::query()->create([
        'payment_installment_id' => $rateNeq->id,
        'session_id' => 'cs_f1_neq_2',
        'payment_intent_id' => 'pi_f1_neq_2',
        'amount' => 25_000,
        'applied' => true,
    ]);

    $tokNeq1 = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invNeq->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props']['refundToken'];

    $fakeNeq = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_f1_neq_1', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
        ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'Temporary card error']]],
        ['status' => 200, 'body' => ['id' => 're_f1_neq_2', 'object' => 'refund', 'amount' => 25_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeNeq);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invNeq->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invNeq->public_id}/gutschrift", [
            'amount' => 75_000,
            'reason' => 'Alles',
            'refund_token' => $tokNeq1,
        ])
        ->assertRedirect("/rechnungen/{$invNeq->public_id}/gutschrift/neu")
        ->assertSessionHasErrors('amount');

    $tokNeq2 = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invNeq->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props']['refundToken'];

    expect($tokNeq2)->not->toBe($tokNeq1);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invNeq->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invNeq->public_id}/gutschrift", [
            'amount' => 25_000,
            'reason' => 'Restposition R != X',
            'refund_token' => $tokNeq2,
        ])
        ->assertSessionHasNoErrors();

    expect(CreditNote::query()->where('invoice_id', $invNeq->id)->orderBy('id')->pluck('stripe_refund_id')->all())
        ->toBe(['re_f1_neq_1', 're_f1_neq_2'])
        ->and($sNeq2->fresh()->refunded_amount)->toBe(25_000);

    // 3. Crash after Stripe refund (X = 20_000) + changed selection (Y = 50_000 != X): T1 finalized as completed -> redirect GET must mint fresh token for both R==X and R!=X.
    $invCrash = stripeCreditInvoice('pi_f1_crash', 'cs_f1_crash');
    $sCrash = $invCrash->installments->firstOrFail()->stripeCheckoutSettlements->firstOrFail();

    CreditNoteRefundAttempt::query()->create([
        'request_token' => 'tok-f1-crash-1',
        'invoice_id' => $invCrash->id,
        'amount' => 20_000,
        'status' => 'pending',
        'steps' => [[
            'settlement_id' => $sCrash->id,
            'payment_intent_id' => 'pi_f1_crash',
            'amount' => 20_000,
            'step_key' => 'tok-f1-crash-1',
            'status' => 'pending',
            'stripe_refund_id' => null,
        ]],
    ]);

    $tokCrashReopen = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props']['refundToken'];
    expect($tokCrashReopen)->toBe('tok-f1-crash-1');

    $fakeCrash = new FakeStripeHttpClient([
        ['status' => 200, 'body' => [
            'object' => 'list',
            'data' => [[
                'id' => 're_f1_crash_200',
                'object' => 'refund',
                'amount' => 20_000,
                'status' => 'succeeded',
                'metadata' => ['auri_refund_key' => 'tok-f1-crash-1'],
            ]],
            'has_more' => false,
        ]],
        ['status' => 200, 'body' => ['id' => 're_f1_crash_second_200', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_f1_crash_third_150', 'object' => 'refund', 'amount' => 15_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeCrash);

    // Changed selection Y=50_000 != X=20_000 finalizes tok-f1-crash-1 as completed and throws creditNoteTokenMismatch.
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invCrash->public_id}/gutschrift", [
            'amount' => 50_000,
            'reason' => 'Geänderte Auswahl',
            'refund_token' => $tokCrashReopen,
        ])
        ->assertRedirect("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->assertSessionHasErrors('amount');

    $tokAfterMismatch = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props']['refundToken'];
    expect($tokAfterMismatch)->not->toBe('tok-f1-crash-1');

    // Follow-up R == X (20_000) succeeds and refunds a second time.
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invCrash->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Zweite Teilgutschrift R==X',
            'refund_token' => $tokAfterMismatch,
        ])
        ->assertSessionHasNoErrors();

    // True double-click replay with the SAME token still deduplicates cleanly (zero third refund).
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invCrash->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Zweite Teilgutschrift R==X',
            'refund_token' => $tokAfterMismatch,
        ])
        ->assertSessionHasNoErrors();

    // Fresh form + R != X (15_000) succeeds cleanly.
    $tokThird = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props']['refundToken'];

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invCrash->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invCrash->public_id}/gutschrift", [
            'amount' => 15_000,
            'reason' => 'Dritte Teilgutschrift R!=X',
            'refund_token' => $tokThird,
        ])
        ->assertSessionHasNoErrors();

    expect(CreditNote::query()->where('invoice_id', $invCrash->id)->orderBy('id')->pluck('stripe_refund_id')->all())
        ->toBe(['re_f1_crash_200', 're_f1_crash_second_200', 're_f1_crash_third_150'])
        ->and($sCrash->fresh()->refunded_amount)->toBe(55_000);
});

it('F-04: accurately allocates unambiguous v0.27.2 legacy Stripe credit notes and flags ambiguous ones for review without guessing', function () {
    $migration = require database_path('migrations/2026_12_28_150000_add_refunded_amount_to_stripe_checkout_settlements_table.php');
    $admin = staffMember(StaffRole::Admin);

    // 1. v0.27.2 multi-rate Checkout invoice with SettlePaymentPlan credit note targeting Rate 2 specifically.
    $invMulti = stripeCreditInvoice('pi_f04_r1', 'cs_test_f04_r1');
    $r1 = $invMulti->installments->firstOrFail();
    DB::table('payment_installments')->where('id', $r1->id)->update(['amount' => 25_000, 'paid_amount' => 25_000]);
    $scs1 = $r1->stripeCheckoutSettlements->firstOrFail();
    $scs1->update(['amount' => 25_000, 'refunded_amount' => 0]);

    $r2 = PaymentInstallment::create([
        'payment_plan_id' => $r1->payment_plan_id,
        'invoice_id' => $invMulti->id,
        'title' => 'Restzahlung',
        'amount' => 25_000,
        'paid_amount' => 25_000,
        'status' => PaymentInstallmentStatus::Paid,
        'settled_via' => SettledVia::Stripe,
        'paid_on' => now()->toDateString(),
        'due_on' => now()->toDateString(),
        'payment_reference' => 'pi_f04_r2',
        'stripe_checkout_session_id' => 'cs_test_f04_r2',
        'sort_order' => 2,
    ]);
    DB::table('payment_plans')->where('id', $r1->payment_plan_id)->update(['total' => 50_000]);
    $scs2 = StripeCheckoutSettlement::create([
        'payment_installment_id' => $r2->id,
        'session_id' => 'cs_test_f04_r2',
        'payment_intent_id' => 'pi_f04_r2',
        'amount' => 25_000,
        'applied' => true,
        'refunded_amount' => 0,
    ]);
    $cnRate2 = CreditNote::create([
        'invoice_id' => $invMulti->id,
        'number' => 'GS-F04-1',
        'issued_at' => now(),
        'amount' => 25_000,
        'reason' => 'Abwicklung Rate 2',
        'stripe_refund_id' => 're_f04_r2',
        'settlement_key' => "settle:{$r1->plan->public_id}:{$r2->public_id}",
    ]);

    // 2. v0.27.2 mixed invoice: Manual Stripe Rate 1 (no Checkout settlement) + Checkout Rate 2, credit note with settlement_key for manual Rate 1.
    $invMixedKey = stripeCreditInvoice('pi_f04_mix_r2', 'cs_test_f04_mix_r2');
    $mixR2 = $invMixedKey->installments->firstOrFail();
    DB::table('payment_installments')->where('id', $mixR2->id)->update(['amount' => 30_000, 'paid_amount' => 30_000, 'sort_order' => 2]);
    $mixScs2 = $mixR2->stripeCheckoutSettlements->firstOrFail();
    $mixScs2->update(['amount' => 30_000, 'refunded_amount' => 0]);

    $mixR1 = PaymentInstallment::create([
        'payment_plan_id' => $mixR2->payment_plan_id,
        'invoice_id' => $invMixedKey->id,
        'title' => 'Anzahlung manuell Stripe',
        'amount' => 20_000,
        'paid_amount' => 20_000,
        'status' => PaymentInstallmentStatus::Paid,
        'settled_via' => SettledVia::Stripe,
        'paid_on' => now()->toDateString(),
        'due_on' => now()->toDateString(),
        'payment_reference' => 'pi_f04_mix_manual_1',
        'sort_order' => 1,
    ]);
    DB::table('payment_plans')->where('id', $mixR2->payment_plan_id)->update(['total' => 50_000]);
    $cnMixKey = CreditNote::create([
        'invoice_id' => $invMixedKey->id,
        'number' => 'GS-F04-2',
        'issued_at' => now(),
        'amount' => 20_000,
        'reason' => 'Abwicklung manuelle Rate 1',
        'stripe_refund_id' => 're_f04_mix_1',
        'settlement_key' => "settle:{$mixR2->plan->public_id}:{$mixR1->public_id}",
    ]);

    // 3. v0.27.2 ambiguous invoice: Manual Stripe Rate 1 + Checkout Rate 2 with NULL settlement_key -> MUST NOT guess, MUST flag for Studio review.
    $invAmbig = stripeCreditInvoice('pi_f04_amb_r2', 'cs_test_f04_amb_r2');
    $ambR2 = $invAmbig->installments->firstOrFail();
    DB::table('payment_installments')->where('id', $ambR2->id)->update(['amount' => 30_000, 'paid_amount' => 30_000, 'sort_order' => 2]);
    $ambScs2 = $ambR2->stripeCheckoutSettlements->firstOrFail();
    $ambScs2->update(['amount' => 30_000, 'refunded_amount' => 0]);

    PaymentInstallment::create([
        'payment_plan_id' => $ambR2->payment_plan_id,
        'invoice_id' => $invAmbig->id,
        'title' => 'Anzahlung manuell Stripe',
        'amount' => 20_000,
        'paid_amount' => 20_000,
        'status' => PaymentInstallmentStatus::Paid,
        'settled_via' => SettledVia::Stripe,
        'paid_on' => now()->toDateString(),
        'due_on' => now()->toDateString(),
        'payment_reference' => 'pi_f04_amb_manual_1',
        'sort_order' => 1,
    ]);
    DB::table('payment_plans')->where('id', $ambR2->payment_plan_id)->update(['total' => 50_000]);
    $cnAmbig = CreditNote::create([
        'invoice_id' => $invAmbig->id,
        'number' => 'GS-F04-3',
        'issued_at' => now(),
        'amount' => 15_000,
        'reason' => 'Alt-Gutschrift ohne Zuordnung',
        'stripe_refund_id' => 're_f04_amb_1',
        'settlement_key' => null,
    ]);

    // 4. v0.27.2 unambiguous single Stripe Checkout rate with NULL settlement_key.
    $invSingle = stripeCreditInvoice('pi_f04_single', 'cs_test_f04_single');
    $singleScs = $invSingle->installments->firstOrFail()->stripeCheckoutSettlements->firstOrFail();
    $singleScs->update(['amount' => 50_000, 'refunded_amount' => 0]);
    $cnSingle = CreditNote::create([
        'invoice_id' => $invSingle->id,
        'number' => 'GS-F04-4',
        'issued_at' => now(),
        'amount' => 20_000,
        'reason' => 'Teilgutschrift eindeutig',
        'stripe_refund_id' => 're_f04_single',
        'settlement_key' => null,
    ]);

    // Re-run the v0.27.2 -> v0.28.0 migration from scratch on these seeded legacy rows.
    $migration->down();
    $migration->up();

    expect($scs1->fresh()->refunded_amount)->toBe(0)
        ->and($scs2->fresh()->refunded_amount)->toBe(25_000)
        ->and($cnRate2->fresh()->refund_allocation_unclear)->toBeFalse()
        ->and($mixScs2->fresh()->refunded_amount)->toBe(0)
        ->and($cnMixKey->fresh()->refund_allocation_unclear)->toBeFalse()
        ->and($ambScs2->fresh()->refunded_amount)->toBe(0)
        ->and($cnAmbig->fresh()->refund_allocation_unclear)->toBeTrue()
        ->and($singleScs->fresh()->refunded_amount)->toBe(20_000)
        ->and($cnSingle->fresh()->refund_allocation_unclear)->toBeFalse();

    // Subsequent credit note on invMulti MUST refund pi_f04_r1 (NOT already-refunded pi_f04_r2).
    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_f04_r1_now', 'object' => 'refund', 'amount' => 25_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    app(IssueCreditNote::class)($invMulti->fresh(), 25_000, 'Rest Rate 1', $admin, idempotencyKey: 'tok-f04-r1');
    expect($fake->requests[0]['params']['payment_intent'] ?? null)->toBe('pi_f04_r1');

    // Studio UI surfaces review flag on ambiguous invoice detail and credit-note builder.
    $showProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invAmbig->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $builderProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invAmbig->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    expect($showProps['invoice']['stripeRefundReviewNeeded'] ?? false)->toBeTrue()
        ->and($builderProps['invoice']['stripeRefundReviewNeeded'] ?? false)->toBeTrue();
});

it('F-06: handles Stripe mode switches without 500 in Checkout and CreditNote and handles charge_already_refunded with 422 plus optional skipStripeRefund', function () {
    $admin = staffMember(StaffRole::Admin);

    // 1. CreateInstallmentCheckoutSession skips stale cs_test_* session after switching Studio to live mode.
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'live',
        'payments_stripe_live_secret_key' => 'sk_live_f06_key',
        'payments_stripe_test_secret_key' => 'sk_test_f06_key',
    ]);
    StudioSettings::forgetCurrent();

    $openInvoice = stripeCreditInvoice('pi_f06_setup', 'cs_test_f06_setup');
    $openRate = $openInvoice->installments->firstOrFail();
    DB::table('stripe_checkout_settlements')->where('payment_installment_id', $openRate->id)->delete();
    DB::table('payment_installments')->where('id', $openRate->id)->update([
        'status' => PaymentInstallmentStatus::Invoiced->value,
        'paid_amount' => 0,
        'paid_on' => null,
        'settled_via' => null,
        'payment_reference' => null,
        'stripe_checkout_session_id' => 'cs_test_old_before_live',
    ]);
    $openRate->refresh();
    StripeCheckoutSession::create([
        'payment_installment_id' => $openRate->id,
        'session_id' => 'cs_test_old_before_live',
        'amount' => $openRate->amount,
        'created_at' => now()->subMinutes(10),
    ]);

    $fakeCheckout = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 'cs_live_new_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/live-1']],
    ]);
    ApiRequestor::setHttpClient($fakeCheckout);

    $url = app(CreateInstallmentCheckoutSession::class)($openRate, 'https://portal.test/ok', 'https://portal.test/cancel');
    expect($url)->toBe('https://checkout.stripe.test/live-1')
        ->and($fakeCheckout->requests)->toHaveCount(1)
        ->and($fakeCheckout->requests[0]['method'])->toBe('post');

    // 2. IssueCreditNote uses stored live key for a cs_live_* settlement even when Studio is in test mode.
    StudioSettings::query()->first()->update([
        'payments_stripe_mode' => 'test',
        'payments_stripe_live_secret_key' => 'sk_live_f06_stored',
        'payments_stripe_test_secret_key' => 'sk_test_f06_active',
    ]);
    StudioSettings::forgetCurrent();

    $liveInvoice = stripeCreditInvoice('pi_live_f06', 'cs_live_f06');
    $fakeLiveRefund = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_live_f06_ok', 'object' => 'refund', 'amount' => 10_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeLiveRefund);

    $liveNote = app(IssueCreditNote::class)($liveInvoice, 10_000, 'Live-Gutschrift im Testmodus', $admin, idempotencyKey: 'tok-f06-live-in-test');
    expect($liveNote->stripe_refund_id)->toBe('re_live_f06_ok')
        ->and($fakeLiveRefund->requests[0]['headers'])->toContain('Authorization: Bearer sk_live_f06_stored');

    // 3. Externally refunded charge (charge_already_refunded) returns 422 (NOT 500) on Admin & API, and without_stripe_refund creates the receipt cleanly.
    StudioSettings::query()->first()->update(['payments_stripe_mode' => 'test']);
    StudioSettings::forgetCurrent();

    $extInvoice = stripeCreditInvoice('pi_ext_refunded', 'cs_test_ext_refunded');
    $fakeAlready = new FakeStripeHttpClient([
        ['status' => 400, 'body' => ['error' => ['type' => 'invalid_request_error', 'code' => 'charge_already_refunded', 'message' => 'Charge has already been refunded.']]],
        ['status' => 400, 'body' => ['error' => ['type' => 'invalid_request_error', 'code' => 'charge_already_refunded', 'message' => 'Charge has already been refunded.']]],
    ]);
    ApiRequestor::setHttpClient($fakeAlready);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$extInvoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$extInvoice->public_id}/gutschrift", [
            'amount' => 10_000,
            'reason' => 'Bereits im Stripe-Dashboard erstattet',
            'refund_token' => 'tok-f06-ext-admin',
        ])
        ->assertRedirect("/rechnungen/{$extInvoice->public_id}/gutschrift/neu")
        ->assertSessionHasErrors('amount');

    useSurface(Surface::API);
    $bearer = 'Bearer '.$admin->createToken('f06-api', [Capability::ManageContracts->value])->plainTextToken;
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f06-ext-api-1')
        ->postJson("/api/invoices/{$extInvoice->public_id}/credit-notes", [
            'amount' => 10_000,
            'reason' => 'Bereits im Stripe-Dashboard erstattet',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // Explicit without_stripe_refund creates the accounting credit note without calling Stripe again.
    $accountingNote = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f06-ext-api-skip')
        ->postJson("/api/invoices/{$extInvoice->public_id}/credit-notes", [
            'amount' => 10_000,
            'reason' => 'Bereits im Stripe-Dashboard erstattet',
            'without_stripe_refund' => true,
        ])
        ->assertCreated();

    expect($accountingNote->json('data.amount'))->toBe(10_000)
        ->and(CreditNote::query()->where('invoice_id', $extInvoice->id)->sole()->stripe_refund_id)->toBeNull();
});

it('F-06-Greta: enforces explicit opt-in, permission, and visible actor/timestamp audit trail for without_stripe_refund', function () {
    $admin = staffMember(StaffRole::Admin);
    $contrib = staffMember(StaffRole::Contributor);

    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_f06_greta',
    ]);
    StudioSettings::forgetCurrent();

    $invoice = stripeCreditInvoice('pi_greta_1', 'cs_test_greta_1');

    // (4) Contributor without refund permission is refused (403) in Admin and API.
    $this->actingAs($contrib, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 5_000,
            'reason' => 'Unbefugt',
            'without_stripe_refund' => true,
        ])
        ->assertForbidden();

    useSurface(Surface::API);
    Auth::forgetGuards();
    $contribBearer = 'Bearer '.$contrib->createToken('contrib-cn', [Capability::ManageShoots->value])->plainTextToken;
    $this->withHeader('Authorization', $contribBearer)
        ->withHeader('Idempotency-Key', 'greta-contrib-1')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 5_000,
            'reason' => 'Unbefugt',
            'without_stripe_refund' => true,
        ])
        ->assertForbidden();

    // (1) & (3) Omitting without_stripe_refund ALWAYS calls Stripe (default is Stripe refund).
    Auth::forgetGuards();
    $fakeDefault = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_greta_default', 'object' => 'refund', 'amount' => 4_000, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fakeDefault);

    $adminBearer = 'Bearer '.$admin->createToken('admin-cn', [Capability::ManageContracts->value])->plainTextToken;
    $defaultResp = $this->withHeader('Authorization', $adminBearer)
        ->withHeader('Idempotency-Key', 'greta-default-1')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 4_000,
            'reason' => 'Standard Erstattung',
        ])
        ->assertCreated();

    expect($fakeDefault->requests)->toHaveCount(1)
        ->and($defaultResp->json('data.stripeRefundSkippedAt'))->toBeNull()
        ->and($defaultResp->json('data.stripeRefundSkippedByName'))->toBeNull();

    // (3) & (5) Explicit without_stripe_refund records actor and timestamp visibly on the credit note.
    $fakeSkip = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeSkip);

    $skipResp = $this->withHeader('Authorization', $adminBearer)
        ->withHeader('Idempotency-Key', 'greta-skip-1')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 6_000,
            'reason' => 'Extern bei Stripe erstattet',
            'without_stripe_refund' => true,
        ])
        ->assertCreated();

    expect($fakeSkip->requests)->toBeEmpty()
        ->and($skipResp->json('data.stripeRefundSkippedAt'))->not->toBeNull()
        ->and($skipResp->json('data.stripeRefundSkippedByName'))->toBe($admin->name);

    $row = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes.stripeRefundSkippedBy', 'contact', 'case', 'views']));
    $skippedRow = collect($row->creditNotes)->firstWhere('id', $skipResp->json('data.id'));
    expect($skippedRow['stripeRefundSkippedAt'])->not->toBeNull()
        ->and($skippedRow['stripeRefundSkippedByName'])->toBe($admin->name);
});

it('N-01: records stripe_refund_skipped_by when without_stripe_refund is called via user-bound ApiToken (API and MCP)', function () {
    $admin = staffMember(StaffRole::Admin);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_n01',
    ]);
    StudioSettings::forgetCurrent();

    $invoice = stripeCreditInvoice('pi_n01_1', 'cs_test_n01_1');

    useSurface(Surface::API);
    Auth::forgetGuards();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([]));

    $token = ApiToken::factory()
        ->withScopes(Capability::ManageContracts)
        ->create(['user_id' => $admin->id]);

    $resp = $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'n01-api-token-skip-1')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'amount' => 5_000,
            'reason' => 'Extern erstattet via ApiToken',
            'without_stripe_refund' => true,
        ])
        ->assertCreated();

    $note = CreditNote::query()->where('public_id', $resp->json('data.id'))->sole();
    expect($note->stripe_refund_skipped_by)->toBe($admin->id)
        ->and($resp->json('data.stripeRefundSkippedAt'))->not->toBeNull()
        ->and($resp->json('data.stripeRefundSkippedByName'))->toBe($admin->name);
});
