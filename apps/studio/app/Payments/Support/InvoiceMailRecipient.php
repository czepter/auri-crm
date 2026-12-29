<?php

namespace App\Payments\Support;

use App\Crm\Support\MailRecipient;
use App\Payments\Models\Invoice;
use App\Payments\Notifications\InvoiceSent;

final class InvoiceMailRecipient
{
    /** Only an erased or missing invoice contact hands the mail to the project's primary; the document keeps its own. */
    public static function for(Invoice $invoice, string $notification = InvoiceSent::class): MailRecipient
    {
        return $invoice->contact !== null && $invoice->contact->dsgvo_erased_at === null
            ? MailRecipient::of($invoice->contact, $notification)
            : MailRecipient::primaryOf($invoice->case, $notification);
    }
}
