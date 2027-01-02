<?php

namespace App\Payments\Data;

use App\Documents\Data\DocumentViewData;
use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentThankYouMail;
use App\Payments\Support\InvoiceMailRecipient;
use App\Payments\Support\InvoicePaymentRule;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\Optional;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** #480: one invoice as a line on /rechnungen. */
#[TypeScript]
class InvoiceRowData extends Data
{
    /**
     * @param  list<array{id: string, remaining: int}>  $openInstallments
     * @param  list<DocumentViewData>  $views
     * @param  list<array{id: string, number: string, amount: int, refundAmount: int, issuedOn: string, reason: ?string, hasDocument: bool, imported: bool, fileName: ?string, stripeRefundSkippedAt: ?string, stripeRefundSkippedByName: ?string}>  $creditNotes
     */
    public function __construct(
        public string $id,
        public string $number,
        public string $issuedOn,
        public ?string $projectId,
        public ?string $projectName,
        public ?string $contact,
        public int $amount,
        public int $paidAmount,
        public int $openAmount,
        public int $overdueAmount,
        public int $credited,
        public ?string $dueOn,
        public string $status,
        public string $statusLabel,
        public ?int $overdueDays,
        public ?string $settledOn,
        public ?string $cancelledOn,
        public ?string $sentOn,
        public ?string $viewedOn,
        public array $views,
        public bool $hasDocument,
        public bool $imported,
        public ?string $fileName,
        public array $openInstallments,
        public array $creditNotes,
        public bool $hasUndatedTick = false,
        public bool $hasPaidInstallment = false,
        public ?string $firstReminderSentAt = null,
        public ?string $secondReminderSentAt = null,
        public ?string $lastRemindedAt = null,
        public ?string $reminderPausedAt = null,
        public ?string $reminderEscalatedAt = null,
        public ?string $nextReminderOn = null,
        public ?string $escalateOn = null,
        public ?string $reminderInstallmentId = null,
        public bool $hasPendingStripePayment = false,
        public ?string $mailRecipientName = null,
        public ?string $mailRecipientEmail = null,
        public ?string $mailBlocker = null,
        public bool $legacyReminded = false,
        public ?string $automationInstallmentId = null,
        public ?string $automationPausedAt = null,
        public bool $secondReminderDraftPending = false,
        public int $refunded = 0,
        public int $refundable = 0,
        #[Optional]
        public bool $canIssueCreditNote = false,
        #[Optional]
        public ?string $finalInvoiceNumber = null,
        #[Optional]
        public ?string $paidDueOn = null,
    ) {}

    /** The standing Schlussrechnung that counts on this invoice; the storno asks first. */
    private static function finalInvoiceNumber(Invoice $invoice): ?string
    {
        if ($invoice->isCancelled() || $invoice->paidAmount() > 0) {
            return null;
        }

        return $invoice->installments
            ->whereNotNull('payment_plan_id')
            ->flatMap(fn (PaymentInstallment $row) => $row->groupRows())
            ->first(fn (PaymentInstallment $row) => $row->isInvoiced() && $row->invoice_id !== $invoice->id
                && $row->isFinal() && ! $row->invoice->isCancelled())
            ?->invoice->number;
    }

    /** Days since the earliest rate that is late; null while nothing is. */
    private static function overdueDays(Invoice $invoice): ?int
    {
        $due = $invoice->installments->filter->isLate()->map->payableOn()->min();

        return $due === null ? null : (int) abs($due->diffInDays(PaymentInstallment::studioToday()));
    }

