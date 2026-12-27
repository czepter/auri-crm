<?php

namespace App\Gallery\Actions;

use App\Crm\Actions\CompleteTask;
use App\Crm\Models\Task;
use App\Gallery\Models\GalleryList;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/** AURIC-134: the studio takes the sent selection; from here on the couple's list is locked. */
class AcceptGalleryList
{
    public function __construct(private readonly CompleteTask $completeTask) {}

    public function __invoke(GalleryList $list, User $actor): GalleryList
    {
        abort_if($list->sent_at === null, 422);

        if ($list->accepted_at !== null) {
            return $list;
        }

        return DB::transaction(function () use ($list, $actor) {
            $list->update(['accepted_at' => now(), 'accepted_by_user_id' => $actor->id]);

            Task::query()
                ->where('gallery_list_id', $list->id)
                ->whereNull('completed_at')
                ->get()
                ->each(fn (Task $task) => ($this->completeTask)($task, $actor));

            AuditLogger::record(
                event: 'gallery.list.accepted',
                actor: $actor,
                context: ['count' => $list->pictureCount()],
                subject: $list->public_id,
            );

            return $list;
        });
    }
}
