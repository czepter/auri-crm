<?php

use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Support\MergeDataSnapshot;
use App\Quotes\Enums\DiscountType;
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
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_m01_positions',
    ]);
    StudioSettings::forgetCurrent();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/**
 * @param  list<array<string, mixed>>  $positions
 * @param  array<string, mixed>  $attributes
 */
function paidPositionsInvoice(
    array $positions,
    array $attributes = [],
    SettledVia $via = SettledVia::Transfer,
    ?string $intentId = null,
    ?string $sessionId = null,
): Invoice {
    $contact = Contact::factory()->create([
        'name' => 'Klara Position',
        'email' => fake()->unique()->safeEmail(),
    ]);

    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: $positions,
        dueOn: '2026-12-31',
        attributes: $attributes,
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    $installment = $invoice->installments()->sole();

    if ($via === SettledVia::Stripe) {
        $intentId ??= 'pi_m01_'.uniqid();
        $sessionId ??= 'cs_test_m01_'.uniqid();

        app(MarkInstallmentPaid::class)($installment, SettledVia::Stripe, '2026-12-20', $intentId, checkoutSessionId: $sessionId);
    } else {
        app(MarkInstallmentPaid::class)($installment, SettledVia::Transfer, '2026-12-20', null);
    }

    return $invoice->fresh(['installments.stripeCheckoutSettlements', 'items.installment', 'contact']);
}

it('M-01: preview, issued credit note, snapshot and PDF show only the selected positions and their exact VAT rate on single-rate invoices', function () {
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 m01-single');

    $admin = staffMember(StaffRole::Admin);
    $invoice = paidPositionsInvoice([
        ['title' => 'Reportage 7', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700],
        ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
    ]);

    [$itemA, $itemB] = $invoice->items->sortBy('sort_order')->values()->all();

    // Preview with positions: [2] shows only the selected item title, net and VAT.
    $previewHtml = $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift/vorschau", [
            'positions' => [2],
            'amount' => 10_700,
            'reason' => 'Fotobuch entfällt',
            'format' => 'pdf',
        ])
        ->assertOk()
        ->getContent();

    expect($previewHtml)->toContain('Fotobuch 7')
        ->and($previewHtml)->not->toContain('Reportage 7')
        ->and($previewHtml)->toContain('100,00')
        ->and($previewHtml)->toContain('7 %');

    // Issuing via UI route stores credited_item_ids and renders snapshot/PDF with exact 7 % figures only.
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 10_700,
            'reason' => 'Fotobuch entfällt',
            'send' => false,
        ])
        ->assertRedirect("/rechnungen/{$invoice->public_id}");

    $note = CreditNote::query()->where('invoice_id', $invoice->id)->sole();
    expect((int) $note->amount)->toBe(10_700)
        ->and($note->credited_item_ids)->toBe([$itemB->id]);

    RenderCreditNoteJob::dispatchSync($note->fresh());
    $note->refresh();
    $snapshot = MergeDataSnapshot::stored($note->pdf_path);

    expect($snapshot['creditNote']['description'] ?? null)->toBe('Fotobuch 7')
        ->and($snapshot['creditNote']['net'] ?? null)->toContain('100,00')
        ->and($snapshot['creditNote']['vat'] ?? null)->toContain('7,00')
        ->and($snapshot['creditNote']['gross'] ?? null)->toContain('107,00')
        ->and($snapshot['creditNote']['vatLines'] ?? null)->toHaveCount(1)
        ->and($snapshot['creditNote']['vatLines'][0]['rate'] ?? null)->toBe('7 %');

    $pdfHtml = app(RenderInvoicePdf::class)->forCreditNote($note->fresh(['invoice.items', 'invoice.installments', 'invoice.contact']));
    expect($pdfHtml)->toContain('Fotobuch 7')
        ->and($pdfHtml)->not->toContain('Reportage 7')
        ->and($pdfHtml)->toContain('7 %');
});

