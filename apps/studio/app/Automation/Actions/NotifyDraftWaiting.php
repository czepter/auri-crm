<?php

namespace App\Automation\Actions;

use App\Automation\Models\WorkflowDraft;
use App\Automation\Notifications\DraftWaiting;
use App\Enums\StaffRole;
use App\Models\User;
use App\Notifications\NotificationService;

/** Drafts go to the owners (StaffRole::Admin). */
class NotifyDraftWaiting
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function __invoke(WorkflowDraft $draft): void
    {
        User::query()
            ->where('role', StaffRole::Admin->value)
            ->get()
            ->each(fn (User $owner) => $this->notifications->send($owner, new DraftWaiting($draft)));
    }
}
