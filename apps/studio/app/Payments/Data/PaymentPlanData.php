<?php

namespace App\Payments\Data;

use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\PaymentLedger;
use App\Payments\Support\QuotePayments;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\Optional;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class PaymentPlanData extends Data
{
    /**
     * @param  list<PaymentInstallmentData>  $installments
     * @param  list<QuotePaymentHintData>  $hints
     * @param  list<QuoteOfferData>  $offers
     */
    public function __construct(
        public string $id,
        public int $total,
        // total less every already-paid installment — the "4.080 € offen"
        // chip in mockup 04-auftrag's Zahlungen card. Sent resolved rather
        // than left for the client to sum, the same reasoning Quote's own
        // data classes already send lineTotal and net.
        public int $openTotal,
        // T-07's Verwendungszweck — the Invoice-type document number
        // CreatePaymentPlan allocates once, at creation (T-04's numbering).
        // Null for a plan created before this story's action ran.
        public ?string $reference,
        // #418: closed. The dialog is gone once this is set, and so is every
        // action that would move money on the plan.
        public ?string $settledOn,
        public array $installments,
        // AURIC-444: only filled for the screens that act on them.
        public array $hints = [],
        public array $offers = [],
        public bool $takesNewRates = true,
        /** @var list<array{quoteId: string, number: ?string, amount: int, count: int}> */
        public array $waivableQuotes = [],
        /** @var list<array{id: string, number: ?string, gross: int}> */
        public array $acceptedQuotes = [],
        /** @var list<array{invoiceNumber: string, amount: int}> */
        #[Optional]
        public array $openFreeInvoices = [],
        public int $paidTotal = 0,
        public int $paidShare = 0,
    ) {}

    public static function fromModel(PaymentPlan $plan, bool $hints = false): self
    {
        if ($plan->exists) {
            $plan->loadMissing(['installments.invoice.creditNotes', 'installments.invoice.items', 'installments.invoice.installments']);
        }

        $installments = $plan->installments;
        // Each quote's rates are named among themselves, so that rates added
        // for a second quote rename none of the first's.
        $labels = [];

        foreach ($installments->groupBy(fn (PaymentInstallment $row) => $row->quoteGroupKey()) as $group) {
            // #408: a cancelled row is paperwork, not a stage of the plan, so it
            // is not counted — a Storno must not rename the rows around it.
            $count = $group->reject->isCancelled()->count();
            // A cancelled row holds no place, so its replacement is named like it.
            $place = 0;

            foreach ($group as $row) {
                // Q-11: the stage's own wording where the quote carried one.
                // The derivation below only ever produced three words, and a
                // sentence somebody wrote is not one of them.
                $labels[$row->id] = $row->title ?? self::labelFor($place, $count);
                $place += $row->isCancelled() ? 0 : 1;
            }
        }

        $items = $installments->values()
            ->map(fn (PaymentInstallment $row) => PaymentInstallmentData::fromModel($row, $labels[$row->id]))
            ->all();

        // #414: what is still owed after payments and attributed credit notes.
        $live = $installments->reject->isCancelled();
        $openTotal = (int) $live->sum(fn (PaymentInstallment $row) => $row->remaining());
        $paidTotal = PaymentLedger::netPaidForInstallments($live);
        $paidShare = $plan->total > 0 ? (int) round(($paidTotal / $plan->total) * 100) : 0;

        $openFreeInvoices = [];

        if (! $plan->isSettled()) {
            foreach ($live->pluck('invoice')->filter()->unique('id') as $invoice) {
                $freeOpen = $invoice->openFreeUnpaidAmount();

                if ($freeOpen > 0) {
                    $openFreeInvoices[] = [
                        'invoiceNumber' => $invoice->number,
                        'amount' => $freeOpen,
                    ];
                }
            }
        }

        return new self(
            id: $plan->public_id,
            total: $plan->total,
            openTotal: $openTotal,
            reference: $plan->reference,
            settledOn: $plan->settled_at?->format('Y-m-d'),
            installments: $items,
            hints: $hints ? QuotePayments::hints($plan) : [],
            offers: $hints ? QuotePayments::offers($plan) : [],
            takesNewRates: $plan->takesNewRates(),
            waivableQuotes: $hints ? QuotePayments::waivable($plan) : [],
            acceptedQuotes: $hints ? QuotePayments::acceptedChoices($plan) : [],
            openFreeInvoices: $openFreeInvoices,
            paidTotal: $paidTotal,
            paidShare: $paidShare,
        );
    }

    /**
     * The same label for one installment on its own — M-06's invoice
     * description needs "Anzahlung" or "2. Rate" and must not grow a second
     * copy of the rule that would drift from the plan screen's.
     */
    public static function labelForInstallment(PaymentInstallment $installment): string
    {
        if ($installment->title !== null) {
            return $installment->title;
        }

        if ($installment->payment_plan_id === null) {
            return $installment->invoice?->items->first()?->title ?? (string) $installment->invoice?->number;
        }

        $key = $installment->quoteGroupKey();
        $siblings = $installment->plan->installments()
            ->whereNull('cancelled_at')
            ->get()
            ->filter(fn (PaymentInstallment $row) => $row->setRelation('plan', $installment->plan)->quoteGroupKey() === $key)
            ->pluck('id')
            ->values()
            ->all();
        $index = array_search($installment->id, $siblings, true);

        return self::labelFor($index === false ? 0 : (int) $index, count($siblings));
    }

    /**
     * AURIC-79: the position a rate bills, written onto the invoice at issue.
     * No project name: it can name a person, and the recipient is already
     * on the invoice.
     */
    public static function invoiceLineFor(PaymentInstallment $installment): string
    {
        $project = $installment->plan?->case;
        $date = $project?->primaryShoot?->date?->format('d.m.Y');
        $number = $installment->hasUnclearQuote() ? null : $installment->acceptedQuote()?->number;

        return collect([
            self::labelForInstallment($installment),
            $number === null ? null : "zu Angebot {$number}",
            $project?->type === null ? null : $project->typeLabel().($date === null ? '' : " am {$date}"),
        ])->filter()->implode(', ');
    }

    /** Anzahlung, first; Restbetrag, last; "N. Rate" in between — mockup 04-auftrag's own vocabulary. */
    private static function labelFor(int $index, int $count): string
    {
        return match (true) {
            $index === 0 => 'Anzahlung',
            $index === $count - 1 => 'Restbetrag',
            default => ($index + 1).'. Rate',
        };
    }
}
