<?php

namespace App\Payments\Data;

use App\Crm\Models\ClientCase;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class PaymentPlanData extends Data
{
    /** @param list<PaymentInstallmentData> $installments */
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
    ) {}

    public static function fromModel(PaymentPlan $plan): self
    {
        $installments = $plan->installments;
        // #408: a cancelled row is paperwork, not a stage of the plan, so it
        // is not counted — a Storno must not rename the rows around it.
        $count = $installments->reject->isCancelled()->count();

        $items = $installments->values()
            ->map(fn ($installment, int $index) => PaymentInstallmentData::fromModel(
                $installment,
                // Q-11: the stage's own wording where the quote carried one.
                // The derivation below only ever produced three words, and a
                // sentence somebody wrote is not one of them.
                $installment->title ?? self::labelFor($index, $count),
            ))
            ->all();

        // #414: what has arrived, not which rows are done — a part payment
        // reduces what is open by exactly what was booked.
        $openTotal = $plan->total - $installments->sum('paid_amount');

        return new self(
            id: $plan->public_id,
            total: $plan->total,
            openTotal: $openTotal,
            reference: $plan->reference,
            settledOn: $plan->settled_at?->format('Y-m-d'),
            installments: $items,
        );
    }

    /**
     * What a client owes on a whole project: the plan's rates and every rate
     * of an invoice written outside the plan, each counted once. A cancelled
     * rate stays in the list and drops out of the sums.
     */
    public static function forCase(ClientCase $case): ?self
    {
        $case->load('paymentPlan.installments.invoice.items', 'paymentPlan.installments.invoice.creditNotes', 'paymentPlan.installments.invoice.installments');

        $rows = ($case->paymentPlan?->installments ?? collect())
            ->concat(Invoice::query()->own()->where('case_id', $case->id)->with('installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments')->get()->flatMap->installments)
            ->unique('id')
            ->sortBy('due_on')
            ->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $live = $rows->reject->isCancelled();
        $total = (int) $live->sum('amount');

        return new self(
            id: $case->paymentPlan?->public_id ?? '',
            total: $total,
            openTotal: $total - (int) $live->sum('paid_amount'),
            reference: $case->paymentPlan?->reference,
            settledOn: $case->paymentPlan?->settled_at?->format('Y-m-d'),
            installments: $rows->map(fn (PaymentInstallment $row) => PaymentInstallmentData::fromModel(
                $row,
                self::labelForInstallment($row),
            ))->all(),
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

        $siblings = $installment->plan->installments()
            ->whereNull('cancelled_at')
            ->orderBy('sort_order')
            ->pluck('id')
            ->all();
        $index = array_search($installment->id, $siblings, true);

        return self::labelFor($index === false ? 0 : (int) $index, count($siblings));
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