    /** @param  array<int, CarbonImmutable>  $legacySent */
    public static function fromModel(Invoice $invoice, array $legacySent = []): self
    {
        $timezone = StudioSettings::current()->localTimezone();

        $openRates = $invoice->isCancelled()
            ? collect()
            : $invoice->installments
                ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true) && ! $row->isCancelled() && $row->remaining() > 0)
                ->sortBy(fn (PaymentInstallment $row) => [$row->payableOn()->format('Y-m-d'), $row->sort_order, $row->id])
                ->values();

        $isReminded = fn (PaymentInstallment $row): bool => $row->first_reminder_sent_at !== null
            || $row->last_reminded_at !== null
            || isset($legacySent[$row->id]);

        $reminderRate = $openRates->first(fn (PaymentInstallment $row) => $row->isLate() && ! $isReminded($row))
            ?? $openRates->first($isReminded)
            ?? $openRates->first()
            ?? $invoice->installments->first($isReminded);

        $automationRate = $openRates->first(
            fn (PaymentInstallment $row) => $row->first_reminder_sent_at !== null && $row->reminder_escalated_at === null,
        );

        $legacyAt = $reminderRate !== null ? ($legacySent[$reminderRate->id] ?? null) : null;
        $lastReminded = $reminderRate?->last_reminded_at ?? $legacyAt;
        $legacyReminded = $reminderRate !== null
            && $reminderRate->first_reminder_sent_at === null
            && ($reminderRate->last_reminded_at !== null || $legacyAt !== null);

        $hasPendingStripe = ! $invoice->isCancelled()
            && $openRates->contains(fn (PaymentInstallment $row) => InvoicePaymentRule::hasPendingStripePayment($row));

        $recipient = $invoice->isImported()
            ? null
            : InvoiceMailRecipient::for($invoice, PaymentThankYouMail::class);

        return new self(
            id: $invoice->public_id,
            number: $invoice->number,
            issuedOn: $invoice->issued_at->setTimezone($timezone)->format('Y-m-d'),
            projectId: $invoice->case?->public_id,
            projectName: $invoice->case?->name,
            contact: $invoice->contact?->name,
            amount: $invoice->amount(),
            paidAmount: $invoice->paidAmount(),
            openAmount: $invoice->openAmount(),
            overdueAmount: $invoice->overdueAmount(),
            credited: $invoice->creditedAmount(),
            dueOn: $invoice->dueOn()?->format('Y-m-d'),
            status: $invoice->status(),
            statusLabel: __("payments.invoiceStatus.{$invoice->status()}"),
            overdueDays: self::overdueDays($invoice),
            settledOn: $invoice->settledOn()?->format('Y-m-d'),
            paidDueOn: $invoice->paidDueOn()?->format('Y-m-d'),
            cancelledOn: $invoice->cancelled_at?->setTimezone($timezone)->format('Y-m-d'),
            sentOn: $invoice->sent_at?->setTimezone($timezone)->format('Y-m-d'),
            viewedOn: $invoice->views->where('counts', true)->min('viewed_at')?->setTimezone($timezone)->format('Y-m-d'),
            views: $invoice->views->sortByDesc('viewed_at')->map(DocumentViewData::fromModel(...))->values()->all(),
            hasDocument: $invoice->pdf_path !== null || $invoice->hasFile(),
            imported: $invoice->isImported(),
            fileName: $invoice->file_name,
            openInstallments: $invoice->isCancelled() ? [] : $invoice->installments
                ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true) && ! $row->isCancelled() && $row->remaining() > 0 && InvoicePaymentRule::allowsManualPayment($row))
                ->map(fn (PaymentInstallment $row) => ['id' => $row->public_id, 'remaining' => $row->remaining()])
                ->values()
                ->all(),
            creditNotes: $invoice->creditNotes->map(fn (CreditNote $note) => [
                'id' => $note->public_id,
                'number' => $note->number,
                'amount' => (int) $note->amount,
                'refundAmount' => $note->effectiveRefundAmount(),
                'issuedOn' => $note->issued_at->setTimezone($timezone)->format('Y-m-d'),
                'reason' => $note->reason,
                'hasDocument' => ! $note->isImported() || $note->pdf_path !== null || $note->hasFile(),
                'imported' => $note->isImported(),
                'fileName' => $note->file_name,
                'stripeRefundSkippedAt' => $note->stripe_refund_skipped_at?->setTimezone($timezone)->toIso8601String(),
                'stripeRefundSkippedByName' => $note->stripeRefundSkippedBy?->name,
            ])->all(),
            hasUndatedTick: $invoice->installments->contains->isUndatedTick(),
            hasPaidInstallment: $invoice->installments->contains(fn (PaymentInstallment $row) => $row->status === PaymentInstallmentStatus::Paid),
            firstReminderSentAt: $reminderRate?->first_reminder_sent_at?->setTimezone($timezone)->toIso8601String(),
            secondReminderSentAt: $reminderRate?->second_reminder_sent_at?->setTimezone($timezone)->toIso8601String(),
            lastRemindedAt: $lastReminded?->setTimezone($timezone)->toIso8601String(),
            reminderPausedAt: $reminderRate?->reminder_automation_paused_at?->setTimezone($timezone)->toIso8601String(),
            reminderEscalatedAt: $reminderRate?->reminder_escalated_at?->setTimezone($timezone)->toIso8601String(),
            nextReminderOn: $reminderRate?->nextSecondReminderDate($timezone)?->toDateString(),
            escalateOn: $reminderRate?->nextEscalationDate($timezone)?->toDateString(),
            reminderInstallmentId: $reminderRate?->public_id,
            hasPendingStripePayment: $hasPendingStripe,
            mailRecipientName: $recipient?->contact?->name,
            mailRecipientEmail: $recipient?->blocker === null ? $recipient?->contact?->email : null,
            mailBlocker: $recipient?->blocker,
            legacyReminded: $legacyReminded,
            automationInstallmentId: $automationRate?->public_id,
            automationPausedAt: $automationRate?->reminder_automation_paused_at?->setTimezone($timezone)->toIso8601String(),
            secondReminderDraftPending: $reminderRate?->hasPendingSecondReminderDraft() ?? false,
            refunded: $invoice->refundedAmount(),
            refundable: $invoice->refundableAmount(),
            canIssueCreditNote: $invoice->canIssueCreditNote(),
            finalInvoiceNumber: self::finalInvoiceNumber($invoice),
        );
    }
}