it('M-01: reconciles invoice discount and cent rounding across disjoint partial credit notes to the exact invoice totals', function () {
    $admin = staffMember(StaffRole::Admin);
    $invoice = paidPositionsInvoice(
        positions: [
            ['title' => 'Kamera A', 'quantity' => 1, 'unit_price' => 10_001, 'vat_rate' => 1900],
            ['title' => 'Kamera B', 'quantity' => 1, 'unit_price' => 10_001, 'vat_rate' => 1900],
            ['title' => 'Objektiv C', 'quantity' => 1, 'unit_price' => 10_001, 'vat_rate' => 1900],
        ],
        attributes: [
            'discount_type' => DiscountType::Amount->value,
            'discount_value' => 100,
        ],
    );

    [$itemA, $itemB, $itemC] = $invoice->items->sortBy('sort_order')->values()->all();

    // Invoice tax_lines: 19 % net 29903 / vat 5682 / gross 35585 -> C: 9967/1894/11861, A+B: 19936/3788/23724.
    $noteC = app(IssueCreditNote::class)($invoice->fresh(), null, 'Objektiv zurück', $admin, itemIds: [$itemC->id]);
    expect((int) $noteC->amount)->toBe(11_861)
        ->and($noteC->credited_item_ids)->toBe([$itemC->id]);

    $noteAB = app(IssueCreditNote::class)($invoice->fresh(), null, 'Kameras zurück', $admin, itemIds: [$itemB->id, $itemA->id]);
    expect((int) $noteAB->amount)->toBe(23_724)
        ->and($noteAB->credited_item_ids)->toBe([$itemA->id, $itemB->id]);

    expect((int) $noteC->amount + (int) $noteAB->amount)->toBe($invoice->amount());

    $htmlC = app(RenderInvoicePdf::class)->forCreditNote($noteC->fresh(['invoice.items', 'invoice.installments', 'invoice.contact']));
    expect($htmlC)->toContain('Objektiv C')
        ->and($htmlC)->not->toContain('Kamera A')
        ->and($htmlC)->toContain('99,67')
        ->and($htmlC)->toContain('18,94')
        ->and($htmlC)->toContain('118,61')
        ->and($htmlC)->toContain('19 %');

    $htmlAB = app(RenderInvoicePdf::class)->forCreditNote($noteAB->fresh(['invoice.items', 'invoice.installments', 'invoice.contact']));
    expect($htmlAB)->toContain('Kamera A, Kamera B')
        ->and($htmlAB)->not->toContain('Objektiv C')
        ->and($htmlAB)->toContain('199,36')
        ->and($htmlAB)->toContain('37,88')
        ->and($htmlAB)->toContain('237,24')
        ->and($htmlAB)->toContain('19 %');
});

it('M-01: rejects invalid, duplicate, already-credited item_ids and amount mismatches before creating a note or calling Stripe', function () {
    $admin = staffMember(StaffRole::Admin);
    $otherInvoice = paidPositionsInvoice([
        ['title' => 'Fremdposition', 'quantity' => 1, 'unit_price' => 5_000, 'vat_rate' => 1900],
    ]);
    $invoice = paidPositionsInvoice(
        positions: [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 9_000, 'vat_rate' => 1900],
        ],
        via: SettledVia::Stripe,
    );

    [$itemA, $itemB] = $invoice->items->sortBy('sort_order')->values()->all();
    $foreignItem = $otherInvoice->items->sole();

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_m01_valid', 'object' => 'refund', 'amount' => 10_710, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    // Out-of-range position -> 422
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [99],
            'amount' => 5_950,
            'reason' => 'Ungültige Position',
        ])
        ->assertSessionHasErrors('positions');

    // Foreign internal item id passed directly to IssueCreditNote -> 422
    expect(fn () => app(IssueCreditNote::class)($invoice->fresh(), 5_950, 'Fremde Position', $admin, itemIds: [$foreignItem->id]))
        ->toThrow(ValidationException::class);

    // Duplicate position -> 422
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [2, 2],
            'amount' => 10_710,
            'reason' => 'Doppelt',
        ])
        ->assertSessionHasErrors('positions');

    // Amount mismatch against selected positions -> 422
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 5_000,
            'reason' => 'Manipulation',
        ])
        ->assertSessionHasErrors('amount');

    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $invoice->id)->count())->toBe(0);

    // Valid credit note for position 2 ($itemB) succeeds
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 10_710,
            'reason' => 'Album zurück',
        ])
        ->assertRedirect("/rechnungen/{$invoice->public_id}");

    expect($fake->requests)->toHaveCount(1);

    // Form marks position 2 as already credited
    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['creditedPositions'])->toBe([2]);

    // Selecting position 2 again -> 422, no Stripe call
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 10_710,
            'reason' => 'Nochmal Album',
        ])
        ->assertSessionHasErrors('positions');

    expect($fake->requests)->toHaveCount(1)
        ->and(CreditNote::query()->where('invoice_id', $invoice->id)->count())->toBe(1);
});

