<?php

namespace App\Quotes\Notifications;

use App\Crm\Data\IssuedDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Support\CaseMergeData;
use App\Crm\Support\MailRecipient;
use App\Documents\Support\DocumentMergeData;
use App\Models\StudioSettings;
use App\Portal\Support\LegalTexts;
use App\Quotes\Models\Quote;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

/**
 * Tells a client a quote is on its way. Sent to the Contact itself — Contact
 * gained the Notifiable trait in T-11 precisely so a client-facing send can
 * carry a real identity rather than an on-demand address, which is what lets
 * T-11's preferences apply to it at all.
 *
 * Never queued: App\Quotes\Actions\SendQuote sends this in the same request
 * that flips the quote to sent, per the issue's own reasoning that a single
 * quote email is not worth the queue M-00 shipped.
 *
 * Links to Q-07's portal quote screen, but only when the studio has made the
 * project portal_visible: the portal route is a 404 for every other project,
 * and a button into a 404 is worse than no button. Signing in is the portal's
 * own problem from there — the link lands on the magic-link screen when the
 * contact has no session, same as any other portal URL.
 *
 * T-11: NOT Transactional — a quote is business content about something that
 * already happened elsewhere (SendQuote's own DB write), not a credential
 * the client is waiting on this instant, so both a preference and the
 * one-click unsubscribe this mail's footer links to can hold it.
 */
class QuoteSent extends Notification
{
    /**
     * $customSubject and $customMessage: the compose screen's own fields —
     * both null on every other caller (markSent's own direct send, the
     * tests below), which keeps this exactly the mail it was before.
     */
    public function __construct(
        private readonly Quote $quote,
        private readonly ?string $customSubject = null,
        private readonly ?string $customMessage = null,
        private readonly ?IssuedDeepLink $link = null,
    ) {}

    /** @return array<string, mixed> */
    public static function mergeData(Quote $quote): array
    {
        $case = $quote->case;

        return [
            ...app(DocumentMergeData::class)->forCase($case),
            'contact' => CaseMergeData::contact(MailRecipient::primaryOf($case, self::class)->contact),
            'quote' => [
                'number' => $quote->number,
                'sentOn' => $quote->sent_at?->format('d.m.Y') ?? '',
                'validUntil' => $quote->valid_until?->format('d.m.Y') ?? '',
                'total' => DocumentMergeData::money((int) $quote->gross()),
            ],
        ];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $possessive = [
            'sie' => 'Ihr',
            'du' => 'Dein',
            'ihr' => 'Euer',
        ][StudioSettings::current()->clientAddress($this->quote->case->addresseeCount())];

        $message = (new MailMessage)->subject($this->customSubject ?: "{$possessive} Angebot {$this->quote->number}");

        if ($this->customMessage !== null && trim($this->customMessage) !== '') {
            // The compose screen's paragraphs, blank-line separated —
            // already the studio's own greeting, so MailMessage's own
            // ->greeting() would double it.
            foreach (preg_split('/\n{2,}/', trim($this->customMessage)) as $paragraph) {
                $message->line($paragraph);
            }
        } else {
            $message->greeting('Hallo,');
        }

        // The same figure QuoteWorkspace's own summaryRows shows: Rabatt only
        // when there is one, USt. only for a regelbesteuertes Studio — a
        // Kleinunternehmer's net already is the amount due.
        if ($this->quote->discount_amount > 0 && ! $this->quote->discount_hidden) {
            $message
                ->line('Zwischensumme: '.Number::currency($this->quote->total / 100, in: 'EUR', locale: 'de'))
                ->line('Rabatt: −'.Number::currency($this->quote->discount_amount / 100, in: 'EUR', locale: 'de'));
        }

        if ($this->quote->vat_mode === 'standard') {
            $rate = rtrim(rtrim(number_format($this->quote->vat_rate / 100, 2, ',', '.'), '0'), ',');

            $message
                ->line('Netto: '.Number::currency($this->quote->net / 100, in: 'EUR', locale: 'de'))
                ->line("USt. {$rate} %: ".Number::currency(($this->quote->vat_amount ?? 0) / 100, in: 'EUR', locale: 'de'))
                ->line('Gesamtbetrag: '.Number::currency($this->quote->gross() / 100, in: 'EUR', locale: 'de'));
        } else {
            $message->line('Gesamtbetrag: '.Number::currency($this->quote->gross() / 100, in: 'EUR', locale: 'de'));
        }

        if ($this->quote->valid_until !== null) {
            $message->line("Das Angebot ist gültig bis {$this->quote->valid_until->format('d.m.Y')}.");
        }

        // A text hosted in the portal comes back as a relative path.
        foreach (LegalTexts::attachedUrls() as $text => $url) {
            $label = $text === 'agb' ? 'AGB' : 'Widerrufsbelehrung';
            $message->line("[{$label}](".(str_starts_with($url, '/') ? config('portal.url').$url : $url).')');
        }

        // Both links below are portal paths, so they compose against
        // config('portal.url') and never url(): SendQuote runs on the admin
        // surface, and the mail queue re-renders this on the worker, which is
        // admin too. url() would put the studio's host in front of a route
        // only the portal serves.
        // Issued by SendQuote, not here: toMail() runs again on the queue
        // worker and in previews, and each run would mint another token.
        if ($this->link !== null) {
            $message->action('Angebot ansehen', $this->link->url)->line($this->link->validityLine());
        } elseif ($this->quote->case->portal_visible) {
            $message->action(
                'Angebot ansehen',
                config('portal.url')."/projekte/{$this->quote->case->public_id}/angebot"
            );
        }

        // T-11: the unsubscribe every non-transactional mail must carry.
        // A literal path rather than route('portal.unsubscribe.show', ...):
        // the admin process never registers the portal's route table at all
        // (Surface::registerRoutes()).
        if ($notifiable instanceof Contact) {
            $message->line(
                '[Benachrichtigungen abbestellen]('
                .config('portal.url')."/abmelden/{$notifiable->public_id}".')'
            );
        }

        return $message;
    }
}
