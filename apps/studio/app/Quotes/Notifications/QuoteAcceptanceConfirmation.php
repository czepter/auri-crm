<?php

namespace App\Quotes\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Concerns\WritesComposedMail;
use App\Documents\Support\MailDefaults;
use App\Models\StudioSettings;
use App\Notifications\Contracts\IgnoresClientMailSwitch;
use App\Notifications\Contracts\Transactional;
use App\Quotes\Models\Quote;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A notice, not a receipt: it tells the contact an acceptance was recorded
 * in their name, so one they did not make gets noticed. Transactional and
 * past the client-mail switch for that reason. It carries no link and no
 * token, so forwarding it opens nothing. It asks for a reply only when one
 * reaches the studio rather than the sender address.
 */
class QuoteAcceptanceConfirmation extends Notification implements IgnoresClientMailSwitch, Transactional
{
    use AppliesStudioMailIdentity;
    use WritesComposedMail;

    public function __construct(private readonly Quote $quote) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $settings = StudioSettings::current();
        $at = $this->quote->accepted_at->setTimezone($settings->localTimezone());
        $when = "am {$at->format('d.m.Y')} um {$at->format('H:i')} Uhr";
        $number = $this->quote->number;

        $replies = $settings->replyAddress() !== null;

        [$accepted, $denial] = [
            'sie' => [
                "Sie haben das Angebot {$number} {$when} angenommen.",
                $replies
                    ? 'Das waren Sie nicht? Antworten Sie auf diese Mail oder melden Sie sich bei uns.'
                    : 'Das waren Sie nicht? Melden Sie sich bitte bei uns.',
            ],
            'du' => [
                "Du hast das Angebot {$number} {$when} angenommen.",
                $replies
                    ? 'Das warst du nicht? Antworte auf diese Mail oder melde dich bei uns.'
                    : 'Das warst du nicht? Melde dich bitte bei uns.',
            ],
            'ihr' => [
                "Ihr habt das Angebot {$number} {$when} angenommen.",
                $replies
                    ? 'Das wart ihr nicht? Antwortet auf diese Mail oder meldet euch bei uns.'
                    : 'Das wart ihr nicht? Meldet euch bitte bei uns.',
            ],
        ][$settings->clientAddress($this->quote->case->contacts()->count())];

        $default = MailDefaults::resolve('quote_accepted', QuoteSent::mergeData($this->quote));

        $message = $this->composedMail(
            $default['subject'] ?? "Angebot {$number} angenommen",
            $default['message'] ?? "Hallo {$notifiable->name},\n\n{$accepted}",
        );

        // The notice exists to flag acceptances the contact did not make; a template must not drop it.
        $message->line($denial);

        return $this->appendStudioMailIdentity($message);
    }

    protected function studioReplyTo(StudioSettings $settings): ?string
    {
        return $settings->replyAddress();
    }
}