it('M-01 (Greta): refuses partial scalar AND positions credit notes on mixed-VAT invoices across UI, REST API and MCP (even with without_stripe_refund), while allowing full credit and single-rate invoices', function () {
    $admin = staffMember(StaffRole::Admin);
    $mixed = paidPositionsInvoice(
        positions: [
            ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        via: SettledVia::Stripe,
    );
    $single = paidPositionsInvoice(
        positions: [
            ['title' => 'Reportage A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Reportage B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
    );
    $mixedFull = paidPositionsInvoice([
        ['title' => 'Reportage 19', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ['title' => 'Fotobuch 7', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
    ]);

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    // 1. UI: partial scalar AND positions on mixed-VAT -> 422 (with and without without_stripe_refund)
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$mixed->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$mixed->public_id}/gutschrift", [
            'amount' => 10_700,
            'reason' => 'Reiner Teilbetrag UI',
        ])
        ->assertSessionHasErrors('amount');

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$mixed->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$mixed->public_id}/gutschrift", [
            'amount' => 10_700,
            'reason' => 'Reiner Teilbetrag UI ohne Stripe',
            'without_stripe_refund' => true,
        ])
        ->assertSessionHasErrors('amount');

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$mixed->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$mixed->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 10_700,
            'reason' => 'Position UI auf Mischsatz',
        ])
        ->assertSessionHasErrors('positions');

    // 2. REST API: partial scalar AND positions on mixed-VAT -> 422 (with and without without_stripe_refund)
    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('m01-api', [Capability::ManageContracts->value])->plainTextToken;

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'm01-scalar-mixed-1')
        ->postJson("/api/invoices/{$mixed->public_id}/credit-notes", [
            'amount' => 10_700,
            'reason' => 'Reiner Teilbetrag API',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'm01-scalar-mixed-skip')
        ->postJson("/api/invoices/{$mixed->public_id}/credit-notes", [
            'amount' => 10_700,
            'reason' => 'Reiner Teilbetrag API ohne Stripe',
            'without_stripe_refund' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'm01-positions-mixed-1')
        ->postJson("/api/invoices/{$mixed->public_id}/credit-notes", [
            'positions' => [2],
            'reason' => 'Position API auf Mischsatz',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('positions');

    // 3. MCP (HTTP & stdio share CrmServer/ApiTool): partial scalar and positions on mixed-VAT -> error
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));

    $mcpMixedScalar = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $mixed->public_id,
        'amount' => 10_700,
        'reason' => 'Reiner Teilbetrag MCP',
        'without_stripe_refund' => true,
    ])]);
    expect($mcpMixedScalar->isError())->toBeTrue();

    $mcpMixedPositions = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $mixed->public_id,
        'positions' => [2],
        'reason' => 'Position MCP auf Mischsatz',
    ])]);
    expect($mcpMixedPositions->isError())->toBeTrue();

    expect($fake->requests)->toBeEmpty()
        ->and(CreditNote::query()->where('invoice_id', $mixed->id)->count())->toBe(0)
        ->and(CreditNoteRefundAttempt::query()->where('invoice_id', $mixed->id)->count())->toBe(0);

    // 4. Unchanged: single-VAT invoice still accepts scalar partial credit without item_ids
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'm01-scalar-single-ok')
        ->postJson("/api/invoices/{$single->public_id}/credit-notes", [
            'amount' => 5_000,
            'reason' => 'Ein Steuersatz Teilbetrag',
        ])
        ->assertCreated();

    // 5. Unchanged: full credit of the whole mixed-VAT invoice without item_ids is still allowed
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'm01-scalar-mixed-full-ok')
        ->postJson("/api/invoices/{$mixedFull->public_id}/credit-notes", [
            'amount' => $mixedFull->amount(),
            'reason' => 'Vollgutschrift gesamt',
        ])
        ->assertCreated();
});

