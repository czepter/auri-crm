<?php

namespace App\Payments\Notifications;

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\Contact;
use App\Crm\Support\CaseMergeData;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\MailDefaults;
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
        $project = $this->installment->plan->case;

        if ($invoice === null || ! $project->portal_visible || ! app(PortalSettings::class)->paymentStatusEnabled($contact)) {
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
        $project = $this->installment->plan->case;

        $amount = Number::currency($this->installment->remaining() / 100, in: 'EUR', locale: 'de');
        $dueOn = $this->installment->payableOn()->format('d.m.Y');
        $number = $this->installment->invoice?->number ?? '';
        $case = app(DocumentMergeData::class)->forCase($project);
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
            'invoice' => ['number' => $number, 'gross' => $amount, 'dueOn' => $dueOn] + $case['invoice'],
        ];

        $default = MailDefaults::resolve('payment_reminder', $data);

        return [
            'subject' => $default['subject'] ?? "Offene Rate zu {$project->name}",
            'body' => ($default['message'] ?? "Hallo,\n\nDie Rate über {$amount} war am {$dueOn} fällig.")
                // Where "Jetzt zahlen" lives with Stripe on, and the bank details without.
                ."\n\n".self::paymentsUrl($project->public_id),
        ];
    }
}
