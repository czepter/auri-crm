<?php

namespace App\Automation\Notifications;

use App\Notifications\Contracts\Transactional;

/** A payment reminder reaches a client who unsubscribed, so it offers no unsubscribe link. */
class PaymentReminderMail extends AutomationReminder implements Transactional
{
    protected function unsubscribeUrl(object $notifiable): ?string
    {
        return null;
    }
}
