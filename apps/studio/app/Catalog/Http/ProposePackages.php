<?php

namespace App\Catalog\Http;

use App\Catalog\Support\PackageExtractor;
use App\Catalog\Support\WebsiteFetcher;
use App\Models\StudioSettings;
use App\Quotes\Support\VatLines;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;

/**
 * Reads the packages off a studio's website, shared by the staff screen and
 * the api surface. Stores nothing: a proposal is a SavePackage input, and
 * saving the confirmed one is that action's job.
 */
// Under Http because the net prices need VatLines, which Catalog may not
// import. Kept out of the docblock: that one is printed in openapi.json.
class ProposePackages
{
    public function __construct(private WebsiteFetcher $fetch, private PackageExtractor $extract) {}

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return ['url' => ['required', 'string', 'max:2000']];
    }

    /** @return list<array{name: string, description: ?string, price: int, items: list<array{title: string, quantity: int, unit_price: ?int}>}> */
    public function __invoke(string $url): array
    {
        $url = trim($url);
        $rate = TaxContext::for(now())->rate(TaxCategory::Standard);

        return array_map(fn (array $proposal) => [
            'name' => $proposal['name'],
            'description' => $proposal['description'],
            'price' => $proposal['price'],
            // A website shows end prices.
            'items' => [
                ['title' => $proposal['name'], 'quantity' => 1, 'unit_price' => StudioSettings::current()->prices_include_vat ? $proposal['price'] : VatLines::fromGross($proposal['price'], $rate)['net']],
                ...array_map(fn (string $service) => ['title' => $service, 'quantity' => 1, 'unit_price' => null], $proposal['services']),
            ],
        ], ($this->extract)(($this->fetch)(str_contains($url, '://') ? $url : "https://{$url}")));
    }
}
