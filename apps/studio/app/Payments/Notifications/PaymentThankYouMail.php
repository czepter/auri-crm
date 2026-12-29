<?php

namespace App\Payments\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Concerns\WritesComposedMail;
use App\Crm\Data\IssuedDeepLink;
use App\Models\StudioSettings;
use App\Notifications\Contracts\Transactional;
use App\Payments\Models\Invoice;
use App\Portal\Support\PortalSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

class PaymentThankYouMail extends Notification implements Transactional
{
    use AppliesStudioMailIdentity;
    use WritesComposedMail;

    public function __construct(
        private readonly Invoice $invoice,
        private readonly int $receivedAmount,
        private readonly int $remainingAmount,
        private readonly ?IssuedDeepLink $link = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $formal = StudioSettings::current()->clientAddress(1) === 'sie';
        $received = Number::currency($this->receivedAmount / 100, in: 'EUR', locale: 'de');
        $remaining = Number::currency($this->remainingAmount / 100, in: 'EUR', locale: 'de');
        $number = $this->invoice->number;
        $name = is_string($notifiable->name ?? null) ? trim($notifiable->name) : '';
        $firstName = $name === '' ? '' : explode(' ', $name, 2)[0];

        $greeting = match (true) {
            $formal && $name !== '' => "Guten Tag {$name},",
            $formal => 'Guten Tag,',
            $firstName !== '' => "Hallo {$firstName},",
            default => 'Hallo,',
        };

        if ($this->remainingAmount > 0) {
            $subject = "Teilzahlung erhalten – Rechnung {$number}";
            $body = $formal
                ? "{$greeting}\n\nvielen Dank – Ihre Teilzahlung über {$received} zu Rechnung {$number} ist bei uns eingegangen. Offen sind noch {$remaining}."
                : "{$greeting}\n\nvielen Dank – deine Teilzahlung über {$received} zu Rechnung {$number} ist bei uns eingegangen. Offen sind noch {$remaining}.";
        } else {
            $subject = "Zahlung erhalten – Rechnung {$number}";
            $body = $formal
                ? "{$greeting}\n\nvielen Dank – Ihre Zahlung über {$received} zu Rechnung {$number} ist bei uns eingegangen. Damit ist die Rechnung vollständig beglichen."
                : "{$greeting}\n\nvielen Dank – deine Zahlung über {$received} zu Rechnung {$number} ist bei uns eingegangen. Damit ist die Rechnung vollständig beglichen.";
        }

        $message = $this->composedMail($subject, $body);
        $project = $this->invoice->case;

        if ($this->link !== null) {
            $message->action('Rechnung ansehen', $this->link->url)->line($this->link->validityLine());
        } elseif ($project?->portal_visible
            && ! (bool) StudioSettings::current()->portal_maintenance_enabled
            && app(PortalSettings::class)->paymentStatusEnabled($notifiable)) {
            $message->action(
                'Rechnung ansehen',
                config('portal.url')."/projekte/{$project->public_id}/zahlungen/{$this->invoice->public_id}",
            );
        }

        return $this->appendStudioMailIdentity($message);
    }
}
