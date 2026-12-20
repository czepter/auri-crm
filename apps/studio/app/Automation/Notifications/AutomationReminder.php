<?php

namespace App\Automation\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Models\Contact;
use App\Gallery\Support\GalleryMailImage;
use App\Notifications\Contracts\ReachesTelegram;
use App\Notifications\Data\TelegramMessage;
use App\Payments\Concerns\AttachesInvoicePdf;
use App\Payments\Models\Invoice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * E-08's mail: a rule's subject and body, already resolved against the
 * anchor's project by FireAutomationRule — or, for a client draft, what the
 * studio edited on the compose screen. Not Transactional: an automation
 * reminder is exactly the kind of "status update about something else" mail
 * T-11's quiet hours and preferences exist to hold back.
 */
class AutomationReminder extends Notification implements ReachesTelegram
{
    use AppliesStudioMailIdentity;
    use AttachesInvoicePdf;

    private const UNSUBSCRIBE = '{Abmelde-Link}';

    public function __construct(
        private readonly string $subject,
        private readonly string $body,
        private readonly ?Invoice $invoice = null,
        // Only the mail carries an invoice link token; the in-app copy keeps the plain body.
        private readonly ?string $mailBody = null,
        // Set only by the team notice; TelegramTransport delivers to staff alone, so a client's copy never reaches it.
        private readonly ?TelegramMessage $telegram = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'in_app', 'telegram'];
    }

    public function telegram(): ?TelegramMessage
    {
        return $this->telegram;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject($this->subject);
        $body = $this->mailBody ?? $this->body;
        // AURIC-149: every mail to a contact carries their own unsubscribe link, where the text puts it or at the end.
        $unsubscribe = $notifiable instanceof Contact ? config('portal.url')."/abmelden/{$notifiable->public_id}" : null;
        $link = $unsubscribe === null ? '' : '<a href="'.e($unsubscribe).'">Abmelden</a>';

        foreach (preg_split('/\n{2,}/', trim($body)) as $paragraph) {
            $html = GalleryMailImage::isUrl(trim($paragraph))
                ? '<img src="'.e(trim($paragraph)).'" alt="" width="570" style="display:block;width:100%;max-width:570px;height:auto;border:0">'
                : str_replace(self::UNSUBSCRIBE, $link, nl2br(e($paragraph)));

            if (trim($html) !== '') {
                $message->line(new HtmlString($html));
            }
        }

        if ($unsubscribe !== null && ! str_contains($body, self::UNSUBSCRIBE)) {
            $message->line(new HtmlString($link));
        }

        $this->attachInvoicePdf($message, $this->invoice);

        return $this->appendStudioMailIdentity($message);
    }

    public function subject(): string
    {
        return $this->subject;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function toArray(object $notifiable): array
    {
        return ['subject' => $this->subject, 'body' => trim(str_replace(self::UNSUBSCRIBE, '', $this->body))];
    }
}
