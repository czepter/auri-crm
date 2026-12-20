<?php

namespace App\Automation\Notifications;

use App\Automation\Models\WorkflowDraft;
use App\Notifications\Contracts\ReachesTelegram;
use App\Notifications\Data\TelegramMessage;
use App\Notifications\Enums\TelegramEvent;
use Illuminate\Notifications\Notification;

/** Telegram only: the Posteingang already lists the draft. */
class DraftWaiting extends Notification implements ReachesTelegram
{
    public function __construct(private readonly WorkflowDraft $draft) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['telegram'];
    }

    public function telegram(): TelegramMessage
    {
        return new TelegramMessage(TelegramEvent::Drafts, 'Entwurf wartet', $this->draft->case?->name, url('/posteingang/entwuerfe'));
    }
}
