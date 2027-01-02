<?php

namespace App\Payments\Notifications;

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\Contact;
use App\Crm\Support\CaseMergeData;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\MailDefaults;
use App\Models\StudioSettings;
use App\Payments\Models\PaymentInstallment;
use App\Portal\Support\PortalSettings;
use Illuminate\Support\Number;

/**
 * T-25: the text of the reminder for an open rate. It never goes out on its
 * own: DetectOverdueInstallments files it as a draft in the Posteingang.
 *
 * It says Erinnerung and it means Erinnerung. "Verzug" is a legal term with
 * conditions this software does not check, so it stays in the studio's own
 * message, where it sorts a list rather than making a claim to the reader.
 */
class PaymentReminder
{
    public function __construct(
        private readonly PaymentInstallment $installment,
    ) {}

    /**
     * AURIC-122: at sending, the payments address in the draft becomes a deep
     * link to the invoice, so a reminder opens without a sign-in.
     */
    public function withInvoiceLink(string $body, Contact $contact): string
    {
        $invoice = $this->installment->invoice;
        $project = $this->installment->case();

        if ($invoice === null
            || $project === null
            || ! $project->portal_visible
            || (bool) StudioSettings::current()->portal_maintenance_enabled
            || ! app(PortalSettings::class)->paymentStatusEnabled($contact)) {
            return $body;
        }

        $pattern = '#'.preg_quote(self::paymentsUrl($project->public_id), '#').'(?![\w/-])#';

        return preg_match($pattern, $body) === 1
            ? preg_replace($pattern, app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Invoice, $invoice->public_id)->url, $body)
            : $body;
    }

    private static function paymentsUrl(string $project): string
    {
        return config('portal.url')."/projekte/{$project}/zahlungen";
    }

    /** @return array{subject: string, body: string} */
    public function draft(Contact $contact): array
    {
        $project = $this->installment->case();

        $amount = Number::currency($this->installment->remaining() / 100, in: 'EUR', locale: 'de');
        $dueOn = $this->installment->payableOn()->format('d.m.Y');
        $number = $this->installment->invoice?->number ?? '';
        $case = $project !== null ? app(DocumentMergeData::class)->forCase($project) : ['invoice' => []];
        $data = [
            ...$case,
            'contact' => CaseMergeData::contact($contact),
            // #414: der offene Rest, nicht der Ratenbetrag — eine angezahlte
            // Rate wird sonst über einen Betrag angemahnt, der schon kleiner ist.
            'reminder' => [
                'amount' => $amount,
                'dueOn' => $dueOn,
                'invoiceNumber' => $number,
            ],
            // The starter template and templates saved from it write the invoice paths.
            'invoice' => ['number' => $number, 'gross' => $amount, 'dueOn' => $dueOn] + ($case['invoice'] ?? []),
        ];

        $default = MailDefaults::resolve('payment_reminder', $data);
        $portalTail = $project !== null
            && $project->portal_visible
            && ! (bool) StudioSettings::current()->portal_maintenance_enabled
            && app(PortalSettings::class)->paymentStatusEnabled($contact)
            ? "\n\n".self::paymentsUrl($project->public_id)
            : '';

        [$greeting, $formal] = self::greeting($contact);
        $fallbackBody = $formal
            ? "{$greeting}\n\ndie Rate über {$amount} war am {$dueOn} fällig."
            : "{$greeting}\n\ndie Rate über {$amount} war am {$dueOn} fällig.";

        return [
            'subject' => $default['subject'] ?? ($project !== null ? "Offene Rate zu {$project->name}" : "Offene Rechnung {$number}"),
            'body' => ($default['message'] ?? $fallbackBody)
                .$portalTail,
        ];
    }

    /** @return array{subject: string, body: string} */
    public function secondDraft(Contact $contact): array
    {
        $project = $this->installment->case();
        $amount = Number::currency($this->installment->remaining() / 100, in: 'EUR', locale: 'de');
        $dueOn = $this->installment->payableOn()->format('d.m.Y');
        $number = $this->installment->invoice?->number ?? '';
        [$greeting, $formal] = self::greeting($contact);

        $ref = $number !== '' ? "Rechnung {$number}" : 'die offene Rate';
        $body = $formal
            ? "{$greeting}\n\nzu {$ref} sind noch {$amount} offen (fällig am {$dueOn}). Bitte gleichen Sie den offenen Betrag zeitnah aus."
            : "{$greeting}\n\nzu {$ref} sind noch {$amount} offen (fällig am {$dueOn}). Bitte überweise den offenen Betrag zeitnah.";

        if ($project !== null
            && $project->portal_visible
            && ! (bool) StudioSettings::current()->portal_maintenance_enabled
            && app(PortalSettings::class)->paymentStatusEnabled($contact)) {
            $body .= "\n\n".self::paymentsUrl($project->public_id);
        }

        return [
            'subject' => $number !== '' ? "Zweite Erinnerung zu Rechnung {$number}" : 'Zweite Zahlungserinnerung',
            'body' => $body,
        ];
    }

    /**
     * Re-renders a stored awaiting-approval draft when an attributed credit note
     * reduced the open amount after the draft was written.
     *
     * @return array{subject: string, body: string}
     */
    public function refreshStoredDraft(string $subject, string $body, Contact $contact, bool $isSecond = false): array
    {
        if ($this->installment->attributedCreditedAmount() === 0) {
            return ['subject' => $subject, 'body' => $body];
        }

        $expected = number_format($this->installment->remaining() / 100, 2, ',', '.');
        $pattern = '/(?<![\d.])'.preg_quote($expected, '/').'(?!\d)/';

        if (preg_match($pattern, $body) === 1) {
            return ['subject' => $subject, 'body' => $body];
        }

        return $isSecond ? $this->secondDraft($contact) : $this->draft($contact);
    }

    /** @return array{0: string, 1: bool} */
    private static function greeting(Contact $contact): array
    {
        $formal = StudioSettings::current()->clientAddress(1) === 'sie';
        $name = trim($contact->name);
        $firstName = $name === '' ? '' : explode(' ', $name, 2)[0];

        $greeting = match (true) {
            $formal && $name !== '' => "Guten Tag {$name},",
            $formal => 'Guten Tag,',
            $firstName !== '' => "Hallo {$firstName},",
            default => 'Hallo,',
        };

        return [$greeting, $formal];
    }
}