it('M-01: supports optional positions on REST API and MCP (including get_invoice positions) for single-VAT invoices', function () {
    $admin = staffMember(StaffRole::Admin);
    $invoice = paidPositionsInvoice([
        ['title' => 'Reportage A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ['title' => 'Reportage B', 'quantity' => 1, 'unit_price' => 9_000, 'vat_rate' => 1900],
    ]);

    useSurface(Surface::API);
    Auth::forgetGuards();
    $bearer = 'Bearer '.$admin->createToken('m01-api-items', [Capability::ManageContracts->value])->plainTextToken;

    // GET /api/invoices/{invoice} exposes 1-based position numbers (no internal DB IDs)
    $detail = $this->withHeader('Authorization', $bearer)
        ->getJson("/api/invoices/{$invoice->public_id}")
        ->assertOk()
        ->json('data');

    $itemsByTitle = collect($detail['items'])->keyBy('title');
    $posA = $itemsByTitle['Reportage A']['position'] ?? null;
    $posB = $itemsByTitle['Reportage B']['position'] ?? null;
    expect($posA)->toBe(1)->and($posB)->toBe(2);

    [$itemA, $itemB] = $invoice->items->sortBy('sort_order')->values()->all();

    // REST API with positions (without explicit amount) derives 10_710 and persists credited_item_ids
    $apiResponse = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'm01-api-itemB')
        ->postJson("/api/invoices/{$invoice->public_id}/credit-notes", [
            'positions' => [$posB],
            'reason' => 'API Position B',
        ])
        ->assertCreated();

    expect($apiResponse->json('data.amount'))->toBe(10_710);
    $apiNote = CreditNote::query()->where('public_id', $apiResponse->json('data.id'))->sole();
    expect($apiNote->credited_item_ids)->toBe([$itemB->id]);

    // MCP issue_credit_note (shared by HTTP /mcp and stdio local 'studio') exposes positions in its schema and credits the remaining position
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_credit_note'));
    $schema = $tool->toArray()['inputSchema'] ?? [];
    expect($schema['properties']['positions']['type'] ?? null)->toBe('array')
        ->and($schema['required'] ?? [])->not->toContain('amount');

    $mcpResponse = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'invoice' => $invoice->public_id,
        'positions' => [$posA],
        'reason' => 'MCP Position A',
    ])]);

    expect($mcpResponse->getStructuredContent()['created'] ?? null)->toBeTrue()
        ->and($mcpResponse->getStructuredContent()['creditNote']['amount'] ?? null)->toBe(11_900);

    $mcpNote = CreditNote::query()->where('public_id', $mcpResponse->getStructuredContent()['creditNote']['id'])->sole();
    expect($mcpNote->credited_item_ids)->toBe([$itemA->id]);
});

it('M-01: keeps legacy credit notes with NULL credited_item_ids untouched and reports unallocatedCreditAmount without guessing', function () {
    $admin = staffMember(StaffRole::Admin);
    $invoice = paidPositionsInvoice([
        ['title' => 'Pos A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ['title' => 'Pos B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
    ]);

    // Existing legacy partial credit note with credited_item_ids = null
    $legacy = app(IssueCreditNote::class)($invoice->fresh(), 11_900, 'Altbestand', $admin);
    expect($legacy->credited_item_ids)->toBeNull();

    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['creditedPositions'])->toBe([])
        ->and($props['unallocatedCreditAmount'])->toBe(11_900)
        ->and($props['creditable'])->toBe(11_900);
});

it('M-01: includes item_ids in refund idempotency so reusing a token for another same-gross position is refused without double-refunding', function () {
    $admin = staffMember(StaffRole::Admin);
    $invoice = paidPositionsInvoice(
        positions: [
            ['title' => 'Leistung A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Leistung B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        via: SettledVia::Stripe,
    );

    [$itemA, $itemB] = $invoice->items->sortBy('sort_order')->values()->all();

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_m01_item_a', 'object' => 'refund', 'amount' => 11_900, 'status' => 'succeeded']],
        ['status' => 200, 'body' => ['id' => 're_m01_item_b', 'object' => 'refund', 'amount' => 11_900, 'status' => 'succeeded']],
    ]);
    ApiRequestor::setHttpClient($fake);

    // 1. Issue credit note for item A with token T
    $noteA = app(IssueCreditNote::class)(
        $invoice->fresh(),
        11_900,
        'Position A',
        $admin,
        idempotencyKey: 'tok-same-gross-m01',
        itemIds: [$itemA->id],
    );

    // 2. Exact replay with token T and item A returns note A without a second Stripe refund
    $replayA = app(IssueCreditNote::class)(
        $invoice->fresh(),
        11_900,
        'Position A',
        $admin,
        idempotencyKey: 'tok-same-gross-m01',
        itemIds: [$itemA->id],
    );
    expect($replayA->id)->toBe($noteA->id)
        ->and($fake->requests)->toHaveCount(1);

    // 3. Reusing token T for position 2 ($itemB, same 11_900 gross!) MUST be refused (422), never silently returning note A
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'positions' => [2],
            'amount' => 11_900,
            'reason' => 'Position B mit altem Token',
            'refund_token' => 'tok-same-gross-m01',
        ])
        ->assertSessionHasErrors('amount');

    expect($fake->requests)->toHaveCount(1);

    // 4. Fresh token for item B succeeds and refunds item B
    $noteB = app(IssueCreditNote::class)(
        $invoice->fresh(),
        11_900,
        'Position B',
        $admin,
        idempotencyKey: 'tok-same-gross-m01-b',
        itemIds: [$itemB->id],
    );
    expect($noteB->id)->not->toBe($noteA->id)
        ->and($noteB->credited_item_ids)->toBe([$itemB->id])
        ->and($fake->requests)->toHaveCount(2);
});
