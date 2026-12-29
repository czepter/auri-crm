<?php

namespace App\Crm\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Concerns\WritesComposedMail;
use App\Crm\Data\IssuedDeepLink;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\MailDefaults;
use App\Models\StudioSettings;
use App\Notifications\Contracts\Transactional;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BookingConfirmed extends Notification implements Transactional
{
    use AppliesStudioMailIdentity;
    use WritesComposedMail;

    public function __construct(
        private readonly ClientCase $case,
        private readonly Contact $recipient,
        private readonly ?IssuedDeepLink $link = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = app(DocumentMergeData::class)->forCase($this->case);
        $default = MailDefaults::resolve('booking_confirmed', $data);
        $subject = $default['subject'] ?? "Buchungsbestätigung: {$this->case->name}";
        $body = $default['message'] ?? $this->defaultBody();

        $message = $this->composedMail($subject, $body);

        if ($this->link !== null) {
            $message->action('Projekt ansehen', $this->link->url)->line($this->link->validityLine());
        } elseif ($this->case->portal_visible) {
            $message->action(
                'Projekt ansehen',
                rtrim((string) config('portal.url'), '/')."/projekte/{$this->case->public_id}",
            );
        }

        return $this->appendStudioMailIdentity($message);
    }

    private function defaultBody(): string
    {
        $formal = StudioSettings::current()->clientAddress($this->case->addresseeCount()) === 'sie';
        $greeting = $formal ? "Guten Tag {$this->recipient->name}," : "Hallo {$this->recipient->name},";
        $date = $this->case->primaryShoot?->date?->format('d.m.Y');
        $dateLine = $date !== null
            ? "der Termin am {$date} für {$this->case->name} ist fest eingetragen."
            : "der Termin für {$this->case->name} ist fest eingetragen.";

        $closing = $formal
            ? 'Wir freuen uns auf die Zusammenarbeit.'
            : 'Ich freue mich darauf.';

        return "{$greeting}\n\n{$dateLine}\n\n{$closing}";
    }
}
