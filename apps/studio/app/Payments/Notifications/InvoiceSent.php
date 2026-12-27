<?php

namespace App\Payments\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Concerns\WritesComposedMail;
use App\Crm\Data\IssuedDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Support\CaseMergeData;
use App\Documents\Support\MailDefaults;
use App\Notifications\Contracts\Transactional;
use App\Payments\Concerns\AttachesInvoicePdf;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceMergeData;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

/**
 * #415: subject and paragraphs come from the compose
 * screen, and this class adds only what the screen cannot.
 *
 * The PDF travels with the mail. A § 14 UStG invoice is a document the client
 * keeps, and a link into a portal they may never sign into is not delivery of
 * it. The button is the portal page all the same, and only where the project
 * is portal_visible — the route is a 404 for every other one.
 */
class InvoiceSent extends Notification implements Transactional
{
    use AppliesStudioMailIdentity;
    use AttachesInvoicePdf;
    use WritesComposedMail;

    public function __construct(
        private readonly Invoice $invoice,
        private readonly string $subject,
        private readonly ?string $body,
        private readonly ?IssuedDeepLink $link = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** The studio's standard template where it chose one, else the plain text this class has always started from. */
    public static function defaultSubject(Invoice $invoice, ?Contact $recipient = null): string
    {
        return MailDefaults::resolve('invoice_sent', self::mergeData($invoice, $recipient))['subject']
            ?? __('payments.invoice').' '.$invoice->number;
    }

    /** The compose screen's starting text, and what the create screen's preview shows in its place. */
    public static function defaultMessage(Invoice $invoice, ?Contact $recipient = null): string
    {
        $default = MailDefaults::resolve('invoice_sent', self::mergeData($invoice, $recipient));

        if ($default !== null) {
            return $default['message'];
        }

        $contact = $recipient ?? $invoice->contact;
        $name = $contact?->dsgvo_erased_at === null ? $contact?->name : null;

        return ($name === null ? 'Guten Tag,' : "Hallo {$name},")."\n\nanbei die Rechnung {$invoice->number}.";
    }

    /**
     * The mail addresses whoever receives it; the document keeps the invoice's own contact.
     *
     * @return array<string, mixed>
     */
    public static function mergeData(Invoice $invoice, ?Contact $recipient = null): array
    {
        $data = app(InvoiceMergeData::class)->forInvoice($invoice);

        return $recipient === null && $invoice->contact?->dsgvo_erased_at === null
            ? $data
            : [...$data, 'contact' => CaseMergeData::contact($recipient)];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = $this->composedMail($this->subject, $this->body);
        $project = $this->invoice->case;
        $dueOn = $this->invoice->isPaid() ? null : $this->invoice->dueOn();

        // What the attachment says, readable without opening it.
        $message->line(sprintf(
            'Rechnungsbetrag %s%s.',
            Number::currency($this->invoice->amount() / 100, in: 'EUR', locale: 'de'),
            $dueOn === null ? '' : ', zahlbar bis '.$dueOn->format('d.m.Y'),
        ));

        if ($this->link !== null) {
            $message->action('Rechnung ansehen', $this->link->url)->line($this->link->validityLine());
        } elseif ($project?->portal_visible) {
            $message->action(
                'Rechnung ansehen',
                config('portal.url')."/projekte/{$project->public_id}/zahlungen/{$this->invoice->public_id}",
            );
        }

        $this->attachInvoicePdf($message, $this->invoice);

        // No unsubscribe: an invoice is transactional, not a notification a client can opt out of.
        return $this->appendStudioMailIdentity($message);
    }
}
