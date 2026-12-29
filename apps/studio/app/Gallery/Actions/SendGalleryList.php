<?php

namespace App\Gallery\Actions;

use App\Crm\Actions\CreateTask;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\Contact;
use App\Enums\WorkflowEventType;
use App\Gallery\Models\GalleryList;
use App\Models\WorkflowEvent;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-134: the couple hands their album selection to the studio. The studio
 * gets a task with the count; sending twice is the same click twice.
 */
class SendGalleryList
{
    public function __construct(private readonly CreateTask $createTask) {}

    public function __invoke(GalleryList $list, Contact $contact, ?string $submittedNote = null): GalleryList
    {
        abort_unless($list->is_album, 404);
        abort_if($list->isLocked(), 409);

        return DB::transaction(function () use ($list, $contact, $submittedNote) {
            $note = filled($submittedNote) ? trim($submittedNote) : null;

            $list->update([
                'sent_at' => now(),
                'sent_by_contact_id' => $contact->id,
                'submitted_note' => $note,
            ]);

            $this->createTask->forCase($list->gallery->case, [
                'title' => __('gallery.album_sent_task', ['count' => $list->pictureCount()]),
                'audience' => TaskAudience::Internal->value,
                'gallery_list_id' => $list->id,
            ]);

            WorkflowEvent::record(WorkflowEventType::AlbumOrdered, $list->gallery->case_id, ['list' => $list->public_id]);

            AuditLogger::record(
                event: 'gallery.list.sent',
                actor: null,
                context: ['contact' => $contact->public_id, 'count' => $list->pictureCount()],
                subject: $list->public_id,
            );

            return $list;
        });
    }
}
