<?php

namespace App\Gallery\Actions;

use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryView;

/**
 * C-21 (#256), AURIC-355: "Aufgerufen", for the portal and the guest viewer
 * alike.
 *
 * Once per visitor per day, which is the folding DownloadEvent already uses:
 * a couple showing their parents the pictures on a laptop is one visit, not
 * forty. The unique index enforces it, so two tabs opening at once cannot
 * write two rows. galleries.view_count follows the rows: it is what the
 * couple's own screen shows, and it counts what happened before the table
 * existed.
 *
 * The caller has already opened the gate; what is left here is whether there
 * are pictures behind it for this visitor. A guest on a gallery whose sets
 * are all for the client sees a sign-in button, not a photograph.
 */
class RecordGalleryView
{
    public function __invoke(Gallery $gallery, string $visitor, ?Contact $contact = null): void
    {
        if ($gallery->isWithdrawn() || $gallery->expires_at?->isPast() || $gallery->view_mode === 'locked'
            || ($gallery->currentVersion?->assetsFor($contact !== null) ?? []) === []) {
            return;
        }

        $recorded = GalleryView::query()->insertOrIgnore([
            'tenant_id' => config('tenancy.tenant_id'),
            'gallery_id' => $gallery->id,
            'contact_id' => $contact?->id,
            'visitor_identifier' => $visitor,
            'viewed_on' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($recorded > 0) {
            $gallery->increment('view_count');
        }
    }
}
