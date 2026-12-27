<?php

namespace App\Payments\Concerns;

use App\Payments\Models\Invoice;
use App\Payments\Support\PdfFilename;
use App\Payments\Support\StoredPdf;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * #415: the invoice PDF on a client mail, rendered on demand where it is
 * missing. Where it still cannot be had (render or storage failure) the mail
 * goes without it: the compose screen blocks the manual send in that case,
 * automation reminders still go.
 */
trait AttachesInvoicePdf
{
    protected function attachInvoicePdf(MailMessage $message, ?Invoice $invoice): MailMessage
    {
        $pdf = $invoice === null ? null : StoredPdf::contents($invoice);

        if ($pdf === null) {
            return $message;
        }

        return $message->attachData($pdf, PdfFilename::for($invoice), ['mime' => 'application/pdf']);
    }
}
