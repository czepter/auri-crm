<?php

namespace App\Gallery\Actions;

use App\Gallery\Models\GalleryList;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

class ReopenGalleryList
{
    public function __invoke(GalleryList $list, User $actor): GalleryList
    {
        abort_unless($list->is_album, 404);
        abort_unless($list->isLocked(), 422);

        return DB::transaction(function () use ($list, $actor) {
            $list->update([
                'sent_at' => null,
                'sent_by_contact_id' => null,
                'accepted_at' => null,
                'accepted_by_user_id' => null,
            ]);

            AuditLogger::record(
                event: 'gallery.list.reopened',
                actor: $actor,
                context: ['count' => $list->pictureCount()],
                subject: $list->public_id,
            );

            return $list;
        });
    }
}
