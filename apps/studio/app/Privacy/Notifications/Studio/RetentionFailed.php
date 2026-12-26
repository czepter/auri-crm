<?php

namespace App\Privacy\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Notifications\Studio\StudioEventNotification;

class RetentionFailed extends StudioEventNotification
{
    public function __construct(private readonly Contact $contact) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['in_app'];
    }

    public function title(): string
    {
        return 'Löschung fehlgeschlagen';
    }

    public function body(): string
    {
        return "{$this->contact->name} wurde nicht gelöscht. Von Hand löschen oder den nächsten Lauf abwarten.";
    }

    public function url(): string
    {
        return "/kontakte/{$this->contact->public_id}";
    }

    public function case(): ?ClientCase
    {
        return null;
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return [...parent::toArray($notifiable), 'contact' => $this->contact->public_id];
    }
}
