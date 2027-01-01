<?php

use App\Catalog\Models\Package;
use App\Enums\Capability;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function quoteVatApi(string $key, Capability ...$scopes)
{
    $scopes = $scopes === [] ? [Capability::ManageQuotes] : $scopes;

    return test()
        ->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(...$scopes)->create()))
        ->withHeader('Idempotency-Key', $key);
}

function quoteVatMcpTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

function quoteVatMcpBearer(Capability ...$scopes): void
{
    $token = ApiToken::factory()->withScopes(...$scopes)->create();
    request()->headers->set('Authorization', 'Bearer '.bearerToken($token));
}

function quoteWithVatItems(QuoteStatus $status = QuoteStatus::Draft): Quote
{
    [, $project] = studioWithProject();
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => $status,
        'sent_at' => $status === QuoteStatus::Sent ? now() : null,
        'valid_until' => now()->addDays(14),
    ]);

    $quote->items()->createMany([
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 40_000, 'tax_category' => 'reduced', 'sort_order' => 0],
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'tax_category' => 'standard', 'sort_order' => 1],
        ['title' => 'Standard', 'quantity' => 1, 'unit_price' => 20_000, 'tax_category' => 'standard', 'sort_order' => 2],
    ]);

    return $quote->fresh('items');
}

// --- AURIC-658: DuplicateQuote (Board, API, MCP) ---------------------------

it('preserves the item tax category when duplicating a quote via board, api and mcp', function () {
    $user = staffMember();
    $source = quoteWithVatItems();

    $this->actingAs($user, 'staff')
        ->post("/angebote/{$source->public_id}/duplizieren")
        ->assertRedirect();

    $boardCopy = $source->case->quotes()->whereKeyNot($source->id)->sole()->load('items');
    expect($boardCopy->items->pluck('vat_rate')->all())->toBe([700, null, null]);

    useSurface(Surface::API);

    $apiCopyId = quoteVatApi('dup-quote-api')
        ->postJson("/api/quotes/{$source->public_id}/duplicate")
        ->assertCreated()
        ->json('data.id');

    $apiCopy = Quote::where('public_id', $apiCopyId)->with('items')->sole();
    expect($apiCopy->items->pluck('vat_rate')->all())->toBe([700, null, null]);

    quoteVatMcpBearer(Capability::ManageQuotes);
    $mcpResponse = CrmServer::tool(quoteVatMcpTool('duplicate_quote'), ['quote' => $source->public_id])
        ->assertOk();

    $mcpCopy = $source->case->quotes()->whereNotIn('id', [$source->id, $boardCopy->id, $apiCopy->id])->with('items')->sole();
    expect($mcpCopy->items->pluck('vat_rate')->all())->toBe([700, null, null]);
});

// --- AURIC-658: ReviseQuote (API, MCP) -------------------------------------

it('preserves the item tax category when revising a sent quote via api and mcp', function () {
    useSurface(Surface::API);

    $apiSource = quoteWithVatItems(QuoteStatus::Sent);
    $apiRevisionId = quoteVatApi('rev-quote-api')
        ->postJson("/api/quotes/{$apiSource->public_id}/revise")
        ->assertCreated()
        ->json('data.id');

    expect(Quote::where('public_id', $apiRevisionId)->with('items')->sole()->items->pluck('vat_rate')->all())
        ->toBe([700, null, null]);

    $mcpSource = quoteWithVatItems(QuoteStatus::Sent);
    quoteVatMcpBearer(Capability::ManageQuotes);
    CrmServer::tool(quoteVatMcpTool('revise_quote'), ['quote' => $mcpSource->public_id])
        ->assertOk();

    $mcpRevision = Quote::where('predecessor_id', $mcpSource->id)->with('items')->sole();
    expect($mcpRevision->items->pluck('vat_rate')->all())->toBe([700, null, null]);
});

// --- AURIC-535: MCP update_quote / create_quote schema & API/MCP items -----

it('exposes tax_category and no vat_rate in create_quote and update_quote mcp tool schemas', function () {
    foreach (['create_quote', 'update_quote'] as $tool) {
        $itemProps = quoteVatMcpTool($tool)->toArray()['inputSchema']['properties']['items']['items']['properties'] ?? [];

        expect($itemProps)->toHaveKey('tax_category')->not->toHaveKey('vat_rate');
    }
});

it('keeps the tax category on partial item updates and persists an explicit one via api', function () {
    useSurface(Surface::API);
    $quote = quoteWithVatItems();
    [$album, $reportage] = $quote->items->all();

    quoteVatApi('patch-quote-no-items')
        ->patchJson("/api/quotes/{$quote->public_id}", ['intro' => 'Neuer Text'])
        ->assertOk();

    expect($quote->fresh('items')->items->pluck('vat_rate')->all())->toBe([700, null, null]);

    quoteVatApi('patch-quote-items-omit-vat')
        ->patchJson("/api/quotes/{$quote->public_id}", [
            'items' => [
                ['id' => $album->public_id, 'title' => 'Album neu', 'quantity' => 2, 'unit_price' => 40_000],
                ['id' => $reportage->public_id, 'title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'tax_category' => 'standard'],
            ],
        ])
        ->assertOk();

    expect($quote->fresh('items')->items->pluck('vat_rate')->all())->toBe([700, null]);
});

it('keeps the tax category when mcp update_quote omits it and accepts an explicit one', function () {
    useSurface(Surface::API);
    $quote = quoteWithVatItems();
    [$album, $reportage] = $quote->items->all();

    quoteVatMcpBearer(Capability::ManageQuotes);

    CrmServer::tool(quoteVatMcpTool('update_quote'), [
        'quote' => $quote->public_id,
        'items' => [
            ['id' => $album->public_id, 'title' => 'Album überarbeitet', 'quantity' => 1, 'unit_price' => 42_000],
            ['id' => $reportage->public_id, 'title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'tax_category' => 'standard'],
            ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 15_000, 'tax_category' => 'reduced'],
        ],
    ])->assertOk();

    expect($quote->fresh('items')->items->pluck('vat_rate')->all())->toBe([700, null, 700]);
});

it('preserves the item tax category when saving a single quote line as a package via api and mcp', function () {
    useSurface(Surface::API);
    $quote = quoteWithVatItems();
    $album = $quote->items->first();

    $apiPackageId = quoteVatApi('save-item-pkg-api', Capability::ManageQuotes, Capability::ManagePackages)
        ->postJson("/api/quotes/{$quote->public_id}/save-as-package", [
            'name' => 'Album einzeln API',
            'item' => $album->public_id,
        ])
        ->assertCreated()
        ->json('data');

    expect(Package::where('public_id', $apiPackageId)->with('items')->sole()->items->sole()->vat_rate)
        ->toBe(700);

    quoteVatMcpBearer(Capability::ManageQuotes, Capability::ManagePackages);
    CrmServer::tool(quoteVatMcpTool('save_quote_as_package'), [
        'quote' => $quote->public_id,
        'name' => 'Album einzeln MCP',
        'item' => $album->public_id,
    ])->assertOk();

    expect(Package::where('name', 'Album einzeln MCP')->with('items')->sole()->items->sole()->vat_rate)
        ->toBe(700);
});
