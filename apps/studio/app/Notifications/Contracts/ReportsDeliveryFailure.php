<?php

namespace App\Notifications\Contracts;

/** Called by SendMailNotification when the mail job fails for good. */
interface ReportsDeliveryFailure
{
    public function deliveryFailed(): void;
}
