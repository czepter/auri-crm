<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Concerns\HasOriginalFile;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Models\DocumentView;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Quotes\Enums\DiscountType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * #480. The document: number, date, recipient, PDF. What the client owes
 * lives on the installments it carries — one or more rates of a project's
 * plan, or for an invoice without a project a single installment outside any
 * plan whose amount is the sum of the items.
 *
 * The status is derived from those installments rather than stored, so a
 * payment booked on a rate can never leave the invoice saying otherwise.
 *
 * An invoice a previous system issued has imported_at set: its VAT is frozen
 * in tax_lines, its original file in the file columns, and nothing about it
 * is drawn from the number range or sent to anyone. None of those columns is
 * fillable; ImportInvoice and AttachOriginalFile write them.
 */
class Invoice extends Model
{
    use BelongsToTenant;
    use HasOriginalFile;
    use HasPublicId;

    protected $fillable = [
        'number', 'issued_at', 'intro', 'outro', 'contact_id', 'case_id', 'template_id', 'pdf_path',
        'sent_at', 'cancelled_at', 'cancellation_kind', 'cancellation_reason',
        'discount_type', 'discount_value', 'due_on', 'was_final', 'confirmed_deviation',
        'vat_mode', 'vat_rate', 'vat_note', 'prices_include_vat', 'zero_rate_note', 'service_on', 'offset_amount',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'immutable_datetime',
            'due_on' => 'immutable_date',
            'service_on' => 'immutable_date',
            'offset_amount' => 'integer',
            'prices_include_vat' => 'boolean',
            'sent_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'imported_at' => 'immutable_datetime',
            'tax_lines' => 'array',
            'cancellation_kind' => CancellationKind::class,
            'discount_type' => DiscountType::class,
            'was_final' => 'boolean',
            'confirmed_deviation' => 'integer',
            'vat_rate' => 'integer',
        ];
    }

    public function installments(): HasMany
    {
        return $this->hasMany(PaymentInstallment::class)->orderBy('sort_order')->orderBy('id')->chaperone('invoice');
    }

    public function views(): HasMany
    {
        return $this->hasMany(DocumentView::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class)->orderBy('id');
    }

    public function creditNoteDraft(): HasOne
    {
        return $this->hasOne(CreditNoteDraft::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class);
    }

    /** Pinned at issue, so editing the wording later cannot change a document a client holds. */
    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }

    public function isImported(): bool
    {
        return $this->imported_at !== null;
    }

    public function scopeOwn(Builder $query): void
    {
        $query->whereNull('imported_at');
    }

    public function scopeImported(Builder $query): void
    {
        $query->whereNotNull('imported_at');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function amount(): int
    {
        return (int) $this->installments->sum('amount');
    }

    public function paidAmount(): int
    {
        return (int) $this->installments->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount());
    }

    /** Effective paid sum across installments, including legacy Paid rows whose paid_amount stayed 0. */
    public function effectivePaidAmount(): int
    {
        return $this->paidAmount();
    }

    public function openAmount(): int
    {
        return $this->isCancelled() ? 0 : (int) $this->installments
            ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true))
            ->sum(fn (PaymentInstallment $row) => $row->remaining());
    }

    public function overdueAmount(): int
    {
        return $this->isCancelled() ? 0 : (int) $this->installments
            ->filter(fn (PaymentInstallment $row) => $row->isLate())
            ->sum(fn (PaymentInstallment $row) => $row->remaining());
    }

    public function creditedAmount(): int
    {
        return (int) $this->creditNotes->sum('amount');
    }

    public function refundedAmount(): int
    {
        $raw = (int) $this->creditNotes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());

        return min($this->effectivePaidAmount(), $raw);
    }

    /** Cash paid and not yet refunded, capped by remaining uncredited invoice gross. */
    public function refundableAmount(): int
    {
        if ($this->isCancelled()) {
            return 0;
        }

        return min(
            max(0, $this->amount() - $this->creditedAmount()),
            max(0, $this->paidAmount() - $this->refundedAmount()),
        );
    }

    public function isOrderCancelled(): bool
    {
        $this->loadMissing(['case.primaryShoot', 'installments.plan']);

        if ($this->case?->primaryShoot?->isCancelled()) {
            return true;
        }

        return $this->installments->contains(fn (PaymentInstallment $row) => $row->plan?->isSettled() === true);
    }

    /** Unpaid remainder across open partially-paid plan installments on this invoice. */
    public function openPartialPlanUnpaidAmount(): int
    {
        $this->loadMissing(['installments', 'creditNotes', 'items']);

        return (int) $this->installments
            ->filter(fn (PaymentInstallment $row) => $row->payment_plan_id !== null
                && ! $row->isCancelled()
                && $row->status === PaymentInstallmentStatus::Partial
                && $row->remaining() > 0)
            ->sum(fn (PaymentInstallment $row) => $row->remaining());
    }

    /** Unpaid remainder across open free-position installments (outside any payment plan) on this invoice. */
    public function openFreeUnpaidAmount(): int
    {
        $this->loadMissing(['installments', 'creditNotes', 'items']);

        return (int) $this->installments
            ->filter(fn (PaymentInstallment $row) => $row->payment_plan_id === null
                && ! $row->isCancelled()
                && $row->remaining() > 0)
            ->sum(fn (PaymentInstallment $row) => $row->remaining());
    }

    public function canIssueCreditNote(): bool
    {
        if ($this->isCancelled() || $this->paidAmount() <= 0) {
            return false;
        }

        if ($this->refundableAmount() > 0) {
            return true;
        }

        return $this->isOrderCancelled()
            && ($this->openPartialPlanUnpaidAmount() > 0 || $this->openFreeUnpaidAmount() > 0);
    }

    public function isPaid(): bool
    {
        $live = $this->installments->reject->isCancelled();

        return $live->isNotEmpty()
            && $live->every(fn (PaymentInstallment $row) => $row->status === PaymentInstallmentStatus::Paid || $row->isSettledByCredit());
    }

    /** The day the last money arrived; null unless paid in full with every date known. */
    public function settledOn(): ?CarbonInterface
    {
        $live = $this->installments->reject->isCancelled();

        return $this->isPaid()
            && $live->every(fn (PaymentInstallment $row) => $row->status === PaymentInstallmentStatus::Paid && $row->paid_on !== null)
            ? $live->max('paid_on')
            : null;
    }

    /** The earliest date still owed, or null once nothing is. */
    public function dueOn(): ?CarbonInterface
    {
        return $this->installments
            ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true) && ! $row->isCancelled() && $row->remaining() > 0)
            ->map(fn (PaymentInstallment $row) => $this->payableOn($row))
            ->min();
    }

    public function paidDueOn(): ?CarbonInterface
    {
        return $this->isPaid()
            ? $this->installments->reject->isCancelled()->map(fn (PaymentInstallment $row) => $this->payableOn($row))->max()
            : null;
    }

    /**
     * AURIC-341: a rate billed after its date is payable from due_on, never
     * before the invoice itself. An invoice without due_on predates the rule
     * and keeps its rates' dates.
     */
    public function payableOn(PaymentInstallment $row): ?CarbonInterface
    {
        return collect([$row->due_on, $this->due_on])->filter()->max();
    }

    /** cancelled | paid | partial | overdue | open */
    public function status(): string
    {
        return match (true) {
            $this->isCancelled() => 'cancelled',
            $this->isPaid() => 'paid',
            $this->installments->contains(fn (PaymentInstallment $row) => $row->isLate()) => 'overdue',
            $this->paidAmount() > 0 => 'partial',
            default => 'open',
        };
    }

    /** The plan the installments belong to — null for an invoice without a project. */
    public function plan(): ?PaymentPlan
    {
        return $this->installments->first()?->plan;
    }
}
