<?php

namespace App\Crm\Screens;

use App\Automation\Actions\DraftCompetingInquiryDeclines;
use App\Crm\Actions\CheckDateAvailability;
use App\Crm\Data\DateConflictData;
use App\Crm\Models\ClientCase;
use App\Crm\Support\MailRecipient;
use App\Enums\ContractMode;
use App\Models\StudioSettings;
use App\Payments\Notifications\InvoiceSent;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Support\PaymentStageSplitter;
use App\Settings\Support\StudioReadiness;

class ReadBookingPreview
{
    public function __construct(
        private readonly CheckDateAvailability $availability,
        private readonly DraftCompetingInquiryDeclines $declines,
        private readonly StudioReadiness $readiness,
    ) {}

    /** @return array<string, mixed>|null */
    public function __invoke(ClientCase $case): ?array
    {
        if ($case->isBooked() || $case->isClosed()) {
            return null;
        }

        $quote = $case->quotes()
            ->own()
            ->where('status', QuoteStatus::Accepted)
            ->with(['items', 'paymentStages'])
            ->latest('accepted_at')
            ->latest('id')
            ->first();

        if ($quote === null) {
            return null;
        }

        $dates = $this->declines->bookedDatesOf($case);

        $bookedConflicts = collect($this->availability->forDates($dates, $case, auth('staff')->user()))
            ->flatten(1)
            ->filter(fn (DateConflictData $conflict) => $conflict->booked || $conflict->source !== 'shoot')
            ->values()
            ->map(fn (DateConflictData $conflict) => $conflict->toArray())
            ->all();

        $competitors = $this->declines->competitorsFor($case)
            ->map(function (ClientCase $competitor) use ($dates): array {
                $primary = $competitor->primaryContact();
                $hasEmail = ($primary !== null && $primary->dsgvo_erased_at === null && filled($primary->email))
                    || $competitor->clientContacts()
                        ->whereNull('contacts.dsgvo_erased_at')
                        ->whereNotNull('contacts.email')
                        ->get()
                        ->contains(fn ($contact) => filled($contact->email));
                $collidingDate = $this->declines->collidingDateFor($competitor, $dates)
                    ?? $competitor->primaryShoot?->date;

                return [
                    'id' => $competitor->public_id,
                    'name' => $competitor->name,
                    'date' => $collidingDate?->format('Y-m-d'),
                    'hasEmail' => $hasEmail,
                ];
            })
            ->values()
            ->all();

        $deposit = $this->depositPreview($quote, $case);
        $recipient = MailRecipient::primaryOf($case, InvoiceSent::class);
        $contractRequired = StudioSettings::current()->contractMode() === ContractMode::Always
            && ! $case->contracts()->whereHas('signature')->exists();

        return [
            'quoteId' => $quote->public_id,
            'quoteNumber' => $quote->number,
            'quoteGross' => $quote->gross(),
            'quoteOpenGross' => QuoteLines::openGross($quote),
            'acceptedAt' => $quote->accepted_at?->toIso8601String(),
            'primaryDate' => $case->primaryShoot?->date?->format('Y-m-d'),
            'alreadyBookedConflicts' => $bookedConflicts,
            'competingInquiries' => $competitors,
            'deposit' => $deposit,
            'confirmation' => [
                'selectable' => $recipient->blocker === null,
                'recipientName' => $recipient->contact?->name,
                'recipientEmail' => $recipient->contact?->email,
                'blocker' => $recipient->blocker,
            ],
            'contractRequired' => $contractRequired,
        ];
    }

    /** @return array<string, mixed> */
    private function depositPreview(Quote $quote, ClientCase $case): array
    {
        $gross = $quote->gross();
        $open = QuoteLines::openGross($quote);
        $alreadyBilled = $gross > 0 && $open <= 0;
        $missing = $this->readiness->missingForInvoice();

        if ($alreadyBilled) {
            return [
                'selectable' => false,
                'source' => 'none',
                'percentage' => null,
                'amount' => null,
                'restAmount' => null,
                'installments' => [],
                'alreadyBilled' => true,
                'missingInvoiceData' => $missing,
                'reason' => 'already_billed',
            ];
        }

        $primary = $case->primaryContact();
        $recipientReason = match (true) {
            $primary === null => 'no_primary_contact',
            $primary->isDsgvoErased() => 'recipient_erased',
            default => null,
        };

        if ($quote->paymentStages->isNotEmpty() && $open > 0) {
            $split = PaymentStageSplitter::split($open, $quote->paymentStages);
            $amount = $split[0]['amount'] ?? null;
            $rest = $amount !== null ? max(0, $open - $amount) : null;
            $installments = array_map(
                fn (array $row) => ['label' => $row['label'], 'amount' => $row['amount']],
                $split,
            );
            $reason = match (true) {
                $recipientReason !== null => $recipientReason,
                $missing !== [] => 'missing_invoice_data',
                ($amount ?? 0) <= 0 => 'no_deposit_rule',
                default => null,
            };

            return [
                'selectable' => $reason === null,
                'source' => 'stages',
                'percentage' => null,
                'amount' => $amount,
                'restAmount' => $rest,
                'installments' => $installments,
                'alreadyBilled' => false,
                'missingInvoiceData' => $missing,
                'reason' => $reason,
            ];
        }

        $studioBps = (int) StudioSettings::current()->deposit_percentage;

        if ($studioBps > 0 && $open > 0) {
            $amount = $studioBps >= 10_000
                ? $open
                : (int) round($open * $studioBps / 10_000);
            $rest = max(0, $open - $amount);
            $installments = $rest > 0
                ? [
                    ['label' => 'Anzahlung', 'amount' => $amount],
                    ['label' => 'Restbetrag', 'amount' => $rest],
                ]
                : [['label' => 'Anzahlung', 'amount' => $amount]];
            $reason = match (true) {
                $recipientReason !== null => $recipientReason,
                $missing !== [] => 'missing_invoice_data',
                $amount <= 0 => 'no_deposit_rule',
                default => null,
            };

            return [
                'selectable' => $reason === null,
                'source' => 'studio_percentage',
                'percentage' => $studioBps,
                'amount' => $amount,
                'restAmount' => $rest,
                'installments' => $installments,
                'alreadyBilled' => false,
                'missingInvoiceData' => $missing,
                'reason' => $reason,
            ];
        }

        return [
            'selectable' => false,
            'source' => 'none',
            'percentage' => null,
            'amount' => null,
            'restAmount' => null,
            'installments' => [],
            'alreadyBilled' => false,
            'missingInvoiceData' => $missing,
            'reason' => 'no_deposit_rule',
        ];
    }
}
