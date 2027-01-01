<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Models\User;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\PaymentSettings;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\CardException;
use Stripe\Exception\ExceptionInterface;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\StripeClient;
use Throwable;

/**
 * #409. The document for money that already arrived: its own sequence, a
 * reference to the invoice it corrects (§ 31 Abs. 5 UStDV), the same tax
 * rate as the supply it reverses.
 *
 * Stripe refunds run OUTSIDE the DB transaction against a durable
 * CreditNoteRefundAttempt committed first, so a crash or DB failure after
 * Stripe accepted a refund never triggers a second refund on retry (even >24 h
 * later after Stripe's idempotency window expires).
 */
class IssueCreditNote
{
    private const ADVISORY_LOCK_NAMESPACE = 718294;

    public function __construct(
        private readonly AllocateDocumentNumber $allocate,
    ) {}

    /**
     * @param  list<int>|null  $itemIds
     * @param  list<array{rate: int, net: int, vat: int}>|null  $plannedTaxLines
     */
    public function __invoke(
        Invoice $invoice,
        ?int $amount,
        string $reason,
        ?User $actor = null,
        ?string $issuedOn = null,
        ?string $intro = null,
        ?string $outro = null,
        ?string $idempotencyKey = null,
        ?string $settlementKey = null,
        ?PaymentInstallment $refundInstallment = null,
        bool $skipStripeRefund = false,
        ?array $itemIds = null,
        ?array $plannedTaxLines = null,
        ?int $refundAmount = null,
    ): CreditNote {
        if ($invoice->isCancelled() || $invoice->paidAmount() === 0) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteNotPaid')]);
        }

        $normalizedItemIds = null;

