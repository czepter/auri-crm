<?php

namespace App\Engagement\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Notifications\Studio\StudioEventNotification;
use App\Engagement\Models\InboundMessage;

class InboundMessageNeedsTriage extends StudioEventNotification
{
    public function __construct(private readonly InboundMessage $inbound) {}

    public function title(): string
    {
        return 'E-Mail zu prüfen';
    }

    public function body(): string
    {
        $sender = $this->inbound->contact?->name ?? $this->inbound->from_address;
        $project = $this->inbound->thread?->case?->name;

        return $project === null
            ? $sender
            : "{$sender} · {$project}";
    }

    public function url(): string
    {
        return '/posteingang';
    }

    public function case(): ?ClientCase
    {
        return $this->inbound->thread?->case;
    }
}
