<?php

namespace App\Gallery\Actions;

use App\Crm\Actions\CreateTask;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\Contact;
use App\Enums\WorkflowEventType;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Models\WorkflowEvent;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-821: locks the couple's album selection immediately upon send and
 * creates a studio task. Serializes on the Gallery row so parallel or partner
 * sends cannot race or duplicate tasks.
 */
class SendGalleryList
{
    public function __construct(private readonly CreateTask $createTask) {}

    public function __invoke(GalleryList $list, Contact $contact, ?string $submittedNote = null): GalleryList
    {
        abort_unless($list->is_album, 404);

        return DB::transaction(function () use ($list, $contact, $submittedNote): GalleryList {
            $gallery = Gallery::query()->whereKey($list->gallery_id)->lockForUpdate()->firstOrFail();
            $locked = GalleryList::query()
                ->whereKey($list->id)
                ->with('items')
                ->lockForUpdate()
                ->firstOrFail()
                ->setRelation('gallery', $gallery);

            abort_unless($locked->is_album, 404);
            abort_if($locked->isLocked() || $gallery->hasLockedAlbum(), 409);

            $count = $locked->pictureCount();
            abort_if($count === 0, 422);

            $note = filled($submittedNote) ? trim($submittedNote) : null;

            $locked->update([
                'sent_at' => now(),
                'sent_by_contact_id' => $contact->id,
                'submitted_note' => $note,
            ]);

            $this->createTask->forCase($gallery->case, [
                'title' => __('gallery.album_sent_task', ['count' => $count]),
                'audience' => TaskAudience::Internal->value,
                'gallery_list_id' => $locked->id,
            ]);

            WorkflowEvent::record(WorkflowEventType::AlbumOrdered, $gallery->case_id, ['list' => $locked->public_id]);

            AuditLogger::record(
                event: 'gallery.list.sent',
                actor: null,
                context: ['contact' => $contact->public_id, 'count' => $count],
                subject: $locked->public_id,
            );

            return $locked;
        });
    }
}
