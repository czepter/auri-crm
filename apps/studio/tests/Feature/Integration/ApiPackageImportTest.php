<?php

use App\Catalog\Models\Package;
use App\Enums\Capability;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    StudioSettings::query()->update(['vat_mode' => 'standard', 'vat_rate' => 1900]);
    StudioSettings::forgetCurrent();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManagePackages)->create()));
});

it('proposes the packages on a website and stores nothing until one is confirmed', function () {
    Http::fake(['*' => Http::response(file_get_contents(__DIR__.'/../Catalog/fixtures/studio-prices.html'))]);

    $proposals = $this->postJson('/api/packages/import-preview', ['url' => 'http://93.184.215.14/preise'])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->json('data');

    expect(array_column($proposals, 'name'))->toBe(['Standesamt', 'Ganztagsreportage'])
        ->and($proposals[0]['price'])->toBe(59_000)
        ->and($proposals[0]['items'][0]['unit_price'])->toBe(49_580)
        ->and(Package::count())->toBe(0);

    $this->withHeader('Idempotency-Key', 'import-1')
        ->postJson('/api/packages', $proposals[1])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Ganztagsreportage')
        ->assertJsonPath('data.items.0.unitPrice', 150_420);

    expect(Package::count())->toBe(1);
});

it('refuses the proposal to a token without ManagePackages', function () {
    Http::fake();

    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageQuotes)->create()))
        ->postJson('/api/packages/import-preview', ['url' => 'http://93.184.215.14'])
        ->assertForbidden();

    Http::assertNothingSent();
});

it('refuses an address that is not public', function () {
    Http::fake();

    $this->postJson('/api/packages/import-preview', ['url' => 'http://127.0.0.1/preise'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('url');

    Http::assertNothingSent();
});