        if ($itemIds !== null) {
            $normalizedItemIds = self::validateAndNormalizeItemIds($invoice, $itemIds);
        }

        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::CreditNote)
            ->orderBy('id')
            ->first();

        $requestToken = filled($idempotencyKey) ? trim($idempotencyKey) : (string) Str::uuid();

        // Session advisory lock serializes parallel clicks per invoice and is
        // released automatically by PostgreSQL if a worker dies mid-Stripe.
        DB::selectOne('select pg_advisory_lock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $invoice->id]);

        try {
            // Always detect idempotent replays BEFORE any live amount/cap validation so
            // repeated UI/REST/MCP calls (>24h too) succeed even once openFreeUnpaid is 0.
            if ($settlementKey !== null) {
                $existingBySettlement = CreditNote::query()->where('settlement_key', $settlementKey)->first();

                if ($existingBySettlement !== null) {
                    return $existingBySettlement;
                }
            }

            $existingByToken = filled($idempotencyKey)
                ? CreditNoteRefundAttempt::query()->where('request_token', $requestToken)->first()
                : null;

            if ($existingByToken !== null) {
                if ($existingByToken->status === 'completed') {
                    $matchesInvoice = $existingByToken->invoice_id === $invoice->id;
                    $matchesInstallment = $existingByToken->refund_installment_id === $refundInstallment?->id;
                    $matchesItems = self::sameItemSelection($existingByToken->credited_item_ids, $normalizedItemIds);

                    if ($amount !== null) {
                        $matchesAmounts = (int) $existingByToken->amount === $amount
                            && self::matchesAttemptRefund($existingByToken, $amount, $refundAmount);
                    } elseif ($refundAmount !== null) {
                        $matchesAmounts = $existingByToken->effectiveRefundAmount() === $refundAmount;
                    } elseif ($normalizedItemIds !== null) {
                        $derivedGross = InvoiceFigures::forItems($invoice, $normalizedItemIds)->gross;
                        $matchesAmounts = (int) $existingByToken->amount === $derivedGross
                            && $existingByToken->effectiveRefundAmount() === $derivedGross;
                    } else {
                        $matchesAmounts = false;
                    }

                    if (! ($matchesInvoice && $matchesInstallment && $matchesItems && $matchesAmounts)) {
                        throw ValidationException::withMessages(['amount' => __('payments.creditNoteTokenMismatch')]);
                    }

                    if ($existingByToken->credit_note_id !== null) {
                        $completedNote = CreditNote::query()->find($existingByToken->credit_note_id);

                        if ($completedNote !== null) {
                            return $completedNote;
                        }
                    }
                } elseif ($existingByToken->status === 'pending') {
                    if ($existingByToken->invoice_id !== $invoice->id
                        || $existingByToken->refund_installment_id !== $refundInstallment?->id) {
                        throw ValidationException::withMessages([
                            'amount' => __('payments.creditNotePendingMismatch', ['amount' => $existingByToken->effectiveRefundAmount() / 100]),
                        ]);
                    }

                    if ($normalizedItemIds === null && $amount === null && $refundAmount === null) {
                        $normalizedItemIds = is_array($existingByToken->credited_item_ids)
                            ? array_values(array_map('intval', $existingByToken->credited_item_ids))
                            : null;
                        $amount = (int) $existingByToken->amount;
                        $refundAmount = $existingByToken->effectiveRefundAmount();
                    } elseif (self::sameItemSelection($existingByToken->credited_item_ids, $normalizedItemIds)) {
                        if ($amount === null) {
                            $amount = (int) $existingByToken->amount;
                        }

                        if ($refundAmount === null && $amount === (int) $existingByToken->amount) {
                            $refundAmount = $existingByToken->effectiveRefundAmount();
                        }
                    }
                }
            }

            if ($normalizedItemIds !== null) {
                $amount = self::resolveItemSelectionAmount(
                    $invoice,
                    $normalizedItemIds,
                    $amount,
                    $settlementKey,
                    $refundAmount,
                    $requestToken,
                );
            } elseif ($amount === null && $normalizedItemIds === null && $refundAmount !== null) {
                $openUnpaid = ($settlementKey !== null || $invoice->isOrderCancelled())
                    ? ($refundInstallment !== null ? $refundInstallment->remaining() : $invoice->openPartialPlanUnpaidAmount())
                    : 0;
                $amount = $openUnpaid + $refundAmount;
            }

            if ($amount === null || $amount < 1) {
                $remaining = $invoice->refundableAmount();

                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $remaining) / 100]),
                ]);
            }

            return $this->issue(
                $invoice,
                $amount,
                $reason,
                $actor,
                $issuedOn,
                $intro,
                $outro,
                $template,
                $requestToken,
                $settlementKey,
                $refundInstallment,
                $skipStripeRefund,
                $normalizedItemIds,
                $plannedTaxLines,
                $refundAmount,
            );
        } finally {
            DB::selectOne('select pg_advisory_unlock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $invoice->id]);
        }
    }

    /**
     * Resolves 1-based external invoice position numbers (`positions`) to sorted
     * internal `invoice_items.id` values without ever exposing DB keys externally.
     *
     * @param  array<int, mixed>  $positions
     * @return list<int>
     */
    public static function resolvePositionsToItemIds(Invoice $invoice, array $positions): array
    {
        if ($positions === []) {
            throw ValidationException::withMessages(['positions' => __('payments.creditNoteItemsRequired')]);
        }

        $invoice->loadMissing(['items.installment', 'installments.plan.case']);
        $items = $invoice->items->values();
        $count = $items->count();
        $seen = [];
        $ids = [];

        foreach ($positions as $raw) {
            if (! is_int($raw) && ! (is_string($raw) && ctype_digit($raw))) {
                throw ValidationException::withMessages(['positions' => __('payments.creditNoteItemsInvalid')]);
            }

            $pos = (int) $raw;

            if ($pos < 1 || $pos > $count || isset($seen[$pos])) {
                throw ValidationException::withMessages(['positions' => __('payments.creditNoteItemsInvalid')]);
            }

            $seen[$pos] = true;
            $ids[] = (int) $items[$pos - 1]->id;
        }

        sort($ids);

        return array_values($ids);
    }

    /**
     * Maps internal `invoice_items.id` values back to sorted 1-based position numbers.
     *
     * @param  list<int>  $itemIds
     * @return list<int>
     */
    public static function itemIdsToPositions(Invoice $invoice, array $itemIds): array
    {
        $invoice->loadMissing('items');
        $lookup = [];

        foreach ($invoice->items->values() as $index => $item) {
            $lookup[(int) $item->id] = $index + 1;
        }

        $positions = [];

        foreach ($itemIds as $id) {
            if (isset($lookup[(int) $id])) {
                $positions[] = $lookup[(int) $id];
            }
        }

        $positions = array_values(array_unique($positions));
        sort($positions);

        return $positions;
    }

    /**
     * @param  array<int, mixed>  $itemIds
     * @return list<int>
     */
    public static function validateAndNormalizeItemIds(Invoice $invoice, array $itemIds): array
    {
        if ($itemIds === []) {
            throw ValidationException::withMessages(['positions' => __('payments.creditNoteItemsRequired')]);
        }

        $invoice->loadMissing(['items.installment', 'installments.plan.case']);
        $validIds = $invoice->items->pluck('id')->map(fn ($id) => (int) $id)->all();
        $parsed = [];

        foreach ($itemIds as $raw) {
            if (! is_int($raw) && ! (is_string($raw) && ctype_digit($raw))) {
                throw ValidationException::withMessages(['positions' => __('payments.creditNoteItemsInvalid')]);
            }

            $id = (int) $raw;

            if ($id < 1 || ! in_array($id, $validIds, true)) {
                throw ValidationException::withMessages(['positions' => __('payments.creditNoteItemsInvalid')]);
            }

            $parsed[] = $id;
        }

        if (count($parsed) !== count(array_unique($parsed))) {
            throw ValidationException::withMessages(['positions' => __('payments.creditNoteItemsInvalid')]);
        }

        sort($parsed);

        return array_values($parsed);
    }

    /**
     * Resolves and validates the gross credit amount for explicit $normalizedItemIds.
     * Normal position credits require exact item gross; settlement calls and
     * cancelled-order 0-€-refund credits on partially-paid free positions may
     * credit up to the item gross (capped by open unpaid remainder).
     *
     * @param  list<int>  $normalizedItemIds
     */
    public static function resolveItemSelectionAmount(
        Invoice $invoice,
        array $normalizedItemIds,
        ?int $amount,
        ?string $settlementKey = null,
        ?int $refundAmount = null,
        ?string $requestToken = null,
    ): int {
        // Earlier Gutschriften are stored by position, so a position offers only what they left.
        // Nothing left keeps the full figure, so the "already credited" check answers.
        $invoice->loadMissing(['creditNotes', 'items.installment', 'installments.plan.case']);
        $full = InvoiceFigures::forItems($invoice, $normalizedItemIds)->gross;
        $creditable = InvoiceFigures::creditableForItems($invoice, $normalizedItemIds);
        $derivedAmount = $creditable > 0 ? min($full, $creditable) : $full;

        if ($settlementKey !== null) {
            if ($amount === null) {
                return $derivedAmount;
            }

            if ($amount > $derivedAmount) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $derivedAmount) / 100]),
                ]);
            }

            return $amount;
        }

        $freeItemIds = $invoice->items
            ->whereNull('payment_installment_id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $allSelectedAreFree = $normalizedItemIds !== []
            && count(array_intersect($normalizedItemIds, $freeItemIds)) === count($normalizedItemIds);

        if ($allSelectedAreFree && $refundAmount === 0 && $invoice->isOrderCancelled()) {
            $invoice->loadMissing(['creditNotes', 'items.installment', 'installments.plan.case']);
            $otherPending = CreditNoteRefundAttempt::query()
                ->where('invoice_id', $invoice->id)
                ->where('status', 'pending')
                ->when(filled($requestToken), fn ($q) => $q->where('request_token', '!=', trim((string) $requestToken)))
                ->get();
            $itemRemaining = self::remainingGrossForItemGroup(
                $invoice,
                $invoice->creditNotes,
                $otherPending,
                [],
                $normalizedItemIds,
            );
            $cap = min($itemRemaining, $invoice->openFreeUnpaidAmount());

            if ($amount === null) {
                return $cap;
            }

            if ($amount < 1 || $amount > $cap) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $cap) / 100]),
                ]);
            }

            return $amount;
        }

        if ($amount !== null && $amount !== $derivedAmount) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteItemsAmountMismatch')]);
        }

        return $derivedAmount;
    }

    /**
     * Pre-validates a planned credit note before any Stripe refund or document
     * number is issued (used by SettlePaymentPlan across multi-rate plans).
     *
     * @param  list<int>|null  $itemIds
     * @param  list<int>  $additionalPlannedItemIds
     * @param  Collection<int, CreditNote>|null  $simulatedEarlierCreditNotes
     */
    public function preflight(
        Invoice $invoice,
        int $amount,
        ?PaymentInstallment $refundInstallment = null,
        ?array $itemIds = null,
        ?string $settlementKey = null,
        int $additionalPlannedOnInvoice = 0,
        array $additionalPlannedItemIds = [],
        ?Collection $simulatedEarlierCreditNotes = null,
        bool $checkStripe = true,
        ?string $requestToken = null,
        ?int $refundAmount = null,
        int $additionalPlannedRefundOnInvoice = 0,
    ): ?InvoiceFigures {
        if ($invoice->isCancelled() || $invoice->paidAmount() === 0) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteNotPaid')]);
        }

        self::ensureNotOffset($invoice);

        $normalizedItemIds = null;

        if ($itemIds !== null) {
            $normalizedItemIds = self::validateAndNormalizeItemIds($invoice, $itemIds);
            $derivedAmount = InvoiceFigures::forItems($invoice, $normalizedItemIds)->gross;

            if ($amount < 1 || $amount > $derivedAmount) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $derivedAmount) / 100]),
                ]);
            }
        } elseif ($amount < 1) {
            $remaining = $invoice->refundableAmount() - $additionalPlannedRefundOnInvoice;

            throw ValidationException::withMessages([
                'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $remaining) / 100]),
            ]);
        }

        $installments = $invoice->installments()->with(['stripeCheckoutSettlements', 'plan.case'])->orderBy('id')->get();
        $hasFrozenVat = $invoice->vat_mode !== null || (is_array($invoice->tax_lines) && $invoice->tax_lines !== []);

        [$isCancelledOrder, $effectiveRefundAmount] = self::resolveCreditAndRefundAmounts(
            $invoice,
            $installments,
            $amount,
            $refundAmount,
            $refundInstallment,
            $settlementKey,
            $normalizedItemIds,
        );

        if (! $hasFrozenVat && $installments->contains(fn (PaymentInstallment $row) => $row->hasUnclearQuote())) {
            throw ValidationException::withMessages(['amount' => __('payments.unclearQuoteNotIssuable')]);
        }

        $invoice->loadMissing(['items.installment', 'installments.plan.case']);
        $invoiceFigures = InvoiceFigures::forInvoice($invoice);
        $dbCreditNotes = $invoice->creditNotes()->get();
        $existingCreditNotes = $simulatedEarlierCreditNotes !== null
            ? $dbCreditNotes->concat($simulatedEarlierCreditNotes)->values()
            : $dbCreditNotes;

        if ($existingCreditNotes->contains(fn (CreditNote $note) => $note->isImported())) {
            throw ValidationException::withMessages([
                'amount' => self::importedPaperBlocksOwnMessage($invoice),
            ]);
        }

        $effectiveToken = filled($requestToken) ? trim($requestToken) : $settlementKey;
        $ownAttempt = null;

        if ($effectiveToken !== null) {
            $ownAttempt = CreditNoteRefundAttempt::query()
                ->where('request_token', $effectiveToken)
                ->first();

            if ($ownAttempt !== null) {
                if ($ownAttempt->invoice_id !== $invoice->id
                    || (int) $ownAttempt->amount !== $amount
                    || $ownAttempt->effectiveRefundAmount() !== $effectiveRefundAmount
                    || $ownAttempt->refund_installment_id !== $refundInstallment?->id
                    || ! self::sameItemSelection($ownAttempt->credited_item_ids, $normalizedItemIds)) {
                    throw ValidationException::withMessages([
                        'amount' => $ownAttempt->status === 'pending'
                            ? __('payments.creditNotePendingMismatch', ['amount' => $ownAttempt->effectiveRefundAmount() / 100])
                            : __('payments.creditNoteTokenMismatch'),
                    ]);
                }

                if ($ownAttempt->status === 'pending') {
                    if ($checkStripe) {
                        foreach ($ownAttempt->steps ?? [] as $step) {
                            if (PaymentSettings::stripeSecretKeyForSession($step['session_id'] ?? null) === null) {
                                throw ValidationException::withMessages(['amount' => __('payments.creditNoteStripeModeMismatch')]);
                            }
                        }
                    }

                    return null;
                }
            }
        }

        $pendingAttempts = CreditNoteRefundAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->when($effectiveToken !== null, fn ($q) => $q->where('request_token', '!=', $effectiveToken))
            ->get();

        $alreadyCreditedAmount = (int) $dbCreditNotes->sum('amount');
        $alreadyRefundedAmount = (int) $dbCreditNotes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());
        $reservedCreditOnInvoice = (int) $pendingAttempts->sum('amount');
        $reservedRefundOnInvoice = (int) $pendingAttempts->sum(fn (CreditNoteRefundAttempt $pending) => $pending->effectiveRefundAmount());
        $invoiceGross = (int) $installments->sum('amount');
        $grossRemaining = $invoiceGross - $alreadyCreditedAmount - $reservedCreditOnInvoice - $additionalPlannedOnInvoice;
        $cashRemaining = (int) $installments->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount()) - $alreadyRefundedAmount - $reservedRefundOnInvoice - $additionalPlannedRefundOnInvoice;

        $isCompletingInvoiceCredit = $amount === $grossRemaining
            && $reservedCreditOnInvoice === 0
            && ($alreadyCreditedAmount + $additionalPlannedOnInvoice + $amount) === $invoiceGross;

        $hasMixedVat = count($invoiceFigures->rates) > 1;
        $hasUnallocatedCredit = $existingCreditNotes->contains(fn (CreditNote $note) => $note->credited_item_ids === null);

        if ($hasMixedVat && $existingCreditNotes->isNotEmpty()) {
            $this->assertPriorTaxLinesProvable($invoice, $existingCreditNotes);
        }

        if ($isCancelledOrder) {
            if ($hasMixedVat && $hasUnallocatedCredit && $normalizedItemIds !== null && $effectiveRefundAmount > 0) {
                throw ValidationException::withMessages([
                    'positions' => __('payments.creditNoteUnallocatedRemainderOnly'),
                ]);
            }
        } elseif ($hasMixedVat && ($invoice->paidAmount() < $invoiceFigures->gross && ! $isCompletingInvoiceCredit
            || self::hasSettledPlanRetention($invoice, $existingCreditNotes))) {
            throw ValidationException::withMessages([
                $normalizedItemIds === null ? 'amount' : 'positions' => self::mixedVatBlockedMessage($invoice, $existingCreditNotes),
            ]);
        }

        if ($normalizedItemIds !== null && $refundInstallment === null) {
            if ($isCancelledOrder && $effectiveRefundAmount === 0) {
                $itemRemaining = self::remainingGrossForItemGroup(
                    $invoice,
                    $existingCreditNotes,
                    $pendingAttempts,
                    $additionalPlannedItemIds,
                    $normalizedItemIds,
                );

                if ($amount > $itemRemaining) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $itemRemaining) / 100]),
                    ]);
                }
            } else {
                $alreadyCreditedItemIds = $existingCreditNotes
                    ->flatMap(fn (CreditNote $note) => is_array($note->credited_item_ids) ? $note->credited_item_ids : [])
                    ->merge($pendingAttempts->flatMap(fn (CreditNoteRefundAttempt $pending) => is_array($pending->credited_item_ids) ? $pending->credited_item_ids : []))
                    ->merge($additionalPlannedItemIds)
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->all();

                if (array_intersect($normalizedItemIds, $alreadyCreditedItemIds) !== []) {
                    throw ValidationException::withMessages([
                        'positions' => __('payments.creditNoteItemAlreadyCredited'),
                    ]);
                }
            }
        }

        if ($refundInstallment !== null) {
            $cap = InvoiceFigures::installmentSettlementCap(
                $invoice,
                $refundInstallment,
                $existingCreditNotes,
                $pendingAttempts,
                $additionalPlannedItemIds,
            );

            if ($effectiveRefundAmount > $cap['maxRefundDelta']) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $cap['maxRefundDelta']) / 100]),
                ]);
            }

            if ($amount > $cap['maxCreditDelta']) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $cap['maxCreditDelta']) / 100]),
                ]);
            }
        }

        if ($amount > $grossRemaining) {
            throw ValidationException::withMessages([
                'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $grossRemaining) / 100]),
            ]);
        }

        if ($effectiveRefundAmount > $cashRemaining) {
            throw ValidationException::withMessages([
                'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $cashRemaining) / 100]),
            ]);
        }

        // Clone $invoice so simulated credit notes never mutate the caller's shared instance.
        $invoiceForCalc = clone $invoice;
        $invoiceForCalc->setRelation('installments', $installments);
        $invoiceForCalc->setRelation('creditNotes', $existingCreditNotes);

        $effectiveCreditItemIds = self::resolveCreditNoteItemIds(
            $invoiceForCalc,
            $installments,
            $existingCreditNotes,
            $pendingAttempts,
            $additionalPlannedItemIds,
            $isCancelledOrder,
            $refundInstallment,
            $normalizedItemIds,
            $amount,
            $effectiveRefundAmount,
        );

        if ($effectiveRefundAmount === 0 && $refundInstallment === null && $installments->count() > 1 && $effectiveCreditItemIds === null) {
            throw ValidationException::withMessages([
                'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $invoiceForCalc->openFreeUnpaidAmount()) / 100]),
            ]);
        }

        $proposedFigures = self::resolvePlannedFigures(
            $invoiceForCalc,
            $existingCreditNotes,
            $pendingAttempts,
            $additionalPlannedItemIds,
            $isCancelledOrder,
            $refundInstallment,
            $effectiveCreditItemIds,
            $amount,
            $effectiveRefundAmount,
        );

        if ($hasMixedVat) {
            $this->assertPriorTaxLinesProvable($invoiceForCalc, $existingCreditNotes, $proposedFigures);
        }

        if ($checkStripe && $effectiveRefundAmount > 0) {
            [$steps] = $this->planSteps(
                $installments,
                $refundInstallment,
                $effectiveRefundAmount,
                $settlementKey ?? 'preflight',
                $pendingAttempts,
                lock: false,
            );

            foreach ($steps as $planned) {
                if (PaymentSettings::stripeSecretKeyForSession($planned['session_id'] ?? null) === null) {
                    throw ValidationException::withMessages(['amount' => __('payments.creditNoteStripeModeMismatch')]);
                }
            }
        }

        return $proposedFigures;
    }

    public static function remainderTaxUnclearMessage(Invoice $invoice): string
    {
        return $invoice->isImported()
            ? __('payments.creditNoteRemainderTaxUnclearImported')
            : __('payments.creditNoteRemainderTaxUnclear');
    }

    public static function importedPaperBlocksOwnMessage(Invoice $invoice): string
    {
        return $invoice->isImported()
            ? __('payments.creditNoteImportedPaperBlocksOwnImported')
            : __('payments.creditNoteImportedPaperBlocksOwn');
    }

    /**
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     */
    public static function mixedVatBlockedMessage(Invoice $invoice, Collection $existingCreditNotes): string
    {
        $figures = InvoiceFigures::forInvoice($invoice);

        if ($invoice->paidAmount() < $figures->gross) {
            return $invoice->isImported()
                ? __('payments.creditNoteMixedVatPartialPaidImported')
                : __('payments.creditNoteMixedVatPartialPaidOutsideAuri');
        }

        return __('payments.creditNoteItemAlreadyCredited');
    }

    /**
     * Reconciles every pending refund attempt on $invoice against Stripe under the
     * invoice's advisory lock (used by SettlePaymentPlan before preflight so dead
     * 0-EUR transport failures never permanently block keep or a changed Einbehalt
     * while already-refunded amounts are finalized into CreditNote records).
     */
    public function reconcilePending(Invoice $invoice): void
    {
        if (! CreditNoteRefundAttempt::query()->where('invoice_id', $invoice->id)->where('status', 'pending')->exists()) {
            return;
        }

        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::CreditNote)
            ->orderBy('id')
            ->first();

        DB::selectOne('select pg_advisory_lock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $invoice->id]);

        try {
            $pendingAttempts = CreditNoteRefundAttempt::query()
                ->where('invoice_id', $invoice->id)
                ->where('status', 'pending')
                ->orderBy('id')
                ->get();

            if ($pendingAttempts->isEmpty()) {
                return;
            }

            /** @var array<string, StripeClient> $clients */
            $clients = [];

            foreach ($pendingAttempts as $pending) {
                $steps = $pending->steps ?? [];
                $stepsChanged = false;

                foreach ($steps as $index => $step) {
                    if (($step['status'] ?? 'pending') === 'succeeded' && filled($step['stripe_refund_id'] ?? null)) {
                        continue;
                    }

                    $client = $this->stripeClientForStep($step, $clients);
                    $existingRefundId = $this->findExistingStripeRefund($client, $step['payment_intent_id'], $step['step_key']);

                    if ($existingRefundId !== null) {
                        $steps[$index]['status'] = 'succeeded';
                        $steps[$index]['stripe_refund_id'] = $existingRefundId;
                        $stepsChanged = true;
                    }
                }

                if ($stepsChanged) {
                    $pending->forceFill(['steps' => $steps])->save();
                }

                $succeededSteps = array_values(array_filter(
                    $steps,
                    fn (array $row): bool => ($row['status'] ?? 'pending') === 'succeeded' && filled($row['stripe_refund_id'] ?? null),
                ));

                if ($succeededSteps === []) {
                    $pending->delete();

                    continue;
                }

                $hasPendingSteps = count($succeededSteps) < count($steps);
                $isSettle = str_starts_with($pending->request_token, 'settle:');

                if (! $hasPendingSteps) {
                    $this->finalizeAttempt(
                        $invoice,
                        $pending,
                        $steps,
                        (int) $pending->amount,
                        $isSettle ? __('payments.settleCreditReason') : __('payments.creditNoteReconciledReason'),
                        actor: null,
                        issuedOn: null,
                        intro: null,
                        outro: null,
                        template: $template,
                        settlementKey: $isSettle ? $pending->request_token : null,
                        hasStripe: true,
                        creditedItemIds: $pending->credited_item_ids,
                        refundAmount: $pending->effectiveRefundAmount(),
                    );

                    continue;
                }

                $succeededAmount = array_sum(array_map(fn (array $row): int => (int) $row['amount'], $succeededSteps));
                $unpaidPortion = max(0, (int) $pending->amount - $pending->effectiveRefundAmount());
                $partialCreditAmount = $unpaidPortion + $succeededAmount;
                $partialItemIds = $isSettle && is_array($pending->credited_item_ids) && count($pending->credited_item_ids) === 1
                    ? array_values(array_map('intval', $pending->credited_item_ids))
                    : null;

                $this->finalizeAttempt(
                    $invoice,
                    $pending,
                    $succeededSteps,
                    $partialCreditAmount,
                    $isSettle ? __('payments.settleCreditReason') : __('payments.creditNoteReconciledReason'),
                    actor: null,
                    issuedOn: null,
                    intro: null,
                    outro: null,
                    template: $template,
                    settlementKey: $isSettle ? $pending->request_token : null,
                    hasStripe: true,
                    creditedItemIds: $partialItemIds,
                    refundAmount: $succeededAmount,
                    attemptItemIds: $partialItemIds,
                    updateAttemptItemIds: true,
                );
            }
        } finally {
            DB::selectOne('select pg_advisory_unlock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $invoice->id]);
        }
    }

    /**
     * An open partially-paid plan installment cannot safely be credited in Auri:
     * neither scalar credits nor sibling position credits keep the open remainder
     * and Stripe refund state consistent.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     */
    public static function hasOpenPartialPlanRate(
        Invoice $invoice,
        Collection $installments,
        ?PaymentInstallment $refundInstallment = null,
    ): bool {
        $invoiceForCalc = clone $invoice;
        $invoiceForCalc->loadMissing(['creditNotes', 'items']);
        $invoiceForCalc->setRelation('installments', $installments);

        if ($refundInstallment !== null) {
            $lockedTarget = clone ($installments->firstWhere('id', $refundInstallment->id) ?? $refundInstallment);
            $lockedTarget->setRelation('invoice', $invoiceForCalc);

            return $lockedTarget->payment_plan_id !== null
                && ! $lockedTarget->isCancelled()
                && $lockedTarget->status === PaymentInstallmentStatus::Partial
                && $lockedTarget->remaining() > 0;
        }

        return $installments->contains(function (PaymentInstallment $row) use ($invoiceForCalc): bool {
            $cloned = clone $row;
            $cloned->setRelation('invoice', $invoiceForCalc);

            return $cloned->payment_plan_id !== null
                && ! $cloned->isCancelled()
                && $cloned->status === PaymentInstallmentStatus::Partial
                && $cloned->remaining() > 0;
        });
    }

    /**
     * Multi-installment invoices with an open partially-paid plan rate must be
     * settled via SettlePaymentPlan so each rate receives an allocated document.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     */
    public static function combiRequiresPlanSettlement(
        Invoice $invoice,
        Collection $installments,
        ?PaymentInstallment $refundInstallment = null,
    ): bool {
        return $refundInstallment === null
            && $installments->count() > 1
            && self::hasOpenPartialPlanRate($invoice, $installments);
    }

    /**
     * Resolves whether this call operates under an order cancellation and
     * determines the exact cash refund portion (0 <= refundAmount <= amount).
     * Active non-cancelled projects with open partial plan rates stay blocked
     * with 422 so they never produce a wrong remainder.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  list<int>|null  $itemIds
     * @return array{0: bool, 1: int}
     */
    private static function resolveCreditAndRefundAmounts(
        Invoice $invoice,
        Collection $installments,
        int $amount,
        ?int $refundAmount,
        ?PaymentInstallment $refundInstallment,
        ?string $settlementKey,
        ?array $itemIds = null,
    ): array {
        $invoiceForCalc = clone $invoice;
        $invoiceForCalc->loadMissing(['creditNotes', 'items', 'case.primaryShoot']);
        $clonedInstallments = $installments->map(function (PaymentInstallment $row) use ($invoiceForCalc): PaymentInstallment {
            $copy = clone $row;
            $copy->setRelation('invoice', $invoiceForCalc);

            return $copy;
        });
        $invoiceForCalc->setRelation('installments', $clonedInstallments);

        $isCancelledOrder = $settlementKey !== null || $invoiceForCalc->isOrderCancelled();

        if ($refundInstallment !== null) {
            $lockedTarget = $clonedInstallments->firstWhere('id', $refundInstallment->id) ?? $refundInstallment;
            $openTargetUnpaid = ($lockedTarget->payment_plan_id !== null
                && ! $lockedTarget->isCancelled()
                && in_array($lockedTarget->status, PaymentInstallmentStatus::open(), true))
                ? $lockedTarget->remaining()
                : 0;

            if ($openTargetUnpaid > 0) {
                if (! $isCancelledOrder) {
                    throw ValidationException::withMessages(['amount' => __('payments.creditNotePartialPlanRateBlocked')]);
                }

                if ($refundAmount === null) {
                    throw ValidationException::withMessages(['refund_amount' => __('payments.creditNoteRefundAmountRequired')]);
                }

                if ($refundAmount < 0 || $amount !== $openTargetUnpaid + $refundAmount) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $invoiceForCalc->refundableAmount()) / 100]),
                    ]);
                }

                return [$isCancelledOrder, $refundAmount];
            }
        }

        $openPartialUnpaid = $refundInstallment === null ? $invoiceForCalc->openPartialPlanUnpaidAmount() : 0;

        if ($openPartialUnpaid > 0) {
            if (! $isCancelledOrder) {
                throw ValidationException::withMessages(['amount' => __('payments.creditNotePartialPlanRateBlocked')]);
            }

            if (self::combiRequiresPlanSettlement($invoiceForCalc, $clonedInstallments, $refundInstallment)) {
                throw ValidationException::withMessages(['amount' => __('payments.creditNoteCombiUseSettlePlan')]);
            }

            if ($refundAmount === null) {
                throw ValidationException::withMessages(['refund_amount' => __('payments.creditNoteRefundAmountRequired')]);
            }

            if ($refundAmount < 0 || $amount !== $openPartialUnpaid + $refundAmount) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $invoiceForCalc->refundableAmount()) / 100]),
                ]);
            }

            return [$isCancelledOrder, $refundAmount];
        }

        $openFreeUnpaid = $refundInstallment === null ? $invoiceForCalc->openFreeUnpaidAmount() : 0;

        if ($openFreeUnpaid > 0) {
            $freeItemIds = $invoiceForCalc->items
                ->whereNull('payment_installment_id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $allSelectedAreFree = $itemIds !== null
                && $itemIds !== []
                && count(array_intersect($itemIds, $freeItemIds)) === count($itemIds);

            if ($allSelectedAreFree) {
                if ($isCancelledOrder && $refundAmount === 0) {
                    if ($amount > $openFreeUnpaid) {
                        throw ValidationException::withMessages([
                            'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $openFreeUnpaid) / 100]),
                        ]);
                    }

                    return [$isCancelledOrder, 0];
                }

                $unpaidShare = min($amount, $openFreeUnpaid);
                $expectedRefund = $amount - $unpaidShare;

                if ($refundAmount !== null && $refundAmount !== $expectedRefund) {
                    throw ValidationException::withMessages([
                        'refund_amount' => __('payments.creditNoteRefundAmountMismatch'),
                    ]);
                }

                return [$isCancelledOrder, $expectedRefund];
            }

            if ($isCancelledOrder && $itemIds === null && $refundAmount === 0) {
                if ($amount > $openFreeUnpaid) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $openFreeUnpaid) / 100]),
                    ]);
                }

                return [$isCancelledOrder, 0];
            }
        }

        if ($refundAmount !== null && $refundAmount !== $amount) {
            throw ValidationException::withMessages([
                'refund_amount' => __('payments.creditNoteRefundAmountMismatch'),
            ]);
        }

        return [$isCancelledOrder, $amount];
    }

    /**
     * Remaining uncredited gross (cents) on $itemIds after deducting existing
     * credit notes, pending refund attempts, and simulated earlier plan items.
     *
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     * @param  Collection<int, CreditNoteRefundAttempt>  $pendingAttempts
     * @param  list<int>  $additionalPlannedItemIds
     * @param  list<int>  $itemIds
     */
    public static function remainingGrossForItemGroup(
        Invoice $invoice,
        Collection $existingCreditNotes,
        Collection $pendingAttempts,
        array $additionalPlannedItemIds,
        array $itemIds,
    ): int {
        $balances = InvoiceFigures::remainingItemBalances(
            $invoice,
            $existingCreditNotes,
            $pendingAttempts,
            $additionalPlannedItemIds,
        );

        $sum = 0;

        foreach ($itemIds as $id) {
            $sum += $balances[(int) $id] ?? 0;
        }

        return max(0, $sum);
    }

    /**
     * Filters $candidateIds to those that still have uncredited gross remaining
     * according to the single sequential item-balance ledger on InvoiceFigures.
     *
     * @param  list<int>  $candidateIds
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     * @param  Collection<int, CreditNoteRefundAttempt>  $pendingAttempts
     * @param  list<int>  $additionalPlannedItemIds
     * @return list<int>
     */
    public static function filterItemsWithRemainingGross(
        Invoice $invoice,
        array $candidateIds,
        Collection $existingCreditNotes,
        Collection $pendingAttempts,
        array $additionalPlannedItemIds = [],
    ): array {
        if ($candidateIds === []) {
            return [];
        }

        $balances = InvoiceFigures::remainingItemBalances(
            $invoice,
            $existingCreditNotes,
            $pendingAttempts,
            $additionalPlannedItemIds,
        );

        $filtered = array_values(array_filter(
            $candidateIds,
            fn (int $id) => ($balances[$id] ?? 0) > 0,
        ));
        sort($filtered);

        return $filtered;
    }

    /**
     * Computes exact proposed tax figures for a credit note. When a cancelled
     * order has an unpaid free remainder alongside partially-paid free items
     * (`$creditNoteItemIds === null`, `$effectiveRefundAmount > 0`), shares over
     * the paid tax base (excluding unpaid free items' VAT) so reverse-order
     * refunds never distort or block subsequent 0-€ unpaid free credits.
     *
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     * @param  Collection<int, CreditNoteRefundAttempt>  $pendingAttempts
     * @param  list<int>  $additionalPlannedItemIds
     * @param  list<int>|null  $creditNoteItemIds
     */
    private static function resolvePlannedFigures(
        Invoice $invoiceForCalc,
        Collection $existingCreditNotes,
        Collection $pendingAttempts,
        array $additionalPlannedItemIds,
        bool $isCancelledOrder,
        ?PaymentInstallment $refundInstallment,
        ?array $creditNoteItemIds,
        int $amount,
        int $effectiveRefundAmount,
    ): InvoiceFigures {
        if ($refundInstallment !== null && $creditNoteItemIds === null) {
            $rateItemIds = $invoiceForCalc->items
                ->where('payment_installment_id', $refundInstallment->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            if ($rateItemIds !== []) {
                $rateRemaining = InvoiceFigures::remainingFiguresForItems(
                    $invoiceForCalc,
                    $existingCreditNotes,
                    $rateItemIds,
                );

                if ($rateRemaining !== null && $amount <= $rateRemaining->gross) {
                    return $rateRemaining->share($amount);
                }
            }
        }

        if ($isCancelledOrder
            && $creditNoteItemIds === null
            && $effectiveRefundAmount > 0
            && $amount === $effectiveRefundAmount) {
            $paidBase = InvoiceFigures::paidBaseFromLedger($invoiceForCalc, $existingCreditNotes);

            if ($paidBase !== null && $amount <= $paidBase->gross) {
                return $paidBase->share($amount);
            }
        }

        $provisional = (new CreditNote([
            'amount' => $amount,
            'credited_item_ids' => $creditNoteItemIds,
        ]))->setRelation('invoice', $invoiceForCalc);

        return InvoiceFigures::forCreditNote($provisional);
    }

    /**
     * Server invariant for `CreditNote::$credited_item_ids`:
     * - Explicit position selection is preserved.
     * - On cancelled orders, a 0-€-refund credit on an unpaid free remainder is
     *   always bound to remaining uncredited free items so `openAmount()` drops
     *   by its exact amount and VAT stays on those items.
     * - On cancelled orders where free items have 0 € paid, a scalar cash refund
     *   (e.g. Einbehalt) is bound to paid plan rate items so it never distorts
     *   the unpaid free position's VAT buckets.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     * @param  Collection<int, CreditNoteRefundAttempt>  $pendingAttempts
     * @param  list<int>  $additionalPlannedItemIds
     * @param  list<int>|null  $requestedItemIds
     * @return list<int>|null
     */
    private static function resolveCreditNoteItemIds(
        Invoice $invoice,
        Collection $installments,
        Collection $existingCreditNotes,
        Collection $pendingAttempts,
        array $additionalPlannedItemIds,
        bool $isCancelledOrder,
        ?PaymentInstallment $refundInstallment,
        ?array $requestedItemIds,
        int $amount,
        int $effectiveRefundAmount,
    ): ?array {
        if ($requestedItemIds !== null) {
            return $requestedItemIds;
        }

        if (! $isCancelledOrder || $refundInstallment !== null) {
            return null;
        }

        if ($effectiveRefundAmount === 0 && $invoice->openFreeUnpaidAmount() > 0) {
            $allFreeIds = $invoice->items
                ->whereNull('payment_installment_id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();
            $freeIds = self::filterItemsWithRemainingGross(
                $invoice,
                $allFreeIds,
                $existingCreditNotes,
                $pendingAttempts,
                $additionalPlannedItemIds,
            );

            if ($freeIds !== [] && $amount <= self::remainingGrossForItemGroup(
                $invoice,
                $existingCreditNotes,
                $pendingAttempts,
                $additionalPlannedItemIds,
                $freeIds,
            )) {
                return $freeIds;
            }

            return null;
        }

        if ($effectiveRefundAmount > 0 && $installments->count() > 1) {
            $freeInstallments = $installments->filter(
                fn (PaymentInstallment $row) => $row->payment_plan_id === null && ! $row->isCancelled()
            );
            $freePaid = (int) $freeInstallments->sum('paid_amount');

            if ($freeInstallments->isNotEmpty() && $freePaid === 0) {
                $paidPlanInstallmentIds = $installments
                    ->filter(fn (PaymentInstallment $row) => $row->payment_plan_id !== null
                        && ! $row->isCancelled()
                        && (int) $row->paid_amount > 0)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $candidatePlanItemIds = $invoice->items
                    ->filter(fn (InvoiceItem $item) => $item->payment_installment_id !== null
                        && in_array((int) $item->payment_installment_id, $paidPlanInstallmentIds, true))
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->sort()
                    ->values()
                    ->all();

                $paidPlanItemIds = self::filterItemsWithRemainingGross(
                    $invoice,
                    $candidatePlanItemIds,
                    $existingCreditNotes,
                    $pendingAttempts,
                    $additionalPlannedItemIds,
                );

                if ($paidPlanItemIds !== [] && $amount <= self::remainingGrossForItemGroup(
                    $invoice,
                    $existingCreditNotes,
                    $pendingAttempts,
                    $additionalPlannedItemIds,
                    $paidPlanItemIds,
                )) {
                    return $paidPlanItemIds;
                }
            }
        }

        return null;
    }

    /**
     * Maximum cash refund (cents) SettlePaymentPlan and IssueCreditNote accept
     * for $installment, derived from preflight() so the dialog never offers or
     * prefills an amount the backend rejects. For open partial rates, the unpaid
     * remainder is cancelled alongside the refund so 0 € stays open.
     */
    /** ponytail: no Gutschrift across an offset yet; it would have to refund two invoices (AURIC-826, C12). */
    private static function ensureNotOffset(Invoice $invoice): void
    {
        $document = InvoiceFigures::offsetDocument($invoice->loadMissing('installments'));

        if ($document !== null) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteOffset', ['number' => $document->number])]);
        }
    }

    public function maxSettlementCreditable(PaymentInstallment $installment): int
    {
        if ($installment->isCancelled() || (int) $installment->paid_amount <= 0) {
            return 0;
        }

        $invoice = $installment->invoice;

        if ($invoice === null || $invoice->isCancelled()) {
            return 0;
        }

        $invoice->loadMissing(['creditNotes', 'items.installment', 'installments.plan.case']);

        if ($invoice->paidAmount() <= 0 || $invoice->creditNotes->contains('refund_allocation_unclear', true)
            || InvoiceFigures::offsetDocument($invoice) !== null) {
            return 0;
        }

        $key = $installment->plan !== null
            ? "settle:{$installment->plan->public_id}:{$installment->public_id}"
            : "settle:preview:{$installment->public_id}";

        $settlementNotes = $invoice->creditNotes
            ->filter(fn (CreditNote $note) => $note->settlement_key === $key || ($note->settlement_key !== null && str_starts_with($note->settlement_key, $key.':part:')));
        $alreadySettledRefund = (int) $settlementNotes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());
        $partKey = $settlementNotes->isEmpty() ? $key : "{$key}:part:".($settlementNotes->count() + 1);

        $pendingAttempts = CreditNoteRefundAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->get();

        $ownPending = $pendingAttempts->firstWhere('request_token', $partKey);

        if ($ownPending !== null) {
            return $alreadySettledRefund + $ownPending->effectiveRefundAmount();
        }

        $invoiceFigures = InvoiceFigures::forInvoice($invoice);
        $rateItem = $invoice->items->firstWhere('payment_installment_id', $installment->id);
        $rateItemIds = $rateItem !== null ? [(int) $rateItem->id] : null;
        $cap = InvoiceFigures::installmentSettlementCap(
            $invoice,
            $installment,
            $invoice->creditNotes,
            $pendingAttempts,
        );
        $unpaid = $cap['unpaid'];
        $deltaRefund = $cap['maxRefundDelta'];

        if ($deltaRefund <= 0) {
            return $alreadySettledRefund;
        }

        $deltaCredit = $unpaid + $deltaRefund;
        $hasUnallocated = $invoice->creditNotes->contains(fn (CreditNote $note) => $note->credited_item_ids === null);
        $itemIds = (count($invoiceFigures->rates) > 1 && $hasUnallocated) ? null : $rateItemIds;

        try {
            $this->preflight(
                $invoice,
                $deltaCredit,
                refundInstallment: $installment,
                itemIds: $itemIds,
                settlementKey: $partKey,
                checkStripe: false,
                refundAmount: $deltaRefund,
            );

            return $alreadySettledRefund + $deltaRefund;
        } catch (ValidationException) {
            return $alreadySettledRefund;
        }
    }

    /**
     * A settled payment plan's partial credit leaves an intentional retention
     * (Einbehalt / Ausfallhonorar) that must never be credited later via scalar remainder.
     *
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     */
    public static function hasSettledPlanRetention(Invoice $invoice, Collection $existingCreditNotes): bool
    {
        $invoice->loadMissing('installments.plan');

        foreach ($invoice->installments as $installment) {
            if (! $installment->plan?->isSettled() || (int) $installment->paid_amount <= 0) {
                continue;
            }

            $key = "settle:{$installment->plan->public_id}:{$installment->public_id}";
            $settlementNotes = $existingCreditNotes->filter(fn (CreditNote $note) => $note->settlement_key === $key
                || ($note->settlement_key !== null && str_starts_with($note->settlement_key, $key.':part:')));

            if ($settlementNotes->isNotEmpty() && (int) $settlementNotes->sum('amount') < (int) $installment->paid_amount) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     */
    private function assertPriorTaxLinesProvable(
        Invoice $invoice,
        Collection $existingCreditNotes,
        ?InvoiceFigures $proposedFigures = null,
    ): void {
        if (! InvoiceFigures::taxBucketsAllowCredit($invoice, $existingCreditNotes, $proposedFigures)) {
            throw ValidationException::withMessages([
                'amount' => self::remainderTaxUnclearMessage($invoice),
            ]);
        }
    }

    private static function matchesAttemptRefund(
        CreditNoteRefundAttempt $attempt,
        int $amount,
        ?int $refundAmount,
    ): bool {
        return $attempt->effectiveRefundAmount() === ($refundAmount ?? $amount);
    }

    /**
     * @param  list<int>|null  $stored
     * @param  list<int>|null  $requested
     */
    private static function sameItemSelection(?array $stored, ?array $requested): bool
    {
        if ($stored === null && $requested === null) {
            return true;
        }

        if ($stored === null || $requested === null) {
            return false;
        }

        $a = array_values(array_map('intval', $stored));
        $b = array_values(array_map('intval', $requested));
        sort($a);
        sort($b);

        return $a === $b;
    }

    /**
     * @param  list<int>|null  $itemIds
     * @param  list<array{rate: int, net: int, vat: int}>|null  $plannedTaxLines
     */
    private function issue(
        Invoice $invoice,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        string $requestToken,
        ?string $settlementKey,
        ?PaymentInstallment $refundInstallment,
        bool $skipStripeRefund,
        ?array $itemIds,
        ?array $plannedTaxLines = null,
        ?int $refundAmount = null,
    ): CreditNote {
        $existingCompleted = $this->findCompletedReplay($invoice, $requestToken, $amount, $settlementKey, $refundInstallment, $itemIds, $refundAmount);

        if ($existingCompleted !== null) {
            return $existingCompleted;
        }

        $reconciledMatch = $this->reconcilePendingAttempts(
            $invoice,
            $requestToken,
            $amount,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $settlementKey,
            $refundInstallment,
            $itemIds,
            $skipStripeRefund,
            $refundAmount,
        );

        if ($reconciledMatch !== null) {
            return $reconciledMatch;
        }

        [
            'creditNote' => $completedNote,
            'attempt' => $attempt,
            'isRetry' => $isRetry,
            'hasStripe' => $hasStripe,
            'createdNow' => $createdNow,
            'skipRemainingStripe' => $skipRemainingStripe,
            'effectiveRefundAmount' => $effectiveRefundAmount,
        ] = DB::transaction(function () use (
            $invoice,
            $amount,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $requestToken,
            $settlementKey,
            $refundInstallment,
            $skipStripeRefund,
            $itemIds,
            $plannedTaxLines,
            $refundAmount,
        ): array {
            if ($invoice->case_id !== null) {
                ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
            }

            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($settlementKey !== null) {
                $existingBySettlement = CreditNote::query()->where('settlement_key', $settlementKey)->first();

                if ($existingBySettlement !== null) {
                    return [
                        'creditNote' => $existingBySettlement,
                        'attempt' => null,
                        'isRetry' => false,
                        'hasStripe' => false,
                        'createdNow' => false,
                        'skipRemainingStripe' => false,
                        'effectiveRefundAmount' => $existingBySettlement->effectiveRefundAmount(),
                    ];
                }
            }

            $existingAttempt = CreditNoteRefundAttempt::query()
                ->where('request_token', $requestToken)
                ->lockForUpdate()
                ->first();

            if ($existingAttempt !== null) {
                if ($existingAttempt->invoice_id !== $locked->id
                    || (int) $existingAttempt->amount !== $amount
                    || ! self::matchesAttemptRefund($existingAttempt, $amount, $refundAmount)
                    || $existingAttempt->refund_installment_id !== $refundInstallment?->id
                    || ! self::sameItemSelection($existingAttempt->credited_item_ids, $itemIds)) {
                    throw ValidationException::withMessages([
                        'amount' => $existingAttempt->status === 'pending'
                            ? __('payments.creditNotePendingMismatch', ['amount' => $existingAttempt->effectiveRefundAmount() / 100])
                            : __('payments.creditNoteTokenMismatch'),
                    ]);
                }

                if ($existingAttempt->status === 'completed' && $existingAttempt->credit_note_id !== null) {
                    $existingNote = CreditNote::query()->find($existingAttempt->credit_note_id);

                    if ($existingNote !== null) {
                        return [
                            'creditNote' => $existingNote,
                            'attempt' => null,
                            'isRetry' => false,
                            'hasStripe' => false,
                            'createdNow' => false,
                            'skipRemainingStripe' => false,
                            'effectiveRefundAmount' => $existingNote->effectiveRefundAmount(),
                        ];
                    }
                }

                return [
                    'creditNote' => null,
                    'attempt' => $existingAttempt,
                    'isRetry' => true,
                    'hasStripe' => true,
                    'createdNow' => false,
                    'skipRemainingStripe' => $skipStripeRefund,
                    'effectiveRefundAmount' => $existingAttempt->effectiveRefundAmount(),
                ];
            }

            self::ensureNotOffset($locked);

            $installments = $locked->installments()->with(['stripeCheckoutSettlements', 'plan.case'])->orderBy('id')->lockForUpdate()->get();
            $hasFrozenVat = $locked->vat_mode !== null || (is_array($locked->tax_lines) && $locked->tax_lines !== []);

            [$isCancelledOrder, $effectiveRefundAmount] = self::resolveCreditAndRefundAmounts(
                $locked,
                $installments,
                $amount,
                $refundAmount,
                $refundInstallment,
                $settlementKey,
                $itemIds,
            );

            if (! $hasFrozenVat && $installments->contains(fn (PaymentInstallment $row) => $row->hasUnclearQuote())) {
                throw ValidationException::withMessages(['amount' => __('payments.unclearQuoteNotIssuable')]);
            }

            $locked->loadMissing(['items.installment', 'installments.plan.case']);
            $invoiceFigures = InvoiceFigures::forInvoice($locked);
            $existingCreditNotes = $locked->creditNotes()->get();

            if ($existingCreditNotes->contains(fn (CreditNote $note) => $note->isImported())) {
                throw ValidationException::withMessages([
                    'amount' => self::importedPaperBlocksOwnMessage($locked),
                ]);
            }

            $otherPendingAttempts = CreditNoteRefundAttempt::query()
                ->where('invoice_id', $locked->id)
                ->where('status', 'pending')
                ->where('request_token', '!=', $requestToken)
                ->lockForUpdate()
                ->get();

            $alreadyCreditedAmount = (int) $existingCreditNotes->sum('amount');
            $alreadyRefundedAmount = (int) $existingCreditNotes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());
            $reservedCreditOnInvoice = (int) $otherPendingAttempts->sum('amount');
            $reservedRefundOnInvoice = (int) $otherPendingAttempts->sum(fn (CreditNoteRefundAttempt $pending) => $pending->effectiveRefundAmount());
            $invoiceGross = (int) $installments->sum('amount');
            $grossRemaining = $invoiceGross - $alreadyCreditedAmount - $reservedCreditOnInvoice;
            $cashRemaining = (int) $installments->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount()) - $alreadyRefundedAmount - $reservedRefundOnInvoice;

            $isCompletingInvoiceCredit = $amount === $grossRemaining
                && $reservedCreditOnInvoice === 0
                && ($alreadyCreditedAmount + $amount) === $invoiceGross;

            $hasMixedVat = count($invoiceFigures->rates) > 1;
            $hasUnallocatedCredit = $existingCreditNotes->contains(fn (CreditNote $note) => $note->credited_item_ids === null);

            if ($hasMixedVat && $existingCreditNotes->isNotEmpty()) {
                $this->assertPriorTaxLinesProvable($locked, $existingCreditNotes);
            }

            if ($isCancelledOrder) {
                if ($hasMixedVat && $hasUnallocatedCredit && $itemIds !== null && $effectiveRefundAmount > 0) {
                    throw ValidationException::withMessages([
                        'positions' => __('payments.creditNoteUnallocatedRemainderOnly'),
                    ]);
                }
            } elseif ($hasMixedVat && ($locked->paidAmount() < $invoiceFigures->gross && ! $isCompletingInvoiceCredit
                || self::hasSettledPlanRetention($locked, $existingCreditNotes))) {
                throw ValidationException::withMessages([
                    $itemIds === null ? 'amount' : 'positions' => self::mixedVatBlockedMessage($locked, $existingCreditNotes),
                ]);
            }

            if ($itemIds !== null && $refundInstallment === null) {
                if ($isCancelledOrder && $effectiveRefundAmount === 0) {
                    $itemRemaining = self::remainingGrossForItemGroup(
                        $locked,
                        $existingCreditNotes,
                        $otherPendingAttempts,
                        [],
                        $itemIds,
                    );

                    if ($amount > $itemRemaining) {
                        throw ValidationException::withMessages([
                            'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $itemRemaining) / 100]),
                        ]);
                    }
                } else {
                    $alreadyCreditedItemIds = $existingCreditNotes
                        ->flatMap(fn (CreditNote $note) => is_array($note->credited_item_ids) ? $note->credited_item_ids : [])
                        ->merge($otherPendingAttempts->flatMap(fn (CreditNoteRefundAttempt $pending) => is_array($pending->credited_item_ids) ? $pending->credited_item_ids : []))
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->all();

                    if (array_intersect($itemIds, $alreadyCreditedItemIds) !== []) {
                        throw ValidationException::withMessages([
                            'positions' => __('payments.creditNoteItemAlreadyCredited'),
                        ]);
                    }
                }
            }

            if ($refundInstallment !== null) {
                $cap = InvoiceFigures::installmentSettlementCap(
                    $locked,
                    $refundInstallment,
                    $existingCreditNotes,
                    $otherPendingAttempts,
                );

                if ($effectiveRefundAmount > $cap['maxRefundDelta']) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $cap['maxRefundDelta']) / 100]),
                    ]);
                }

                if ($amount > $cap['maxCreditDelta']) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $cap['maxCreditDelta']) / 100]),
                    ]);
                }
            }

            if ($amount > $grossRemaining) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $grossRemaining) / 100]),
                ]);
            }

            if ($effectiveRefundAmount > $cashRemaining) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $cashRemaining) / 100]),
                ]);
            }

            $locked->setRelation('installments', $installments);
            $locked->setRelation('creditNotes', $existingCreditNotes);

            $creditNoteItemIds = self::resolveCreditNoteItemIds(
                $locked,
                $installments,
                $existingCreditNotes,
                $otherPendingAttempts,
                [],
                $isCancelledOrder,
                $refundInstallment,
                $itemIds,
                $amount,
                $effectiveRefundAmount,
            );

            if ($effectiveRefundAmount === 0 && $refundInstallment === null && $installments->count() > 1 && $creditNoteItemIds === null) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $locked->openFreeUnpaidAmount()) / 100]),
                ]);
            }

            $computedFigures = self::resolvePlannedFigures(
                $locked,
                $existingCreditNotes,
                $otherPendingAttempts,
                [],
                $isCancelledOrder,
                $refundInstallment,
                $creditNoteItemIds,
                $amount,
                $effectiveRefundAmount,
            );

            if ($hasMixedVat) {
                $this->assertPriorTaxLinesProvable($locked, $existingCreditNotes, $computedFigures);
            }

            $effectiveTaxLines = $plannedTaxLines ?? $computedFigures->rates;

            $stripeRefundSkipped = $effectiveRefundAmount > 0
                && $skipStripeRefund
                && $installments->contains(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled());

            [$steps, $hasStripe] = ($effectiveRefundAmount === 0 || $skipStripeRefund)
                ? [[], false]
                : $this->planSteps(
                    $installments,
                    $refundInstallment,
                    $effectiveRefundAmount,
                    $requestToken,
                    $otherPendingAttempts,
                );

            if ($steps === []) {
                $note = $this->createCreditNote(
                    $locked,
                    $amount,
                    $reason,
                    $actor,
                    $issuedOn,
                    $intro,
                    $outro,
                    $template,
                    $settlementKey,
                    refundIds: [],
                    refundedAmount: 0,
                    hasStripe: $hasStripe,
                    stripeRefundSkipped: $stripeRefundSkipped,
                    creditedItemIds: $creditNoteItemIds,
                    plannedTaxLines: $effectiveTaxLines,
                    refundAmount: $effectiveRefundAmount,
                );

                CreditNoteRefundAttempt::query()->create([
                    'request_token' => $requestToken,
                    'invoice_id' => $locked->id,
                    'credit_note_id' => $note->id,
                    'refund_installment_id' => $refundInstallment?->id,
                    'amount' => $amount,
                    'refund_amount' => $effectiveRefundAmount,
                    'credited_item_ids' => $itemIds,
                    'status' => 'completed',
                    'steps' => [],
                ]);

                return [
                    'creditNote' => $note,
                    'attempt' => null,
                    'isRetry' => false,
                    'hasStripe' => $hasStripe,
                    'createdNow' => true,
                    'skipRemainingStripe' => false,
                    'effectiveRefundAmount' => $effectiveRefundAmount,
                ];
            }

            foreach ($steps as $planned) {
                if (PaymentSettings::stripeSecretKeyForSession($planned['session_id'] ?? null) === null) {
                    throw ValidationException::withMessages(['amount' => __('payments.creditNoteStripeModeMismatch')]);
                }
            }

            $attempt = CreditNoteRefundAttempt::query()->create([
                'request_token' => $requestToken,
                'invoice_id' => $locked->id,
                'refund_installment_id' => $refundInstallment?->id,
                'amount' => $amount,
                'refund_amount' => $effectiveRefundAmount,
                'credited_item_ids' => $itemIds,
                'status' => 'pending',
                'steps' => $steps,
            ]);

            return [
                'creditNote' => null,
                'attempt' => $attempt,
                'isRetry' => false,
                'hasStripe' => true,
                'createdNow' => false,
                'skipRemainingStripe' => false,
                'effectiveRefundAmount' => $effectiveRefundAmount,
            ];
        }, 3);

        if ($completedNote !== null) {
            if ($createdNow) {
                RenderCreditNoteJob::dispatch($completedNote);
            }

            return $completedNote;
        }

        if ($skipRemainingStripe) {
            $allSteps = $attempt->steps ?? [];
            $succeededSteps = array_values(array_filter(
                $allSteps,
                fn (array $row): bool => ($row['status'] ?? 'pending') === 'succeeded' && filled($row['stripe_refund_id'] ?? null),
            ));
            $hasSkippedSteps = count($succeededSteps) < count($allSteps);

            return $this->finalizeAttempt(
                $invoice,
                $attempt,
                $succeededSteps,
                $amount,
                $reason,
                $actor,
                $issuedOn,
                $intro,
                $outro,
                $template,
                $settlementKey,
                $hasStripe,
                creditedItemIds: $itemIds,
                plannedTaxLines: $plannedTaxLines,
                stripeRefundSkipped: $hasSkippedSteps,
                refundAmount: $effectiveRefundAmount,
            );
        }

        // Phase 2: Stripe calls run OUTSIDE any DB transaction so each confirmed
        // refund ID is persisted immediately and survives any later failure.
        $steps = $this->executeStripeSteps(
            $invoice,
            $attempt,
            $isRetry,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $settlementKey,
        );

        // Phase 3: Finalize CreditNote, allocate number, and increment settlement
        // refunded_amount atomically once every Stripe refund step succeeded.
        return $this->finalizeAttempt(
            $invoice,
            $attempt,
            $steps,
            $amount,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $settlementKey,
            $hasStripe,
            creditedItemIds: $itemIds,
            plannedTaxLines: $plannedTaxLines,
            refundAmount: $effectiveRefundAmount,
        );
    }

    /** @param  list<int>|null  $itemIds */
    private function findCompletedReplay(
        Invoice $invoice,
        string $requestToken,
        int $amount,
        ?string $settlementKey,
        ?PaymentInstallment $refundInstallment,
        ?array $itemIds,
        ?int $refundAmount = null,
    ): ?CreditNote {
        if ($settlementKey !== null) {
            $existingBySettlement = CreditNote::query()->where('settlement_key', $settlementKey)->first();

            if ($existingBySettlement !== null) {
                return $existingBySettlement;
            }
        }

        $existingAttempt = CreditNoteRefundAttempt::query()
            ->where('request_token', $requestToken)
            ->where('status', 'completed')
            ->first();

        if ($existingAttempt === null) {
            return null;
        }

        if ($existingAttempt->invoice_id !== $invoice->id
            || (int) $existingAttempt->amount !== $amount
            || ! self::matchesAttemptRefund($existingAttempt, $amount, $refundAmount)
            || $existingAttempt->refund_installment_id !== $refundInstallment?->id
            || ! self::sameItemSelection($existingAttempt->credited_item_ids, $itemIds)) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteTokenMismatch')]);
        }

        return $existingAttempt->credit_note_id === null
            ? null
            : CreditNote::query()->find($existingAttempt->credit_note_id);
    }

    /** @param  list<int>|null  $itemIds */
    private function reconcilePendingAttempts(
        Invoice $invoice,
        string $requestToken,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
        ?PaymentInstallment $refundInstallment,
        ?array $itemIds,
        bool $skipStripeRefund = false,
        ?int $refundAmount = null,
    ): ?CreditNote {
        $pendingAttempts = CreditNoteRefundAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        if ($pendingAttempts->isEmpty()) {
            return null;
        }

        /** @var array<string, StripeClient> $clients */
        $clients = [];
        $matchedNote = null;

        foreach ($pendingAttempts as $pending) {
            $sameToken = $pending->request_token === $requestToken;
            $sameRequest = $sameToken
                && (int) $pending->amount === $amount
                && self::matchesAttemptRefund($pending, $amount, $refundAmount)
                && $pending->refund_installment_id === $refundInstallment?->id
                && self::sameItemSelection($pending->credited_item_ids, $itemIds);

            // When resuming the exact same attempt with without_stripe_refund = true,
            // never call Stripe: Phase 1 finalizes the already-succeeded steps and
            // marks the remaining balance as skipped.
            if ($sameRequest && $skipStripeRefund) {
                continue;
            }

            $steps = $pending->steps ?? [];
            $stepsChanged = false;

            foreach ($steps as $index => $step) {
                if (($step['status'] ?? 'pending') === 'succeeded' && filled($step['stripe_refund_id'] ?? null)) {
                    continue;
                }

                $client = $this->stripeClientForStep($step, $clients);

                $existingRefundId = $this->findExistingStripeRefund($client, $step['payment_intent_id'], $step['step_key']);

                if ($existingRefundId !== null) {
                    $steps[$index]['status'] = 'succeeded';
                    $steps[$index]['stripe_refund_id'] = $existingRefundId;
                    $stepsChanged = true;
                }
            }

            if ($stepsChanged) {
                $pending->forceFill(['steps' => $steps])->save();
            }

            $succeededSteps = array_values(array_filter(
                $steps,
                fn (array $row): bool => ($row['status'] ?? 'pending') === 'succeeded' && filled($row['stripe_refund_id'] ?? null),
            ));
            $hasPendingSteps = count($succeededSteps) < count($steps);

            if ($succeededSteps === []) {
                if ($sameToken && ! $sameRequest) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.creditNotePendingMismatch', ['amount' => $pending->effectiveRefundAmount() / 100]),
                    ]);
                }

                $pending->delete();

                continue;
            }

            if (! $hasPendingSteps) {
                if ($sameRequest) {
                    $matchedNote = $this->finalizeAttempt(
                        $invoice,
                        $pending,
                        $steps,
                        $amount,
                        $reason,
                        $actor,
                        $issuedOn,
                        $intro,
                        $outro,
                        $template,
                        $settlementKey,
                        hasStripe: true,
                        creditedItemIds: $pending->credited_item_ids,
                        refundAmount: $pending->effectiveRefundAmount(),
                    );

                    continue;
                }

                $isSettle = str_starts_with($pending->request_token, 'settle:');
                $this->finalizeAttempt(
                    $invoice,
                    $pending,
                    $steps,
                    (int) $pending->amount,
                    $isSettle ? __('payments.settleCreditReason') : __('payments.creditNoteReconciledReason'),
                    actor: null,
                    issuedOn: null,
                    intro: null,
                    outro: null,
                    template: $template,
                    settlementKey: $isSettle ? $pending->request_token : null,
                    hasStripe: true,
                    creditedItemIds: $pending->credited_item_ids,
                    refundAmount: $pending->effectiveRefundAmount(),
                );

                if ($sameToken) {
                    throw ValidationException::withMessages(['amount' => __('payments.creditNoteTokenMismatch')]);
                }

                continue;
            }

            if ($sameRequest) {
                continue;
            }

            $succeededAmount = array_sum(array_map(fn (array $row): int => (int) $row['amount'], $succeededSteps));
            $unpaidPortion = max(0, (int) $pending->amount - $pending->effectiveRefundAmount());
            $partialCreditAmount = $unpaidPortion + $succeededAmount;
            $isSettle = str_starts_with($pending->request_token, 'settle:');
            $partialItemIds = $isSettle && is_array($pending->credited_item_ids) && count($pending->credited_item_ids) === 1
                ? array_values(array_map('intval', $pending->credited_item_ids))
                : null;
            $partialNote = $this->finalizeAttempt(
                $invoice,
                $pending,
                $succeededSteps,
                $partialCreditAmount,
                $isSettle ? __('payments.settleCreditReason') : __('payments.creditNoteReconciledReason'),
                actor: null,
                issuedOn: null,
                intro: null,
                outro: null,
                template: $template,
                settlementKey: $isSettle ? $pending->request_token : null,
                hasStripe: true,
                creditedItemIds: $partialItemIds,
                refundAmount: $succeededAmount,
                attemptItemIds: $partialItemIds,
                updateAttemptItemIds: true,
            );

            if ($sameToken) {
                if ($amount === $partialCreditAmount
                    && ($refundAmount ?? $amount) === $succeededAmount
                    && $pending->refund_installment_id === $refundInstallment?->id
                    && $itemIds === null) {
                    $matchedNote = $partialNote;

                    continue;
                }

                throw ValidationException::withMessages(['amount' => __('payments.creditNoteTokenMismatch')]);
            }
        }

        return $matchedNote;
    }

    /**
     * @param  list<array{settlement_id: int, payment_intent_id: string, amount: int, step_key: string, status: string, stripe_refund_id: ?string}>  $steps
     * @param  list<int>|null  $creditedItemIds
     * @param  list<array{rate: int, net: int, vat: int}>|null  $plannedTaxLines
     * @param  list<int>|null  $attemptItemIds
     */
    private function finalizeAttempt(
        Invoice $invoice,
        CreditNoteRefundAttempt $attempt,
        array $steps,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
        bool $hasStripe,
        ?array $creditedItemIds = null,
        ?array $plannedTaxLines = null,
        bool $stripeRefundSkipped = false,
        ?int $refundAmount = null,
        ?array $attemptItemIds = null,
        bool $updateAttemptItemIds = false,
    ): CreditNote {
        for ($try = 1; ; $try++) {
            try {
                [$creditNote, $createdNow] = DB::transaction(function () use (
                    $invoice,
                    $attempt,
                    $steps,
                    $amount,
                    $reason,
                    $actor,
                    $issuedOn,
                    $intro,
                    $outro,
                    $template,
                    $settlementKey,
                    $hasStripe,
                    $creditedItemIds,
                    $plannedTaxLines,
                    $stripeRefundSkipped,
                    $refundAmount,
                    $attemptItemIds,
                    $updateAttemptItemIds,
                ): array {
                    if ($invoice->case_id !== null) {
                        ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
                    }

                    $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                    $lockedAttempt = CreditNoteRefundAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();

                    if ($lockedAttempt->status === 'completed' && $lockedAttempt->credit_note_id !== null) {
                        return [CreditNote::query()->findOrFail($lockedAttempt->credit_note_id), false];
                    }

                    $ids = [];
                    $refunded = 0;

                    foreach ($steps as $step) {
                        $settlement = StripeCheckoutSettlement::query()
                            ->whereKey($step['settlement_id'])
                            ->lockForUpdate()
                            ->first();

                        if ($settlement !== null) {
                            $settlement->increment('refunded_amount', (int) $step['amount']);
                        }

                        $ids[] = (string) $step['stripe_refund_id'];
                        $refunded += (int) $step['amount'];
                    }

                    $effectiveRefund = $refundAmount ?? $lockedAttempt->effectiveRefundAmount();

                    $resolvedCreditItemIds = $creditedItemIds;
                    $resolvedTaxLines = $plannedTaxLines;

                    if ($resolvedCreditItemIds === null) {
                        $locked->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes', 'case.primaryShoot']);
                        $otherPending = CreditNoteRefundAttempt::query()
                            ->where('invoice_id', $locked->id)
                            ->where('status', 'pending')
                            ->whereKeyNot($lockedAttempt->id)
                            ->get();
                        $refundInst = $lockedAttempt->refund_installment_id !== null
                            ? $locked->installments->firstWhere('id', $lockedAttempt->refund_installment_id)
                            : null;
                        $isCancelled = $settlementKey !== null || $locked->isOrderCancelled();
                        $resolvedCreditItemIds = self::resolveCreditNoteItemIds(
                            $locked,
                            $locked->installments,
                            $locked->creditNotes,
                            $otherPending,
                            [],
                            $isCancelled,
                            $refundInst,
                            null,
                            $amount,
                            $effectiveRefund,
                        );

                        if ($resolvedTaxLines === null && $resolvedCreditItemIds === null && $isCancelled && $effectiveRefund > 0 && $locked->openFreeUnpaidAmount() > 0) {
                            $resolvedTaxLines = self::resolvePlannedFigures(
                                $locked,
                                $locked->creditNotes,
                                $otherPending,
                                [],
                                true,
                                $refundInst,
                                null,
                                $amount,
                                $effectiveRefund,
                            )->rates;
                        }
                    }

                    $creditNote = $this->createCreditNote(
                        $locked,
                        $amount,
                        $reason,
                        $actor,
                        $issuedOn,
                        $intro,
                        $outro,
                        $template,
                        $settlementKey,
                        refundIds: $ids,
                        refundedAmount: $refunded,
                        hasStripe: $hasStripe,
                        stripeRefundSkipped: $stripeRefundSkipped,
                        creditedItemIds: $resolvedCreditItemIds,
                        plannedTaxLines: $resolvedTaxLines,
                        refundAmount: $effectiveRefund,
                    );

                    $lockedAttempt->forceFill([
                        'status' => 'completed',
                        'amount' => $amount,
                        'refund_amount' => $effectiveRefund,
                        'credited_item_ids' => $updateAttemptItemIds ? $attemptItemIds : $lockedAttempt->credited_item_ids,
                        'credit_note_id' => $creditNote->id,
                        'steps' => $steps,
                    ])->save();

                    return [$creditNote, true];
                }, 3);

                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 5 || ! str_contains($e->getMessage(), 'quote_number_counters_tenant_id_document_type_year_counter')) {
                    throw $e;
                }
            }
        }

        if ($createdNow) {
            RenderCreditNoteJob::dispatch($creditNote);
        }

        return $creditNote;
    }

    /**
     * @param  list<string>  $refundIds
     * @param  list<int>|null  $creditedItemIds
     * @param  list<array{rate: int, net: int, vat: int}>|null  $plannedTaxLines
     */
    private function createCreditNote(
        Invoice $locked,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
        array $refundIds,
        int $refundedAmount,
        bool $hasStripe,
        bool $stripeRefundSkipped = false,
        ?array $creditedItemIds = null,
        ?array $plannedTaxLines = null,
        ?int $refundAmount = null,
    ): CreditNote {
        $locked->loadMissing(['items.installment', 'installments.plan.case']);
        $locked->load('creditNotes');

        if ($plannedTaxLines !== null
            && $plannedTaxLines !== []
            && (array_sum(array_column($plannedTaxLines, 'net')) + array_sum(array_column($plannedTaxLines, 'vat'))) === $amount) {
            $taxLines = $plannedTaxLines;
        } else {
            $provisional = (new CreditNote([
                'amount' => $amount,
                'credited_item_ids' => $creditedItemIds,
            ]))->setRelation('invoice', $locked);
            $taxLines = InvoiceFigures::forCreditNote($provisional)->rates;
        }

        $number = ($this->allocate)(documentType: DocumentType::CreditNote)['number'];

        $creditNote = $locked->creditNotes()->create([
            'number' => $number,
            'issued_at' => $issuedOn === null ? now() : now()->setDateFrom($issuedOn),
            'amount' => $amount,
            'refund_amount' => $refundAmount ?? $amount,
            'credited_item_ids' => $creditedItemIds,
            'tax_lines' => $taxLines,
            'reason' => $reason,
            'intro' => $intro,
            'outro' => $outro,
            'template_id' => $template?->id,
            'stripe_refund_id' => $refundIds !== [] ? implode(',', $refundIds) : null,
            'settlement_key' => $settlementKey,
            'stripe_refund_skipped_at' => $stripeRefundSkipped ? now() : null,
            'stripe_refund_skipped_by' => $stripeRefundSkipped ? $actor?->id : null,
        ]);

        $locked->load('creditNotes');

        foreach (InvoiceFigures::creditRows($locked, $locked->creditNotes->find($creditNote->id)) as $row) {
            $creditNote->lines()->create($row);
        }

        $locked->unsetRelation('creditNotes');

        AuditLogger::record(
            event: 'payments.credit_note.issued',
            actor: $actor,
            context: array_filter([
                'number' => $number,
                'invoice_number' => $locked->number,
                'amount' => $amount,
                'credited_item_ids' => $creditedItemIds,
                'reason' => $reason,
                'stripe_refunded' => $hasStripe ? $refundedAmount : null,
                'stripe_refund_skipped' => $stripeRefundSkipped ? true : null,
            ], fn (mixed $value) => $value !== null),
            subject: $creditNote->public_id,
            projectId: $locked->case_id,
        );

        return $creditNote;
    }

    /**
     * Available Stripe refund balance across applied settlements on $invoice,
     * deducting already-refunded amounts and reservations held by $otherPendingAttempts.
     *
     * @param  Collection<int, CreditNoteRefundAttempt>  $otherPendingAttempts
     */
    public static function stripeRefundableAmount(Invoice $invoice, Collection $otherPendingAttempts): int
    {
        $invoice->loadMissing('installments.stripeCheckoutSettlements');
        $reservedBySettlement = self::reservedBySettlement($otherPendingAttempts);

        return (int) $invoice->installments
            ->filter(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled())
            ->sum(fn (PaymentInstallment $row) => $row->stripeCheckoutSettlements
                ->where('applied', true)
                ->sum(fn (StripeCheckoutSettlement $settlement) => max(
                    0,
                    (int) ($settlement->amount ?? $row->paid_amount)
                        - (int) $settlement->refunded_amount
                        - ($reservedBySettlement[$settlement->id] ?? 0),
                )));
    }

    /**
     * @param  Collection<int, CreditNoteRefundAttempt>  $pendingAttempts
     * @return array<int, int>
     */
    private static function reservedBySettlement(Collection $pendingAttempts): array
    {
        $reserved = [];

        foreach ($pendingAttempts as $pending) {
            foreach ($pending->steps ?? [] as $step) {
                $sid = (int) ($step['settlement_id'] ?? 0);
                $reserved[$sid] = ($reserved[$sid] ?? 0) + (int) ($step['amount'] ?? 0);
            }
        }

        return $reserved;
    }

    /**
     * Plans up to $amount across every applied Stripe Checkout settlement on
     * the target installment(s) that still has unrefunded, unreserved balance.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  Collection<int, CreditNoteRefundAttempt>  $otherPendingAttempts
     * @return array{0: list<array{settlement_id: int, payment_intent_id: string, amount: int, step_key: string, status: string, stripe_refund_id: ?string}>, 1: bool}
     */
    private function planSteps(
        Collection $installments,
        ?PaymentInstallment $refundInstallment,
        int $amount,
        string $requestToken,
        Collection $otherPendingAttempts,
        bool $lock = true,
    ): array {
        $targets = $refundInstallment !== null
            ? collect([$installments->firstWhere('id', $refundInstallment->id)])->filter()
            : $installments;

        $targets = $targets->filter(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled())->keyBy('id');

        if ($targets->isEmpty()) {
            return [[], false];
        }

        $reservedBySettlement = self::reservedBySettlement($otherPendingAttempts);

        $settlements = StripeCheckoutSettlement::query()
            ->whereIn('payment_installment_id', $targets->keys()->all())
            ->where('applied', true)
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();

        $raw = [];
        $remaining = $amount;

        foreach ($settlements as $settlement) {
            if ($remaining <= 0) {
                break;
            }

            $installment = $targets->get($settlement->payment_installment_id);
            $cap = (int) ($settlement->amount ?? $installment?->paid_amount ?? 0);
            $available = max(0, $cap - (int) $settlement->refunded_amount - ($reservedBySettlement[$settlement->id] ?? 0));

            if ($available <= 0) {
                continue;
            }

            $intent = $settlement->payment_intent_id ?: $installment?->payment_reference;

            if (! is_string($intent) || $intent === '') {
                throw ValidationException::withMessages(['amount' => __('payments.creditNoteNoStripePayment')]);
            }

            $chunk = min($remaining, $available);
            $raw[] = [
                'settlement_id' => $settlement->id,
                'session_id' => $settlement->session_id,
                'payment_intent_id' => $intent,
                'amount' => $chunk,
            ];
            $remaining -= $chunk;
        }

        if ($raw === []) {
            return [[], true];
        }

        $steps = [];

        foreach ($raw as $entry) {
            $stepKey = count($raw) === 1 ? $requestToken : "{$requestToken}:{$entry['settlement_id']}";
            $steps[] = [
                'settlement_id' => $entry['settlement_id'],
                'session_id' => $entry['session_id'],
                'payment_intent_id' => $entry['payment_intent_id'],
                'amount' => $entry['amount'],
                'step_key' => $stepKey,
                'status' => 'pending',
                'stripe_refund_id' => null,
            ];
        }

        return [$steps, true];
    }

    /**
     * @return list<array{settlement_id: int, payment_intent_id: string, amount: int, step_key: string, status: string, stripe_refund_id: ?string}>
     */
    private function executeStripeSteps(
        Invoice $invoice,
        CreditNoteRefundAttempt $attempt,
        bool $isRetry,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
    ): array {
        $steps = $attempt->steps ?? [];
        $hasPending = false;

        foreach ($steps as $step) {
            if (($step['status'] ?? 'pending') !== 'succeeded' || ! filled($step['stripe_refund_id'] ?? null)) {
                $hasPending = true;
                break;
            }
        }

        if (! $hasPending) {
            return $steps;
        }

        /** @var array<string, StripeClient> $clients */
        $clients = [];

        foreach ($steps as $index => $step) {
            if (($step['status'] ?? 'pending') === 'succeeded' && filled($step['stripe_refund_id'] ?? null)) {
                continue;
            }

            $client = $this->stripeClientForStep($step, $clients);

            if ($isRetry) {
                $existingRefundId = $this->findExistingStripeRefund($client, $step['payment_intent_id'], $step['step_key']);

                if ($existingRefundId !== null) {
                    $steps[$index]['status'] = 'succeeded';
                    $steps[$index]['stripe_refund_id'] = $existingRefundId;
                    $attempt->forceFill(['steps' => $steps])->save();

                    continue;
                }
            }

            try {
                $refund = $client->refunds->create([
                    'payment_intent' => $step['payment_intent_id'],
                    'amount' => $step['amount'],
                    'metadata' => ['auri_refund_key' => $step['step_key']],
                ], [
                    'idempotency_key' => $step['step_key'],
                ]);
            } catch (CardException|InvalidRequestException|AuthenticationException|PermissionException $e) {
                $succeededSteps = array_values(array_filter(
                    $steps,
                    fn (array $row): bool => ($row['status'] ?? 'pending') === 'succeeded' && filled($row['stripe_refund_id'] ?? null),
                ));

                if ($succeededSteps === []) {
                    $attempt->delete();

                    if ($e instanceof InvalidRequestException && $e->getStripeCode() === 'charge_already_refunded') {
                        throw ValidationException::withMessages([
                            'amount' => __('payments.creditNoteAlreadyRefundedAtStripe'),
                        ]);
                    }

                    if ($e instanceof InvalidRequestException || $e instanceof AuthenticationException || $e instanceof PermissionException) {
                        report($e);

                        throw ValidationException::withMessages([
                            'amount' => __('payments.creditNoteStripeFailed'),
                        ]);
                    }

                    throw $e;
                }

                $succeededAmount = array_sum(array_map(fn (array $row): int => (int) $row['amount'], $succeededSteps));
                $unpaidPortion = max(0, (int) $attempt->amount - $attempt->effectiveRefundAmount());
                $partialCreditAmount = $unpaidPortion + $succeededAmount;
                $partialItemIds = $settlementKey !== null
                    && is_array($attempt->credited_item_ids)
                    && count($attempt->credited_item_ids) === 1
                    ? array_values(array_map('intval', $attempt->credited_item_ids))
                    : null;
                $partialNote = $this->finalizeAttempt(
                    $invoice,
                    $attempt,
                    $succeededSteps,
                    $partialCreditAmount,
                    $reason,
                    $actor,
                    $issuedOn,
                    $intro,
                    $outro,
                    $template,
                    $settlementKey,
                    hasStripe: true,
                    creditedItemIds: $partialItemIds,
                    refundAmount: $succeededAmount,
                );

                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNotePartialRefunded', [
                        'amount' => $succeededAmount / 100,
                        'number' => $partialNote->number,
                    ]),
                ]);
            } catch (ExceptionInterface $e) {
                report($e);

                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteStripeFailed'),
                ]);
            }

            $steps[$index]['status'] = 'succeeded';
            $steps[$index]['stripe_refund_id'] = $refund->id;
            $attempt->forceFill(['steps' => $steps])->save();
        }

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, StripeClient>  $clients
     */
    private function stripeClientForStep(array $step, array &$clients): StripeClient
    {
        $sessionId = is_string($step['session_id'] ?? null)
            ? $step['session_id']
            : (isset($step['settlement_id'])
                ? StripeCheckoutSettlement::query()->whereKey((int) $step['settlement_id'])->value('session_id')
                : null);

        $secret = PaymentSettings::stripeSecretKeyForSession(is_string($sessionId) ? $sessionId : null);

        if ($secret === null) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteStripeModeMismatch')]);
        }

        return $clients[$secret] ??= new StripeClient($secret);
    }

    private function findExistingStripeRefund(StripeClient $client, string $paymentIntentId, string $stepKey): ?string
    {
        $startingAfter = null;

        try {
            while (true) {
                $params = ['payment_intent' => $paymentIntentId, 'limit' => 100];

                if ($startingAfter !== null) {
                    $params['starting_after'] = $startingAfter;
                }

                $page = $client->refunds->all($params);
                $items = $page->data ?? [];

                foreach ($items as $refund) {
                    $key = $refund->metadata['auri_refund_key'] ?? null;

                    if ($key === $stepKey && ! in_array($refund->status ?? null, ['failed', 'canceled'], true)) {
                        return (string) $refund->id;
                    }
                }

                if (! ($page->has_more ?? false) || $items === []) {
                    return null;
                }

                $lastId = (string) end($items)->id;

                if ($lastId === '' || $lastId === $startingAfter) {
                    return null;
                }

                $startingAfter = $lastId;
            }
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['amount' => __('payments.creditNoteRefundReconcileFailed')]);
        }
    }
}
