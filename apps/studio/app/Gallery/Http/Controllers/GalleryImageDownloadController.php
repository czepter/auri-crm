<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Models\Gallery;
use App\Gallery\Support\GalleryDownloadGate;
use App\Gallery\Support\GallerySecretGate;
use App\Gallery\Support\GalleryVisitor;
use App\Gallery\Support\IdentifiesGalleryGuest;
use App\Http\Controllers\Controller;
use App\Media\Enums\AssetStatus;
use App\Media\Enums\ZipBuildSize;
use App\Media\Models\Asset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ein Bild im Original, aus der Großansicht. Auf beiden Flächen hinter den
 * Toren des ZIP-Downloads: `gallery.feature:downloads` (Regel, Zahlung) und
 * der Ansichtspass beziehungsweise `gallery.gate:view` an der Route. Die
 * api-Fläche hat keine Sitzung, dort prüft dieser Controller PIN und
 * bestätigte Adresse selbst; im Portal stehen beide als `gallery.gate:` an
 * der Route.
 */
class GalleryImageDownloadController extends Controller
{
    use IdentifiesGalleryGuest;

    public function __invoke(Request $request, Gallery $gallery, GallerySecretGate $gate): Response|JsonResponse
    {
        $version = $gallery->currentVersion;

        abort_if($gallery->isWithdrawn() || $version === null, 404);
        abort_unless(GalleryDownloadGate::allowsSize($gallery, ZipBuildSize::Original), 404);

        $api = $request->routeIs('api.*');
        $key = (string) $request->input('key');

        abort_unless($version->sees($key, ! $api && app(GalleryVisitor::class)->isClient($gallery)), 404);

        if ($api) {
            abort_if($gallery->requiresVerifiedEmail() && $this->guest($request, $version) === null, 403);

            if ($gallery->requiresDownloadPin()
                && ! $gate->attempt(null, 'pin:'.$gallery->id, $gallery->checkDownloadPin(...), (string) $request->input('pin'))) {
                return response()->json(['message' => __('gallery.pin_wrong'), 'errors' => ['pin' => [__('gallery.pin_wrong')]]], 422);
            }
        }

        $asset = Asset::query()
            ->where('gallery_id', $gallery->id)
            ->where('key', $key)
            ->where('status', AssetStatus::Ready)
            ->firstOrFail();

        $name = $asset->filename ?: (Str::slug((string) $gallery->title, '-', 'de') ?: 'galerie').'.'.pathinfo($asset->key, PATHINFO_EXTENSION);

        return Storage::disk('s3')->download($asset->key, $name);
    }
}
