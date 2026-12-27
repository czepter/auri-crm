<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\RecordGalleryView;
use App\Gallery\Models\Gallery;
use App\Gallery\Support\GalleryGuestPass;
use App\Gallery\Support\GalleryViewPass;
use App\Gallery\Support\GuardsGalleryViewPassword;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * AURIC-355: the guest viewer's "Aufgerufen". apps/gallery posts here from the
 * browser once the grid has loaded, so a link preview that only fetches the
 * HTML never counts.
 *
 * This surface has no session, so the visitor is the confirmed guest behind a
 * guest pass, or else a keyed hash of what DownloadEvent records for an
 * anonymous one: the address, plus the browser, scoped to this gallery and
 * this day so the value links nothing beyond the row it dedupes. The address
 * itself is never stored.
 */
class GalleryViewController extends Controller
{
    use GuardsGalleryViewPassword;

    private const PER_IP = 30;

    private const PER_GALLERY = 1000;

    public function __invoke(Request $request, Gallery $gallery, GalleryViewPass $viewPass, GalleryGuestPass $guestPass, RecordGalleryView $record): Response
    {
        $this->abortUnlessViewable($gallery, $request, $viewPass);

        $ipKey = 'gallery-view-ip:'.($request->ip() ?? 'unknown');
        $galleryKey = 'gallery-view-gallery:'.$gallery->public_id;

        if (RateLimiter::tooManyAttempts($ipKey, self::PER_IP) || RateLimiter::tooManyAttempts($galleryKey, self::PER_GALLERY)) {
            return response()->noContent();
        }

        RateLimiter::hit($ipKey, 300);
        RateLimiter::hit($galleryKey, 3600);

        $token = $request->input('guest_pass');

        $record($gallery, $guestPass->identify($gallery, is_string($token) ? $token : null) ?? 'anon-'.hash_hmac(
            'sha256',
            implode('|', [$request->ip(), $request->userAgent(), $gallery->public_id, now()->toDateString()]),
            (string) config('app.key'),
        ));

        return response()->noContent();
    }
}
