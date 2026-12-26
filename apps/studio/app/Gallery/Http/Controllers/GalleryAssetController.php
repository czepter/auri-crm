<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\EnsureGalleryCover;
use App\Gallery\Jobs\PurgeWithheldAssets;
use App\Gallery\Models\Gallery;
use App\Gallery\Support\WithheldAssets;
use App\Http\Controllers\Controller;
use App\Media\Models\Asset;
use App\Media\Support\ImageVariant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class GalleryAssetController extends Controller
{
    /**
     * Foreign ids are silently dropped, not refused: $gallery->assets()
     * already scopes the update to this gallery, so an id from another
     * gallery matches no row and simply does nothing — the same outcome an
     * explicit refusal would produce for the caller, without a second query
     * to tell the two cases apart.
     */
    public function move(Request $request, Gallery $gallery): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $validated = $request->validate([
            'asset_ids' => ['required', 'array'],
            'asset_ids.*' => ['string'],
            'gallery_set_id' => ['required', 'string'],
        ]);

        $set = $gallery->sets()->where('public_id', $validated['gallery_set_id'])->firstOrFail();

        $gallery->assets()->whereIn('public_id', $validated['asset_ids'])
            ->update(['gallery_set_id' => $set->id]);

        return back();
    }

    /**
     * Die Zeile bleibt, weil veröffentlichte Versionen auf ihren Key
     * verweisen. Die Objekte fallen, sobald die aktuelle Fassung das Bild
     * nicht mehr führt; bis dahin sehen Kunden es weiter.
     */
    public function remove(Request $request, Gallery $gallery, EnsureGalleryCover $ensureCover): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $validated = $request->validate([
            'asset_ids' => ['required', 'array'],
            'asset_ids.*' => ['string'],
        ]);

        $removed = $gallery->assets()->whereIn('public_id', $validated['asset_ids'])->get();

        $gallery->assets()->whereIn('public_id', $validated['asset_ids'])
            ->update(['removed_from_draft_at' => now()]);

        if ($removed->contains(fn (Asset $asset) => $asset->id === $gallery->cover_asset_id)) {
            $gallery->update(['cover_asset_id' => null, 'cover_focal_x' => null, 'cover_focal_y' => null]);
            $ensureCover($gallery->refresh());
        }

        PurgeWithheldAssets::dispatchFor($gallery, $removed);

        return back();
    }

    public function cover(Request $request, Gallery $gallery): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $validated = $request->validate([
            'asset_id' => ['required', 'string'],
            'focal_x' => ['nullable', 'integer', 'min:0', 'max:100'],
            'focal_y' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $asset = $gallery->assets()->inDraft()->where('public_id', $validated['asset_id'])->firstOrFail();
        $changed = $asset->id !== $gallery->cover_asset_id;

        $gallery->update([
            'cover_asset_id' => $asset->id,
            // Ein Fokuspunkt gehört zu einem Bild; auf einem anderen zeigt er ins Leere.
            'cover_focal_x' => $changed ? ($validated['focal_x'] ?? null) : ($validated['focal_x'] ?? $gallery->cover_focal_x),
            'cover_focal_y' => $changed ? ($validated['focal_y'] ?? null) : ($validated['focal_y'] ?? $gallery->cover_focal_y),
        ]);

        return back();
    }

    /**
     * A short-lived signed S3 URL, never the object itself — otherwise this
     * process buffers whatever the original is, RAW files included.
     *
     * Die Route trägt scopeBindings(): {asset} löst nur innerhalb von
     * Gallery::assets() auf. Ohne das reichte eine manageMedia-Berechtigung
     * an irgendeiner Galerie über diesen Pfad an jedes fremde Bild.
     */
    public function original(Gallery $gallery, Asset $asset): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        abort_if(WithheldAssets::keys($gallery, [$asset->key]) !== [], 404);

        return redirect()->away(Storage::disk('media')->temporaryUrl($asset->key, now()->addMinutes(5)));
    }

    /**
     * The grid's own image bytes before a gallery has ever published — the
     * one gap GalleryImageController leaves, since it is scoped to a
     * GalleryVersion and a draft has none. Same encode-and-cache as the
     * guest route (ImageVariant::deliver), same ownership guard as
     * original() above, load-bearing for the same reason.
     *
     * A Failed asset has no key to serve — 404 rather than a broken <img>,
     * since the pictures pane never renders one of those as a tile anyway.
     *
     * `private`, not `public`: unlike the guest route, reaching this one
     * requires a staff session, so a shared cache must not be allowed to
     * hand the bytes to anyone who later asks for the same URL. The bytes
     * themselves are as immutable as the guest route's — the asset's key
     * never changes for a given checksum — so the browser's own cache may
     * still keep them forever.
     */
    public function preview(Request $request, Gallery $gallery, Asset $asset): Response
    {
        $this->authorize('manageMedia', $gallery);

        abort_if($asset->key === null, 404);
        abort_if(WithheldAssets::keys($gallery, [$asset->key]) !== [], 404);

        $width = (int) $request->query('w');
        $format = (string) $request->query('fmt');

        abort_unless(ImageVariant::isAllowed($width, $format), 422);

        return response(ImageVariant::deliver($asset->key, $width, $format), 200, [
            'Content-Type' => ImageVariant::mimeType($format),
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }
}
