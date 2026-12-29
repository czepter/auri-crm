<?php

namespace App\Gallery\Actions;

use App\Crm\Actions\CompleteTask;
use App\Crm\Models\Task;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

class ReopenGalleryList
{
    public function __construct(private readonly CompleteTask $completeTask) {}

    public function __invoke(GalleryList $list, User $actor): GalleryList
    {
        abort_unless($list->is_album, 404);

        return DB::transaction(function () use ($list, $actor): GalleryList {
            $gallery = Gallery::query()->whereKey($list->gallery_id)->lockForUpdate()->firstOrFail();
            $locked = GalleryList::query()
                ->whereKey($list->id)
                ->with('items')
                ->lockForUpdate()
                ->firstOrFail()
                ->setRelation('gallery', $gallery);

            abort_unless($locked->is_album, 404);
            abort_unless($locked->isLocked(), 422);

            $lockedAlbums = GalleryList::query()
                ->where('gallery_id', $gallery->id)
                ->where('is_album', true)
                ->where(fn ($q) => $q->whereNotNull('sent_at')->orWhereNotNull('accepted_at'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $reopenedIds = $lockedAlbums->pluck('id')->push($locked->id)->unique()->values();

            GalleryList::query()
                ->where('gallery_id', $gallery->id)
                ->where('is_album', true)
                ->whereKeyNot($locked->id)
                ->whereNotNull('reopened_at')
                ->update(['reopened_at' => null]);

            GalleryList::query()
                ->whereIn('id', $reopenedIds)
                ->update([
                    'sent_at' => null,
                    'sent_by_contact_id' => null,
                    'accepted_at' => null,
                    'accepted_by_user_id' => null,
                ]);

            $locked->forceFill(['reopened_at' => now()])->save();

            Task::query()
                ->whereIn('gallery_list_id', $reopenedIds)
                ->whereNull('completed_at')
                ->get()
                ->each(fn (Task $task) => ($this->completeTask)($task, $actor));

            $locked->refresh()->setRelation('gallery', $gallery);

            AuditLogger::record(
                event: 'gallery.list.reopened',
                actor: $actor,
                context: ['count' => $locked->pictureCount()],
                subject: $locked->public_id,
            );

            return $locked;
        });
    }
}
