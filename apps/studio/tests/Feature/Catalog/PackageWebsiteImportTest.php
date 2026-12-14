<?php

use App\Catalog\Models\Package;
use App\Models\StudioSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    StudioSettings::query()->update(['vat_mode' => 'standard', 'vat_rate' => 1900]);
    StudioSettings::forgetCurrent();
    $this->actingAs(staffMember(), 'staff');
});

it('proposes the packages on a website and saves only the confirmed one', function () {
    Http::fake(['*' => Http::response(file_get_contents(__DIR__.'/fixtures/studio-prices.html'))]);

    $proposals = $this->postJson('/pakete/import/vorschau', ['url' => 'http://93.184.215.14/preise'])
        ->assertOk()->json('proposals');

    expect($proposals)->toHaveCount(2)
        ->and(array_column($proposals, 'name'))->toBe(['Standesamt', 'Ganztagsreportage'])
        ->and(array_column($proposals, 'price'))->toBe([59000, 179000])
        ->and(array_column($proposals[1]['items'], 'title'))->toBe(['Ganztagsreportage', '10 Stunden Begleitung', 'Online-Galerie', 'Zweitfotograf für 300 € zubuchbar'])
        ->and($proposals[0]['items'][0]['unit_price'])->toBe(49580)
        ->and(Package::count())->toBe(0);

    $this->from('/pakete/import')->post('/pakete/import', $proposals[1])->assertRedirect('/pakete/import');

    expect(Package::sole()->name)->toBe('Ganztagsreportage')
        ->and(Package::sole()->items->pluck('unit_price')->all())->toBe([150420, null, null, null]);
});

it('prefers the structured data of a page', function () {
    Http::fake(['*' => Http::response(<<<'HTML'
        <script type="application/ld+json">
        {"@graph": [{"@type": "Service", "name": "Paarshooting", "offers": {"@type": "Offer", "price": "290.00", "priceCurrency": "EUR"}}]}
        </script>
        <h2>Gutschein</h2><p>50 €</p>
        HTML)]);

    $this->postJson('/pakete/import/vorschau', ['url' => 'http://93.184.215.14'])
        ->assertOk()
        ->assertJsonCount(1, 'proposals')
        ->assertJsonPath('proposals.0.name', 'Paarshooting')
        ->assertJsonPath('proposals.0.price', 29000);
});

it('refuses addresses that are not public', function (string $url) {
    Http::fake();

    $this->postJson('/pakete/import/vorschau', ['url' => $url])->assertJsonValidationErrors('url');

    Http::assertNothingSent();
})->with([
    'http://127.0.0.1/preise',
    'http://localhost',
    'http://10.0.0.5',
    'http://169.254.169.254/latest/meta-data',
    'http://[::1]',
    'http://[::ffff:127.0.0.1]',
    'file:///etc/passwd',
    'ftp://93.184.215.14',
]);

it('refuses a redirect to a private address', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/'])]);

    $this->postJson('/pakete/import/vorschau', ['url' => 'http://93.184.215.14'])->assertJsonValidationErrors('url');

    Http::assertSentCount(1);
});
