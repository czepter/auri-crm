<?php

namespace App\Crm\Actions;

use App\Crm\Models\Contact;
use App\Models\User;
use App\Support\AuditLogger;

class UpdateContact
{
    /** @param array<string, mixed> $attributes */
    public function __invoke(Contact $contact, array $attributes, ?User $actor = null): Contact
    {
        $contact->update($attributes);

        if ($contact->wasChanged('email')) {
            AuditLogger::record(
                event: 'contact.email_changed',
                actor: $actor,
                subject: $contact->public_id,
            );
        }

        return $contact;
    }
}
