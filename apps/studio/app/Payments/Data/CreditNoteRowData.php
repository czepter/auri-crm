<?php

namespace App\Payments\Data;

use App\Models\StudioSettings;
use App\Payments\Models\CreditNote;
use App\Payments\Support\InvoiceMergeData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** #409: one Gutschrift as the API lists it. */
#[TypeScript]
class CreditNoteRowData extends Data
{
    public function __construct(
        public string $id,
        public string $number,
        public string $issuedOn,
        public int $amount,
        public int $refundAmount,
        public ?string $reason,
        public string $invoiceId,
        public string $invoiceNumber,
        public ?string $projectId,
        public ?string $projectName,
        public ?string $contact,
        public bool $hasDocument,
        public bool $imported,
        public ?string $fileName,
        public ?string $stripeRefundSkippedAt = null,
        public ?string $stripeRefundSkippedByName = null,
    ) {}

    public static function fromModel(CreditNote $note): self
    {
        $timezone = StudioSettings::current()->localTimezone();

        return new self(
            id: $note->public_id,
            number: $note->number,
            issuedOn: $note->issued_at->format('Y-m-d'),
            amount: (int) $note->amount,
            refundAmount: $note->effectiveRefundAmount(),
            reason: $note->reason,
            invoiceId: $note->invoice->public_id,
            invoiceNumber: $note->invoice->number,
            projectId: $note->invoice->case?->public_id,
            projectName: $note->invoice->case?->name,
            contact: InvoiceMergeData::storedRecipient($note->invoice)['name'] ?? $note->invoice->contact?->name,
            hasDocument: ! $note->isImported() || $note->pdf_path !== null || $note->hasFile(),
            imported: $note->isImported(),
            fileName: $note->file_name,
            stripeRefundSkippedAt: $note->stripe_refund_skipped_at?->setTimezone($timezone)->toIso8601String(),
            stripeRefundSkippedByName: $note->stripeRefundSkippedBy?->name,
        );
    }
}
