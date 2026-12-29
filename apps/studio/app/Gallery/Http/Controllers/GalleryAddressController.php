<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Models\Gallery;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Where a link sent before prefixes existed — `/g/{slug}`, `/g/{public_id}`
 * or a bare `/{public_id}` — lives now, and likewise a `prefix~slug` the
 * gallery has since moved away from. A slug shared by two galleries answers
 * 404 like a missing one rather than pointing at either. A `prefix~slug`
 * answers 404 too while its gallery is still a draft without a view password.
 */
class GalleryAddressController extends Controller
{
    public function __invoke(string $reference): JsonResponse
    {
        $address = str_contains($reference, '~');
        $gallery = $address
            ? Gallery::findByReference($reference) ?? Gallery::findByFormerAddress(...explode('~', $reference, 2))
            : Gallery::query()->where('public_id', $reference)->first() ?? Gallery::findByLegacySlug($reference);

        abort_if($gallery === null || $gallery->isWithdrawn() || $gallery->isExpired(), 404);
        abort_if($address && $gallery->currentVersion === null && ! $gallery->requiresViewPassword(), 404);

        return response()->json(['path' => "{$gallery->prefix}/{$gallery->slug}"]);
    }
}
