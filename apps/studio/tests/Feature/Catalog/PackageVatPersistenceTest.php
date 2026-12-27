<?php

use App\Catalog\Models\Package;
use App\Enums\Capability;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
});

function packageVatApi(string $key)
{
    return test()
        ->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManagePackages)->create()))
        ->withHeader('Idempotency-Key', $key);
}

function packageVatMcpTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

function packageVatMcpBearer(): void
{
    $token = ApiToken::factory()->withScopes(Capability::ManagePackages)->create();
    request()->headers->set('Authorization', 'Bearer '.bearerToken($token));
}

function packageWithVatItems(): Package
{
    $package = Package::factory()->create(['name' => 'Hochzeit']);
    $package->items()->createMany([
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 40_000, 'vat_rate' => 700, 'sort_order' => 0],
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 1],
        ['title' => 'Standard', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => null, 'sort_order' => 2],
    ]);

    return $package->fresh('items');
}

it('exposes vat_rate in create_package and update_package mcp tool schemas', function () {
    foreach (['create_package', 'update_package'] as $tool) {
        $itemProps = packageVatMcpTool($tool)->toArray()['inputSchema']['properties']['items']['items']['properties'] ?? [];

        expect($itemProps)->toHaveKey('vat_rate');
    }
});

it('keeps item vat_rate on api PATCH without items and on partial item updates without vat_rate', function () {
    $package = packageWithVatItems();
    [$album, $reportage] = $package->items->all();

    packageVatApi('patch-pkg-no-items')
        ->patchJson("/api/packages/{$package->public_id}", ['name' => 'Hochzeit Plus'])
        ->assertOk();

    expect($package->fresh('items')->items->pluck('vat_rate')->all())->toBe([700, 1900, null]);

    packageVatApi('patch-pkg-items-omit-vat')
        ->patchJson("/api/packages/{$package->public_id}", [
            'items' => [
                ['id' => $album->public_id, 'title' => 'Album neu', 'quantity' => 1, 'unit_price' => 45_000],
                ['id' => $reportage->public_id, 'title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => null],
            ],
        ])
        ->assertOk();

    expect($package->fresh('items')->items->pluck('vat_rate')->all())->toBe([700, null]);
});

it('keeps item vat_rate on mcp update_package without items and supports explicit vat_rate on create and update', function () {
    $package = packageWithVatItems();
    [$album, $reportage] = $package->items->all();

    packageVatMcpBearer();

    CrmServer::tool(packageVatMcpTool('update_package'), [
        'package' => $package->public_id,
        'description' => 'Aktualisiert',
    ])->assertOk();

    expect($package->fresh('items')->items->pluck('vat_rate')->all())->toBe([700, 1900, null]);

    CrmServer::tool(packageVatMcpTool('update_package'), [
        'package' => $package->public_id,
        'items' => [
            ['id' => $album->public_id, 'title' => 'Album neu', 'quantity' => 1, 'unit_price' => 45_000],
            ['id' => $reportage->public_id, 'title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900],
            ['title' => 'Bildband', 'quantity' => 1, 'unit_price' => 12_000, 'vat_rate' => 700],
        ],
    ])->assertOk();

    expect($package->fresh('items')->items->pluck('vat_rate')->all())->toBe([700, 1900, 700]);

    CrmServer::tool(packageVatMcpTool('create_package'), [
        'name' => 'Album-Paket',
        'items' => [
            ['title' => 'Buch', 'quantity' => 1, 'unit_price' => 30_000, 'vat_rate' => 700],
            ['title' => 'Shooting', 'quantity' => 1, 'unit_price' => 80_000, 'vat_rate' => 1900],
        ],
    ])->assertOk();

    $created = Package::where('name', 'Album-Paket')->with('items')->sole();
    expect($created->items->pluck('vat_rate')->all())->toBe([700, 1900]);
});
