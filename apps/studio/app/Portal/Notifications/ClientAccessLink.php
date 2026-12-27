<?php

namespace App\Portal\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Notifications\Contracts\IgnoresClientMailSwitch;
use App\Notifications\Contracts\Transactional;
use App\Portal\Models\ClientAccess;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * T-11: Transactional — the client is waiting on this magic link right now,
 * so no preference ever holds it back.
 */
class ClientAccessLink extends Notification implements IgnoresClientMailSwitch, Transactional
{
    use AppliesStudioMailIdentity;

    public function __construct(
        private readonly Contact $contact,
        private readonly string $url,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $settings = StudioSettings::current();
        $formal = $settings->clientAddress() === 'sie';
        $studio = $settings->display_name ?? config('app.name');

        $message = (new MailMessage)
            ->subject($formal ? 'Ihr Zugang zum Kundenbereich' : 'Euer Zugang zum Kundenbereich')
            ->greeting("Hallo {$this->contact->name},")
            ->line($formal
                ? "Mit diesem Link melden Sie sich im Kundenbereich von {$studio} an."
                : "Mit diesem Link meldet ihr euch im Kundenbereich von {$studio} an.")
            ->action('Kundenbereich öffnen', $this->url)
            // Said plainly, because a link that stops working without warning
            // reads as a broken system rather than as a deliberate one.
            ->line('Der Link gilt '.ClientAccess::VALID_FOR_MINUTES.' Minuten und funktioniert einmal.')
            ->line($formal
                ? 'Wenn Sie das nicht angefordert haben, können Sie diese E-Mail ignorieren.'
                : 'Wenn ihr das nicht angefordert habt, könnt ihr diese E-Mail ignorieren.');

        // The portal always says ihr/euch to an informal studio's clients,
        // whatever the contact count clientAddress() splits on.
        $message->viewData['address'] = $formal ? 'sie' : 'ihr';

        // T-06: from/reply-to/BCC and the signature+legal footer, resolved
        // per tenant at send time rather than from MAIL_FROM_ADDRESS.
        return $this->appendStudioMailIdentity($message);
    }
}
