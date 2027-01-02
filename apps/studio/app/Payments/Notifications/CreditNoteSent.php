<?php

namespace App\Payments\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Concerns\WritesComposedMail;
use App\Crm\Models\Contact;
use App\Crm\Support\CaseMergeData;
use App\Documents\Support\MailDefaults;
use App\Payments\Models\CreditNote;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\PdfFilename;
use App\Payments\Support\StoredPdf;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The Gutschrift to the client who paid the invoice it takes back. Transactional
 * like the invoice itself: a tax document, not a notification to opt out of.
 */
class CreditNoteSent extends Notification
{
    use AppliesStudioMailIdentity;
    use WritesComposedMail;

    public function __construct(private readonly CreditNote $creditNote) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = app(InvoiceMergeData::class)->forInvoice($this->creditNote->invoice, $this->creditNote);

        // After an erasure the mail goes to the project's primary; the document keeps its recipient.
        if ($notifiable instanceof Contact) {
            $data['contact'] = CaseMergeData::contact($notifiable);
        }
        $default = MailDefaults::resolve('credit_note_sent', $data);

        $effectiveRefund = $this->creditNote->effectiveRefundAmount();
        $refundSentence = ($effectiveRefund > 0 && $effectiveRefund < (int) $this->creditNote->amount)
            ? "\n\nErstattet werden {$data['creditNote']['refundAmount']}."
            : '';

        $subject = $default['subject'] ?? "Gutschrift {$this->creditNote->number}";
        $body = $default['message']
            ?? "Hallo {$data['contact']['name']},\n\nanbei die Gutschrift {$this->creditNote->number} zur Rechnung {$this->creditNote->invoice->number}.{$refundSentence}";

        $message = $this->composedMail($subject, $body);

        $pdf = StoredPdf::creditNoteContents($this->creditNote);

        if ($pdf !== null) {
            $message->attachData($pdf, PdfFilename::for($this->creditNote), ['mime' => 'application/pdf']);
        }

        return $this->appendStudioMailIdentity($message);
    }
}
