<?php

namespace App\Quotes\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Data\IssuedDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Support\MailRecipient;
use App\Documents\Support\MailDefaults;
use App\Models\StudioSettings;
use App\Notifications\Support\ComposedParagraph;
use App\Quotes\Models\Quote;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A nudge about a quote that went out and has had no answer. Not Transactional: the unsubscribe applies. */
class QuoteFollowUp extends Notification
{
    use AppliesStudioMailIdentity;

    public function __construct(
        private readonly Quote $quote,
        private readonly string $customSubject,
        private readonly string $customMessage,
        private readonly ?IssuedDeepLink $link = null,
    ) {}

    /** @return array{subject: string, message: string} */
    public static function defaults(Quote $quote): array
    {
        $case = $quote->case;
        $address = StudioSettings::current()->clientAddress($case->addresseeCount());
        $name = MailRecipient::primaryOf($case, self::class)->contact?->name;
        $since = $quote->sent_at?->format('d.m.Y');

        $subject = [
            'sie' => "Ihr Angebot {$quote->number}",
            'du' => "Dein Angebot {$quote->number}",
            'ihr' => "Euer Angebot {$quote->number}",
        ][$address];

        $body = [
            'sie' => "das Angebot {$quote->number} liegt seit {$since} bei Ihnen. Gibt es Fragen oder Änderungswünsche? Ich passe es gern an.",
            'du' => "das Angebot {$quote->number} liegt seit {$since} bei dir. Gibt es Fragen oder Änderungswünsche? Ich passe es gern an.",
            'ihr' => "das Angebot {$quote->number} liegt seit {$since} bei euch. Gibt es Fragen oder Änderungswünsche? Ich passe es gern an.",
        ][$address];

        $default = MailDefaults::resolve('quote_follow_up', QuoteSent::mergeData($quote));

        return [
            'subject' => $default['subject'] ?? $subject,
            'message' => $default['message'] ?? 'Hallo'.($name ? " {$name}" : '').",\n\n{$body}",
        ];
    }

    /** QuoteSent's rule: the follow-up carries the same deep link. Only the way out differs, there is nothing to mark as sent. */
    public static function blocker(Quote $quote, Contact $contact): ?string
    {
        return QuoteSent::blocker($quote, $contact) === null ? null : __('quotes.noFollowUpLink', ['name' => $contact->name]);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject($this->customSubject);

        foreach (preg_split('/\n{2,}/', trim($this->customMessage)) as $paragraph) {
            $message->line(ComposedParagraph::line($paragraph));
        }

        if ($this->link !== null) {
            $message->action('Angebot ansehen', $this->link->url)->line($this->link->validityLine());
        } elseif ($this->quote->case->portal_visible) {
            $message->action('Angebot ansehen', config('portal.url')."/projekte/{$this->quote->case->public_id}/angebot");
        }

        if ($notifiable instanceof Contact) {
            $message->line('[Benachrichtigungen abbestellen]('.config('portal.url')."/abmelden/{$notifiable->public_id}".')');
        }

        return $this->appendStudioMailIdentity($message);
    }
}
