<?php

namespace App\Crm\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Concerns\WritesComposedMail;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\MergeFieldResolver;
use App\Documents\Support\PlainTextBody;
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
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $body] = $this->resolveContent();

        $message = $this->composedMail($subject, $body);

        if ($this->case->portal_visible) {
            $message->action(
                'Projekt ansehen',
                rtrim((string) config('portal.url'), '/')."/projekte/{$this->case->public_id}",
            );
        }

        return $this->appendStudioMailIdentity($message);
    }

    /** @return array{0: string, 1: string} */
    private function resolveContent(): array
    {
        $fallbackSubject = "Buchungsbestätigung: {$this->case->name}";
        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::Mail)
            ->whereRaw('lower(name) = ?', ['buchung bestätigt'])
            ->orderBy('id')
            ->first();

        if ($template !== null) {
            $data = app(DocumentMergeData::class)->forCase($this->case);
            $subject = MergeFieldResolver::resolve($template->subject ?? $fallbackSubject, $data);
            $body = PlainTextBody::fromHtml(MergeFieldResolver::resolve($template->body, $data));

            if (filled(trim($subject)) && filled(trim($body))) {
                return [$subject, $body];
            }
        }

        return [$fallbackSubject, $this->defaultBody()];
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
