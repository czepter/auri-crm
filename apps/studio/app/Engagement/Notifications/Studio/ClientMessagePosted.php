<?php

namespace App\Engagement\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Notifications\Studio\StudioEventNotification;
use App\Engagement\Models\Message;
use App\Notifications\Contracts\ReachesTelegram;
use App\Notifications\Data\TelegramMessage;
use App\Notifications\Enums\TelegramEvent;

class ClientMessagePosted extends StudioEventNotification implements ReachesTelegram
{
    public function __construct(private readonly Message $message) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [...parent::via($notifiable), 'telegram'];
    }

    /* The project's name, never the message: body() is the case name, and the text stays in Auri. */
    public function telegram(): TelegramMessage
    {
        return new TelegramMessage(TelegramEvent::Reply, 'Kundenantwort eingegangen', $this->body(), url($this->url()));
    }

    public function title(): string
    {
        return 'Neue Nachricht';
    }

    public function body(): string
    {
        return $this->message->thread->case?->name ?? 'Portal';
    }

    /* A thread that names no booking yet is read in the Posteingang — the
       same split /posteingang/unterhaltung/{thread} already makes. */
    public function url(): string
    {
        $project = $this->message->thread->case;

        return $project === null ? '/posteingang' : "/auftraege/{$project->public_id}/nachrichten";
    }

    public function case(): ?ClientCase
    {
        return $this->message->thread->case;
    }
}
