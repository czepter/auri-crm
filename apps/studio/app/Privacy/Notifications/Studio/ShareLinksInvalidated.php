<?php

namespace App\Privacy\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Notifications\Studio\StudioEventNotification;

class ShareLinksInvalidated extends StudioEventNotification
{
    public function __construct(private readonly ClientCase $project) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['in_app'];
    }

    public function title(): string
    {
        return 'Freigabe-Links erneuert';
    }

    public function body(): string
    {
        return "{$this->project->name} — bisherige Freigabe-Links sind ungültig. Bei Bedarf neu teilen.";
    }

    public function url(): string
    {
        return $this->project->isBooked()
            ? "/auftraege/{$this->project->public_id}"
            : "/anfragen/{$this->project->public_id}";
    }

    public function case(): ?ClientCase
    {
        return $this->project;
    }
}
