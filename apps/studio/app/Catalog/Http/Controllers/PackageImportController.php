<?php

namespace App\Catalog\Http\Controllers;

use App\Catalog\Models\Package;
use App\Catalog\Support\PackageExtractor;
use App\Catalog\Support\WebsiteFetcher;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Quotes\Support\VatLines;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Proposes only. A confirmed proposal is saved through PackageController::store. */
class PackageImportController extends Controller
{
    public function create(): Response
    {
        $this->authorize('create', Package::class);

        return Inertia::render('Packages/Import');
    }

    public function preview(Request $request, WebsiteFetcher $fetch, PackageExtractor $extract): JsonResponse
    {
        $this->authorize('create', Package::class);

        $url = trim($request->validate(['url' => ['required', 'string', 'max:2000']])['url']);
        $rate = StudioSettings::current()->effectiveVatRate();

        return response()->json([
            'proposals' => array_map(fn (array $proposal) => [
                'name' => $proposal['name'],
                'description' => $proposal['description'],
                'price' => $proposal['price'],
                // A website shows end prices; package lines are net.
                'items' => [
                    ['title' => $proposal['name'], 'quantity' => 1, 'unit_price' => VatLines::fromGross($proposal['price'], $rate)['net']],
                    ...array_map(fn (string $service) => ['title' => $service, 'quantity' => 1, 'unit_price' => null], $proposal['services']),
                ],
            ], $extract($fetch(str_contains($url, '://') ? $url : "https://{$url}"))),
        ]);
    }
}
