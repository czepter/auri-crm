<?php

namespace App\Payments\Models;

use App\Automation\Models\AutomationRun;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Models\StudioSettings;
use App\Payments\Enums\OverdueReason;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\Payments\PaymentInstallmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * One due amount on a PaymentPlan, in minor units — never a float, the same
 * convention App\Quotes\Models\QuoteItem::$unit_price established. No title:
 * mockup 04-auftrag's "Anzahlung" / "2. Rate" / "Restbetrag" labels are
 * derived from position (App\Payments\Data\PaymentPlanData::fromModel())
 * rather than stored, because sort_order already names the same fact a title
 * column would only duplicate.
 */
class PaymentInstallment extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasPublicId;

    protected $fillable = [
        'payment_plan_id', 'amount', 'due_on', 'status', 'sort_order', 'title', 'note',
        'settled_via', 'paid_on', 'payment_reference', 'paid_amount', 'overdue_notified_at',
        'overdue_reason', 'overdue_reminders_sent', 'client_reminders_sent',
        'first_reminder_sent_at', 'second_reminder_sent_at', 'last_reminded_at',
        'reminder_automation_paused_at', 'reminder_escalated_at',
        'before_due_reminder_sent_at',
        'stripe_checkout_session_id',
        'invoice_id', 'cancelled_at', 'awaits_invoice', 'quote_id',
    ];

    /** payableOn() as an SQL expression. */
    private const PAYABLE_ON = 'greatest(payment_installments.due_on, coalesce((select invoices.due_on from invoices where invoices.id = payment_installments.invoice_id), payment_installments.due_on))';

    protected $attributes = ['status' => PaymentInstallmentStatus::Scheduled, 'sort_order' => 0, 'paid_amount' => 0];

    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'status' => PaymentInstallmentStatus::class,
            'settled_via' => SettledVia::class,
            'paid_on' => 'date',
            'overdue_notified_at' => 'immutable_datetime',
            'first_reminder_sent_at' => 'immutable_datetime',
            'second_reminder_sent_at' => 'immutable_datetime',
            'last_reminded_at' => 'immutable_datetime',
            'reminder_automation_paused_at' => 'immutable_datetime',
            'reminder_escalated_at' => 'immutable_datetime',
            'before_due_reminder_sent_at' => 'immutable_datetime',
            'overdue_reason' => OverdueReason::class,
            'cancelled_at' => 'immutable_datetime',
            'awaits_invoice' => 'boolean',
        ];
    }

    /**
     * GoBD Rz. 58/107: the issued document's amount and description are fixed.
     * Here rather than in the writing actions, so a path that grows later
     * inherits the refusal — the due date stays negotiable and is audited.
     */
    protected static function booted(): void
    {
        static::updating(function (self $installment) {
            if ($installment->getOriginal('invoice_id') === null) {
                return;
            }

            abort_if(
                $installment->isDirty(['amount', 'title']),
                422,
                'An issued invoice keeps its amount and description.',
            );
        });

        static::updated(function (self $installment) {
            if (! $installment->isInvoiced() || ! $installment->wasChanged('due_on')) {
                return;
            }

            AuditLogger::record(
                event: 'payments.installment.due_on_changed',
                actor: auth('staff')->user(),
                context: [
                    'from' => $installment->getOriginal('due_on')?->format('Y-m-d'),
                    'to' => $installment->due_on->format('Y-m-d'),
                ],
                subject: $installment->public_id,
                projectId: $installment->case()?->id,
            );
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PaymentPlan::class, 'payment_plan_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /** #480: the document this rate is billed on, if it has been. */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function stripeCheckoutSessions(): HasMany
    {
        return $this->hasMany(StripeCheckoutSession::class);
    }

    public function stripeCheckoutSettlements(): HasMany
    {
        return $this->hasMany(StripeCheckoutSettlement::class);
    }

    public function ownsCheckoutSession(string $sessionId): bool
    {
        return $this->stripe_checkout_session_id === $sessionId
            || $this->stripeCheckoutSessions()->where('session_id', $sessionId)->exists();
    }

    public static function findByCheckoutSession(string $sessionId): ?self
    {
        return StripeCheckoutSession::query()
            ->where('session_id', $sessionId)
            ->with('installment')
            ->first()?->installment
            ?? self::query()->where('stripe_checkout_session_id', $sessionId)->first();
    }

    public function isStripeCheckoutSettled(): bool
    {
        return $this->relationLoaded('stripeCheckoutSettlements')
            ? $this->stripeCheckoutSettlements->contains(fn (StripeCheckoutSettlement $settlement) => $settlement->applied)
            : $this->stripeCheckoutSettlements()->where('applied', true)->exists();
    }

    /** The plan's project, or the invoice's for a rate outside any plan. */
    public function case(): ?ClientCase
    {
        return $this->plan?->case ?? $this->invoice?->case;
    }

    /**
     * T-22: still owed and past its date. `invoiced` counts too — an issued,
     * unpaid invoice is where arrears actually start mattering — and the flag
     * is what says the scan has already seen it.
     */
    public function scopeOverdue(Builder $query): void
    {
        $query->late()
            ->whereNotNull('overdue_notified_at')
            ->onLivePlan();
    }

    /** A replacement rate from a Korrektur is not late until it has an invoice again. */
    public function scopeNotAwaitingInvoice(Builder $query): void
    {
        $query->where(fn (Builder $rate) => $rate->where('awaits_invoice', false)->orWhereNotNull('invoice_id'));
    }

    /** Not a rate of an imported invoice: nothing outward-facing reads those. */
    public function scopeOwn(Builder $query): void
    {
        $query->where(fn (Builder $rate) => $rate->whereNull('invoice_id')
            ->orWhereDoesntHave('invoice', fn (Builder $invoice) => $invoice->whereNotNull('imported_at')));
    }

    /**
     * #418: not on a plan that has been settled. Here rather than in each
     * caller, so the overdue scan and both reminder ladders inherit it from
     * the one place that knows the condition.
     */
    public function scopeOnLivePlan(Builder $query): void
    {
        $query->whereHas('plan', fn (Builder $plan) => $plan->whereNull('settled_at'));
    }

    /** #414: what is still owed — what a reminder names and what Stripe charges. */
    public function remaining(): int
    {
        return $this->status === PaymentInstallmentStatus::Paid
            ? 0
            : max(0, (int) $this->amount - (int) $this->paid_amount);
    }

    public function attributedCreditedAmount(): int
    {
        return InvoiceFigures::attributedCreditForInstallment($this);
    }

    /** Open amount still owed after unambiguously attributable credit notes. */
    public function openAmountAfterCredits(): int
    {
        if ($this->status === PaymentInstallmentStatus::Paid || $this->isCancelled()) {
            return 0;
        }

        return max(0, $this->remaining() - $this->attributedCreditedAmount());
    }

    /** Calendar date "today" in the studio's configured timezone, on the same midnight basis as date columns. */
    public static function studioToday(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(StudioSettings::current()->localTimezone())->toDateString());
    }

    /** The one rule for "überfällig" in admin and portal: still owed, payable before today. */
    public function isLate(): bool
    {
        return in_array($this->status, PaymentInstallmentStatus::open(), true)
            && ! ($this->awaits_invoice && $this->invoice_id === null)
            && $this->openAmountAfterCredits() > 0
            && $this->payableOn()->lt(self::studioToday())
            && ! $this->isCoveredByFreeInvoices();
    }

    /** isLate() in SQL. */
    public function scopeLate(Builder $query): void
    {
        $query->whereIn('status', PaymentInstallmentStatus::open())
            ->notAwaitingInvoice()
            ->payable('<', self::studioToday()->toDateString())
            ->where(fn (Builder $rate) => $rate->whereNotNull('invoice_id')->orWhere(fn (Builder $open) => $open->notInvoiced()->notCoveredByFreeInvoices()));
    }

    /** AURIC-341: the day the client has to have paid by; the rate's own date until it is billed. */
    public function payableOn(): CarbonInterface
    {
        return $this->invoice?->payableOn($this) ?? $this->due_on;
    }

    /** payableOn() compared in SQL. */
    public function scopePayable(Builder $query, string $operator, string $date): void
    {
        $query->whereRaw(self::PAYABLE_ON." {$operator} ?", [$date]);
    }

    public function scopeOrderByPayable(Builder $query): void
    {
        $query->orderByRaw(self::PAYABLE_ON);
    }

    public function isInvoiced(): bool
    {
        return $this->invoice_id !== null;
    }

    /** isInvoiced() in SQL. */
    public function scopeInvoiced(Builder $query): void
    {
        $query->whereNotNull('invoice_id');
    }

    public function scopeNotInvoiced(Builder $query): void
    {
        $query->whereNull('invoice_id');
    }

    /** Uninvoiced plan rate whose assigned quote is already fully billed via standing free invoices. */
    public function isCoveredByFreeInvoices(): bool
    {
        if ($this->isInvoiced() || $this->payment_plan_id === null) {
            return false;
        }

        $quote = $this->assignedQuote();

        return $quote !== null
            && $quote->gross() > 0
            && QuoteLines::freeInvoiceBilling($quote)->isNotEmpty()
            && QuoteLines::openGross($quote) <= 1;
    }

    /**
     * AURIC-326: its date has come and the studio has not billed it yet, a
     * replacement rate from a Korrektur included. From the due date itself,
     * not the day after: that is when the invoice should have gone out.
     */
    public function lacksInvoice(): bool
    {
        return in_array($this->status, PaymentInstallmentStatus::open(), true)
            && ! $this->isInvoiced()
            && ! $this->due_on->gt(self::studioToday())
            && ! $this->isCoveredByFreeInvoices();
    }

    /** lacksInvoice() in SQL. */
    public function scopeLacksInvoice(Builder $query): void
    {
        $query->whereIn('status', PaymentInstallmentStatus::open())
            ->notInvoiced()
            ->whereDate('due_on', '<=', self::studioToday()->toDateString());

        $query->notCoveredByFreeInvoices();
    }

    /** isCoveredByFreeInvoices() in SQL, for rates without an invoice. */
    public function scopeNotCoveredByFreeInvoices(Builder $query): void
    {
        $covered = QuoteLines::coveredByFreeInvoices();

        if ($covered['quoteIds'] !== []) {
            $query->where(fn (Builder $rate) => $rate
                ->whereNull('quote_id')
                ->orWhereNotIn('quote_id', $covered['quoteIds']));
        }

        if ($covered['soleCaseIds'] !== []) {
            $query->where(fn (Builder $rate) => $rate
                ->whereNotNull('quote_id')
                ->orWhereDoesntHave('plan', fn (Builder $plan) => $plan->whereIn('case_id', $covered['soleCaseIds'])));
        }
    }

    /** One definition of "Rechnung fehlt" for the overview and the project. */
    public function scopeMissingInvoice(Builder $query): void
    {
        $query->lacksInvoice()->onLivePlan();
    }

    /** What the studio is told about: late, or due without an invoice. */
    public function scopeLateOrLacksInvoice(Builder $query): void
    {
        $query->where(fn (Builder $rate) => $rate->late()->orWhere(fn (Builder $rate) => $rate->lacksInvoice()));
    }

    /**
     * AURIC-326: the day the client owes it from, which anything written to
     * the client counts from. Since AURIC-341 payableOn() is never before the
     * invoice; the issue date still holds for invoices issued earlier, so a
     * late one is not followed by every reminder the missing one would have
     * had. Null without an invoice.
     */
    public function owedFrom(): ?CarbonImmutable
    {
        if (! $this->isInvoiced()) {
            return null;
        }

        $issued = $this->invoice->issued_at->setTimezone(StudioSettings::current()->localTimezone())->toDateString();

        return CarbonImmutable::parse(max($this->payableOn()->toDateString(), $issued));
    }

    /**
     * AURIC-94: planned | open | overdue | paid | cancelled, as the client
     * reads it. Money is owed once the studio has issued the invoice, not at
     * booking and not on sending. invoice_id is only ever set by IssueInvoice
     * (drafts live in InvoiceDraft), and CancelInvoice cancels every rate
     * with its invoice. The studio's own figures keep reading status.
     */
    public function portalState(): string
    {
        return match (true) {
            $this->isCancelled() => 'cancelled',
            $this->status === PaymentInstallmentStatus::Paid => 'paid',
            ! $this->isInvoiced() => 'planned',
            $this->openAmountAfterCredits() === 0 => 'paid',
            $this->isLate() => 'overdue',
            default => 'open',
        };
    }

    /** What the portal counts as owed: the rest of a rate on an issued invoice. */
    public function isOwedInPortal(): bool
    {
        return in_array($this->portalState(), ['open', 'overdue'], true);
    }

    /** Ticked in the plan without the day the money arrived. */
    public function isUndatedTick(): bool
    {
        return $this->status === PaymentInstallmentStatus::Paid && $this->settled_via === null && $this->paid_on === null;
    }

    /** Ticked in the plan without a stored paid_amount. */
    public function isAmountlessTick(): bool
    {
        return $this->status === PaymentInstallmentStatus::Paid && $this->settled_via === null && (int) $this->paid_amount === 0 && (int) $this->amount > 0;
    }

    public function isIncompleteTick(): bool
    {
        return $this->isUndatedTick() || $this->isAmountlessTick();
    }

    /** Plan-ticked paid rate (dated or undated): its payment date can be set or corrected. */
    public function isEditableTick(): bool
    {
        return ! $this->isCancelled()
            && $this->status === PaymentInstallmentStatus::Paid
            && $this->settled_via === null;
    }

    /** Paid amount for plan sums, counting legacy paid ticks whose paid_amount was never written. */
    public function effectivePaidAmount(): int
    {
        return $this->status === PaymentInstallmentStatus::Paid && (int) $this->paid_amount === 0
            ? (int) $this->amount
            : (int) $this->paid_amount;
    }

    public function hasRecordedPayment(): bool
    {
        return $this->paid_amount > 0 || $this->settled_via !== null || $this->paid_on !== null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isReminderAutomationPaused(): bool
    {
        return $this->reminder_automation_paused_at !== null;
    }

    public static function secondReminderDraftKey(int $installmentId): string
    {
        return hash('sha256', "payment-reminder-second|{$installmentId}");
    }

    public function hasPendingSecondReminderDraft(): bool
    {
        return AutomationRun::query()
            ->where('idempotency_key', self::secondReminderDraftKey($this->id))
            ->where('status', 'awaiting_approval')
            ->exists();
    }

    public function hasDiscardedSecondReminderDraft(): bool
    {
        return AutomationRun::query()
            ->where('idempotency_key', self::secondReminderDraftKey($this->id))
            ->where('status', 'skipped')
            ->exists();
    }

    public function nextSecondReminderDate(?string $timezone = null): ?CarbonImmutable
    {
        if ($this->first_reminder_sent_at === null
            || $this->second_reminder_sent_at !== null
            || $this->reminder_escalated_at !== null
            || $this->reminder_automation_paused_at !== null
            || $this->isCancelled()
            || ! in_array($this->status, PaymentInstallmentStatus::open(), true)
            || $this->openAmountAfterCredits() <= 0
            || $this->hasDiscardedSecondReminderDraft()) {
            return null;
        }

        $tz = $timezone ?? StudioSettings::current()->localTimezone();

        return $this->first_reminder_sent_at->setTimezone($tz)->startOfDay()->addDays(7);
    }

    public function nextEscalationDate(?string $timezone = null): ?CarbonImmutable
    {
        if ($this->first_reminder_sent_at === null
            || $this->reminder_escalated_at !== null
            || $this->reminder_automation_paused_at !== null
            || $this->isCancelled()
            || ! in_array($this->status, PaymentInstallmentStatus::open(), true)
            || $this->openAmountAfterCredits() <= 0) {
            return null;
        }

        $tz = $timezone ?? StudioSettings::current()->localTimezone();

        if ($this->second_reminder_sent_at !== null) {
            return $this->second_reminder_sent_at->setTimezone($tz)->startOfDay()->addDays(7);
        }

        return $this->first_reminder_sent_at->setTimezone($tz)->startOfDay()->addDays(14);
    }

    /**
     * #411: the Endrechnung — the last live installment of its quote's group by
     * sort_order. § 14 Abs. 5 S. 2 UStG binds this one and no other: it shows
     * the whole supply and deducts the Teilentgelte already taken. A group with
     * one installment is an Endrechnung with nothing to deduct. A cancelled
     * row is not in the running for it, the same way it is out of every other
     * sum on the plan.
     */
    public function isFinal(): bool
    {
        if ($this->plan === null) {
            return false;
        }

        if (! $this->isInvoiced() && ($this->hasUnclearQuote() || $this->hasBlockingUnclearSiblings())) {
            return false;
        }

        return $this->groupRows()->last()?->is($this) ?? false;
    }

    public function hasActiveUnclearInvoice(): bool
    {
        if ($this->quote_id !== null || ! $this->isInvoiced()) {
            return false;
        }

        $invoice = $this->invoice;

        if ($invoice === null || $invoice->isCancelled()) {
            return false;
        }

        $invoice->loadMissing(['creditNotes', 'installments']);

        return $invoice->creditedAmount() < $invoice->amount();
    }

    public function hasBlockingUnclearInvoicedSiblings(): bool
    {
        return $this->hasBlockingUnclearSiblings(fn (self $row) => $row->hasActiveUnclearInvoice());
    }

    /** @param  ?callable(self): bool  $matcher */
    public function hasBlockingUnclearSiblings(?callable $matcher = null): bool
    {
        if ($this->plan === null || $this->hasUnclearQuote()) {
            return false;
        }

        if (! ($this->acceptedQuotes()?->count() > 1)) {
            return false;
        }

        $matcher ??= fn (self $row) => $row->quote_id === null && (! $row->isInvoiced() || $row->hasActiveUnclearInvoice());

        if (! $this->live()->contains($matcher)) {
            return false;
        }

        $group = $this->groupRows();

        if (! ($group->last()?->is($this) ?? false)) {
            return false;
        }

        $quote = $this->assignedQuote();

        if ($quote === null) {
            return true;
        }

        $freeBilled = (int) QuoteLines::freeInvoiceBilling($quote)->sum('billed');

        // Planned rate amounts (not post-hoc credit notes) determine whether another open rate is still needed.
        return ((int) $group->sum('amount') + $freeBilled) < $quote->gross() - 1;
    }

    /**
     * The quote this rate belongs to; without quote_id the project's only
     * accepted one. Null when several could be meant.
     */
    public function assignedQuote(): ?Quote
    {
        if ($this->quote_id !== null) {
            return $this->quote;
        }

        $accepted = $this->acceptedQuotes()?->limit(2)->get();

        return $accepted?->count() === 1 ? $accepted->first() : null;
    }

    public function hasUnclearQuote(): bool
    {
        return $this->quote_id === null && $this->acceptedQuotes()?->count() > 1;
    }

    /** AURIC-79: drops „zu Angebot …“ from a rate's line while its quote is unclear. */
    public function withoutUnclearQuote(string $line): string
    {
        if (! $this->hasUnclearQuote()) {
            return $line;
        }

        $numbers = $this->plan->case->quotes()->own()->pluck('number')->filter()
            ->map(fn (string $number) => preg_quote($number, '/'))->implode('|');

        return preg_replace("/, zu Angebot (?:{$numbers})(?=[,;]|$)/u", '', $line);
    }

    public function quoteGroupKey(): string|int
    {
        return $this->quote_id ?? $this->assignedQuote()?->id ?? 'unclear';
    }

    /**
     * The live rates of the plan that bill the same quote, in plan order.
     *
     * @return Collection<int, self>
     */
    public function groupRows(): Collection
    {
        $sole = $this->acceptedQuotes()?->limit(2)->pluck('id');
        $sole = $sole?->count() === 1 ? $sole->first() : null;
        $quoteId = $this->quote_id ?? $sole;

        return $this->live()->filter(fn (self $row) => ($row->quote_id ?? $sole) === $quoteId)->values();
    }

    /**
     * The quote the rate is taxed and listed from. An unclear rate keeps the
     * latest accepted one.
     */
    public function acceptedQuote(): ?Quote
    {
        return $this->quote?->status === QuoteStatus::Accepted
            ? $this->quote
            : $this->acceptedQuotes()?->latest('accepted_at')->first();
    }

    private function acceptedQuotes(): ?HasMany
    {
        return $this->plan?->case?->quotes()->own()->where('status', QuoteStatus::Accepted);
    }

    /** @return Collection<int, self> */
    private function live(): Collection
    {
        return $this->plan->installments
            ->reject(fn (self $candidate) => $candidate->isCancelled())
            ->sortBy('sort_order')
            ->values();
    }

    protected static function newFactory(): Factory
    {
        return PaymentInstallmentFactory::new();
    }
}
