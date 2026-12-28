<?php

namespace App\Privacy\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Notifications\Studio\StudioEventNotification;
use App\Privacy\Models\DsgvoRequest;

class DsgvoRequested extends StudioEventNotification
{
    public function __construct(private readonly DsgvoRequest $request) {}

    public function title(): string
    {
        return 'Datenschutz-Anfrage';
    }

    public function body(): string
    {
        return sprintf('%s · %s · Antwort bis %s', $this->request->contact->name, $this->request->label(), $this->request->dueOn()->format('d.m.Y'));
    }

    /** @return list<string> */
    public function lines(): array
    {
        return [sprintf(
            '%s hat im Portal %s angefragt. Die Frist zur Antwort endet am %s.',
            $this->request->contact->name,
            $this->request->kind === DsgvoRequest::EXPORT ? 'eine Datenkopie' : 'die Löschung',
            $this->request->dueOn()->format('d.m.Y'),
        )];
    }

    public function url(): string
    {
        return "/kontakte/{$this->request->contact->public_id}";
    }

    public function case(): ?ClientCase
    {
        return null;
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return [...parent::toArray($notifiable), 'contact' => $this->request->contact->public_id];
    }
}
