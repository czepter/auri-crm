<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\SetAssetsPrivate;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\PrivateAsset;
use App\Gallery\Support\GalleryVisitor;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Privat: der Kunde nimmt Bilder aus der Sicht der Gäste. Für Gäste gibt es keinen Weg hierher. */
class PrivateAssetController extends Controller
{
    public function update(Request $request, Gallery $gallery, GalleryVisitor $visitor, SetAssetsPrivate $set): JsonResponse
    {
        $contact = $visitor->client($gallery);
        abort_if($contact === null, 404);
        abort_if($gallery->isWithdrawn() || $gallery->isExpired(), 404);
        abort_if($gallery->view_mode === 'locked', 403);

        $validated = $request->validate([
            'keys' => ['required', 'array', 'min:1', 'max:500'],
            'keys.*' => ['required', 'string', 'distinct'],
            'private' => ['required', 'boolean'],
        ]);

        $version = $gallery->currentVersion;
        abort_if($version === null, 404);

        $known = collect($version->assetsFor(true))->pluck('key');
        abort_unless($known->intersect($validated['keys'])->count() === count($validated['keys']), 404);

        $changed = $set($gallery, $validated['keys'], $validated['private'], $contact);

        return response()->json([
            'changed' => $changed,
            'private' => PrivateAsset::query()->where('gallery_id', $gallery->id)->orderBy('id')->pluck('asset_key')->all(),
        ]);
    }
}
