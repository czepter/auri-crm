<?php

namespace App\Crm\Support;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Notifications\Contracts\Transactional;
use App\Notifications\Support\NotificationPreferences;
use Illuminate\Validation\ValidationException;

/**
 * Who a client mail goes to, or why it cannot go. Asked before anything is
 * marked sent: WithholdClientMail and NotificationService drop a mail silently.
 */
class MailRecipient
{
    private function __construct(
        public readonly ?Contact $contact,
        public readonly ?string $blocker,
    ) {}

    public static function primaryOf(?ClientCase $case, string $notificationClass): self
    {
        return self::resolve($case?->primaryContact(), $notificationClass, __($case === null ? 'crm.noRecipient' : 'crm.noPrimaryContact'));
    }

    public static function of(Contact $contact, string $notificationClass): self
    {
        return self::resolve($contact, $notificationClass, __('crm.noRecipient'));
    }

    public function orFail(string $errorKey): Contact
    {
        if ($this->blocker !== null) {
            throw ValidationException::withMessages([$errorKey => $this->blocker]);
        }

        return $this->contact;
    }

    private static function resolve(?Contact $contact, string $notificationClass, string $missing): self
    {
        // An anonymised contact stays attached to a shared project.
        $contact = $contact?->dsgvo_erased_at === null ? $contact : null;

        $blocker = match (true) {
            ! StudioSettings::current()->mail_clients_enabled => __('quotes.clientMailOff'),
            $contact === null => $missing,
            blank($contact->email) => __('crm.noEmail', ['name' => $contact->name]),
            ! is_subclass_of($notificationClass, Transactional::class) && ! app(NotificationPreferences::class)->enabled($contact, $notificationClass, 'mail') => __('crm.unsubscribed', ['name' => $contact->name]),
            default => null,
        };

        return new self($contact, $blocker);
    }
}
