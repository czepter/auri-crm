<?php

namespace App\Automation\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Models\Contact;
use App\Crm\Support\UnsubscribeLink;
use App\Gallery\Support\GalleryMailImage;
use App\Models\StudioSettings;
use App\Notifications\Contracts\ReachesTelegram;
use App\Notifications\Data\TelegramMessage;
use App\Payments\Concerns\AttachesInvoicePdf;
use App\Payments\Models\Invoice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * A drafted client mail: subject and body as the studio edited them on the
 * compose screen. Not Transactional: an automation
 * reminder is exactly the kind of "status update about something else" mail
 * T-11's quiet hours and preferences exist to hold back.
 */
class AutomationReminder extends Notification implements ReachesTelegram
{
    use AppliesStudioMailIdentity;
    use AttachesInvoicePdf;

    private const UNSUBSCRIBE = '{Abmelde-Link}';

    // Protected: Notification's SerializesModels drops a parent's private properties from a queued subclass.
    public function __construct(
        protected readonly string $subject,
        protected readonly string $body,
        protected readonly ?Invoice $invoice = null,
        // Only the mail carries an invoice link token; the in-app copy keeps the plain body.
        protected readonly ?string $mailBody = null,
        // Set only by the team notice; TelegramTransport delivers to staff alone, so a client's copy never reaches it.
        protected readonly ?TelegramMessage $telegram = null,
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
        $unsubscribe = $this->unsubscribeUrl($notifiable);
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

    protected function unsubscribeUrl(object $notifiable): ?string
    {
        return $notifiable instanceof Contact ? UnsubscribeLink::for($notifiable) : null;
    }

    protected function studioReplyTo(StudioSettings $settings): ?string
    {
        return $settings->replyAddress();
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
