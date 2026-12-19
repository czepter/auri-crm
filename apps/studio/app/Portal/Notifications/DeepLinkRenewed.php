<?php

namespace App\Portal\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Data\IssuedDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\Contact;
use App\Notifications\Contracts\IgnoresClientMailSwitch;
use App\Notifications\Contracts\Transactional;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Transactional: the client asked for it a moment ago on the expired-link page. */
class DeepLinkRenewed extends Notification implements IgnoresClientMailSwitch, Transactional
{
    use AppliesStudioMailIdentity;

    public function __construct(
        private readonly Contact $contact,
        private readonly DeepLinkTarget $target,
        private readonly IssuedDeepLink $link,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$to, $button] = match ($this->target) {
            DeepLinkTarget::Quote => ['zum Angebot', 'Angebot ansehen'],
            DeepLinkTarget::Questionnaire => ['zum Fragebogen', 'Fragebogen ausfüllen'],
            DeepLinkTarget::Message => ['zu den Nachrichten', 'Nachrichten lesen'],
            DeepLinkTarget::Invoice => ['zur Rechnung', 'Rechnung ansehen'],
            DeepLinkTarget::Gallery => ['zu den Bildern', 'Bilder ansehen'],
        };

        $message = (new MailMessage)
            ->subject("Neuer Link {$to}")
            ->greeting("Hallo {$this->contact->name},")
            ->line("hier ist der neue Link {$to}.")
            ->action($button, $this->link->url)
            ->line("Der Link gilt bis {$this->link->expiresAt->format('d.m.Y')}.");

        return $this->appendStudioMailIdentity($message);
    }
}
