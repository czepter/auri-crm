<?php

namespace App\Gallery\Actions;

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryDownloadLink;
use App\Gallery\Models\GalleryGuest;
use App\Media\Models\ZipBuild;

/**
 * Mints the "Herunterladen" mail's own link — signed by a stored token
 * rather than Illuminate\Support\Facades\URL::temporarySignedRoute(), which
 * GalleryDownloadController::partUrl() can use because it always runs
 * inside a real portal request. NotifyZipWaiters calls this from a queued
 * job, which the worker always processes on the admin surface (see
 * docker-compose.yml) — a surface whose router has never heard of a portal
 * route name to sign against. A stored token needs no route table on either
 * end, only a database both surfaces already share.
 */
class IssueGalleryDownloadLink
{
    /**
     * Portal and guest builds alike lead to the gallery address: the token
     * opens this one build's parts there without a sign-in (AURIC-348).
     */
    public function __invoke(Gallery $gallery, ZipBuild $build, GalleryGuest $guest): string
    {
        $token = bin2hex(random_bytes(32));

        GalleryDownloadLink::create([
            'gallery_id' => $gallery->id,
            'zip_build_id' => $build->id,
            'gallery_guest_id' => $guest->id,
            'token_hash' => GalleryDownloadLink::hash($token),
            'expires_at' => now()->addDays(GalleryDownloadLink::VALID_FOR_DAYS),
            'download_pin_version' => $gallery->download_pin_version,
            'view_password_version' => $gallery->view_password_version,
        ]);

        return $gallery->publicUrl()."/download/{$token}";
    }
}
