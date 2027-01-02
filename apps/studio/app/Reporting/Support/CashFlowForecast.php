<?php

namespace App\Reporting\Support;

use App\Crm\Enums\ProjectType;
use App\Crm\Models\ClientCase;
use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\PaymentLedger;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * M-07's Liquiditätsplanung: what is coming in, by month, out of rows that
 * already exist.
 *
 * **No forecasting model and no probability weighting.** Every figure here is
 * a sum over known due dates. A weighted pipeline number would be a guess
 * wearing a euro sign, and a studio planning a quarter around one would be
 * planning around this class's opinion rather than its own order book.
 *
 * Overdue is its own bucket at the head rather than folded into the current
 * month: an installment three months late is not this month's expectation,
 * and adding it to one makes the month it lands in look healthier than it is.
 */
class CashFlowForecast
{
    public const MONTHS = 12;

    /**
     * @return array{
     *     overdue: int,
     *     projects: int,
     *     quotes: int,
     *     months: list<array{month: string, due: int, received: int, open: int}>,
     * }
     */
    public static function build(?CarbonInterface $from = null, ?ProjectType $type = null): array
    {
        $timezone = StudioSettings::current()->localTimezone();
        $start = ($from !== null ? $from->copy()->timezone($timezone) : now($timezone))->startOfMonth();
        $end = $start->copy()->addMonths(self::MONTHS - 1)->endOfMonth();

        return [
            'overdue' => self::overdue($start, $type),
            'projects' => self::openProjectsBehind($type, $end),
            'quotes' => self::openQuotes($type)
                ->where('status', QuoteStatus::Sent)
                ->whereNotNull('valid_until')
                ->whereBetween('valid_until', [$start->toDateString(), $end->toDateString()])
                ->count(),
            'months' => self::months($start, $type),
        ];
    }

    private static function openProjectsBehind(?ProjectType $type, CarbonInterface $end): int
    {
        return self::installments($type)
            ->whereNotNull('payment_plan_id')
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->payable('<=', $end->toDateString())
            ->with(['plan', 'invoice.items', 'invoice.creditNotes', 'invoice.installments'])
            ->get()
            ->filter(fn (PaymentInstallment $row) => $row->remaining() > 0 && $row->plan !== null)
            ->pluck('plan.case_id')
            ->unique()
            ->count();
    }

    /**
     * Wie viele Projekte hinter den Balken stehen. Ein Projekt mit sechs
     * Raten ist ein Projekt, nicht sechs — gezählt wird über die Rate zum
     * Plan und von dort zum Projekt.
     *
     * @param  callable(Builder): mixed  $scope
     */
    private static function projectsBehind(?ProjectType $type, callable $scope): int
    {
        $query = PaymentInstallment::query()
            ->join('payment_plans', 'payment_plans.id', '=', 'payment_installments.payment_plan_id');

        ProjectFilter::apply($query, $type, 'payment_plans.case_id');
        $scope($query);

        return (int) $query->distinct()->count('payment_plans.case_id');
    }

    /**
     * Unpaid, and due before the window opens. Never invoiced-vs-scheduled:
     * money is late because its date passed, not because of the paperwork
     * state it happens to be in.
     */
    private static function overdue(CarbonInterface $start, ?ProjectType $type): int
    {
        return (int) self::installments($type)
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->payable('<', $start->toDateString())
            ->with(['plan', 'invoice.items', 'invoice.creditNotes', 'invoice.installments'])
            ->get()
            ->sum(fn (PaymentInstallment $row) => $row->remaining());
    }

    /**
     * Raten des Studios, auf Wunsch auf einen Projekttyp verengt. Der Weg zum
     * Projekt geht über den Plan — eine Rate kennt das Projekt nicht.
     */
    private static function installments(?ProjectType $type)
    {
        $query = PaymentInstallment::query();

        if ($type !== null) {
            $projects = ClientCase::query()->select('id')->where('type', $type->value);

            $query->where(fn (Builder $rate) => $rate
                ->whereIn('payment_plan_id', PaymentPlan::query()->select('payment_plans.id')->whereIn('payment_plans.case_id', $projects))
                ->orWhereIn('invoice_id', Invoice::query()->select('invoices.id')->whereIn('invoices.case_id', $projects)));
        }

        return $query;
    }

    /**
     * @return list<array{month: string, due: int, received: int, open: int}>
     */
    private static function months(CarbonInterface $start, ?ProjectType $type): array
    {
        $months = [];

        for ($offset = 0; $offset < self::MONTHS; $offset++) {
            $monthStart = $start->copy()->addMonths($offset)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $tzStart = $monthStart->copy()->startOfDay();
            $tzNext = $tzStart->copy()->addMonth();

            $paid = (int) self::installments($type)
                ->whereIn('status', [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial])
                ->whereBetween('paid_on', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->get(['amount', 'paid_amount', 'status'])
                ->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount());

            $refunded = PaymentLedger::refundedInWindow($tzStart->copy()->utc(), $tzNext->copy()->utc(), $type, ownOnly: false);

            $months[] = [
                'month' => $monthStart->format('Y-m'),

                // Expected: unpaid installments falling due in the month.
                'due' => (int) self::installments($type)
                    ->whereIn('status', PaymentInstallmentStatus::open())
                    ->payable('>=', $monthStart->toDateString())
                    ->payable('<=', $monthEnd->toDateString())
                    ->with(['plan', 'invoice.items', 'invoice.creditNotes', 'invoice.installments'])
                    ->get()
                    ->sum(fn (PaymentInstallment $row) => $row->remaining()),

                // Received keys on the settlement date, not the due date —
                // an installment due in March and paid in April is April's
                // money, and showing it in March would describe a bank
                // balance that never existed.
                'received' => $paid - $refunded,

                // Still only a possibility: sent, unanswered, and not yet
                // expired. Deliberately unweighted, and kept in its own
                // column so it is never mistaken for the first two. Gross,
                // like the installments beside it.
                'open' => (int) self::openQuotes($type)
                    ->where('status', QuoteStatus::Sent)
                    ->whereNotNull('valid_until')
                    ->whereBetween('valid_until', [$monthStart->toDateString(), $monthEnd->toDateString()])
                    ->get()
                    ->sum(fn (Quote $quote) => $quote->gross()),
            ];
        }

        return $months;
    }

    /**
     * Was tatsächlich hereinkam: die zwölf Monate bis einschließlich diesem,
     * gebucht auf den Zahltag.
     *
     * Kein Gegenstück zur Prognose, sondern die andere Hälfte derselben
     * Frage. Offene Angebote und fällige Raten haben hier nichts zu suchen:
     * in einem vergangenen Monat ist beides entweder Geld geworden oder
     * nicht.
     *
     * @return array{projects: int, months: list<array{month: string, received: int}>}
     */
    public static function past(?ProjectType $type = null): array
    {
        $timezone = StudioSettings::current()->localTimezone();
        $start = now($timezone)->startOfMonth()->subMonths(self::MONTHS - 1);
        $end = now($timezone)->endOfMonth();

        $months = [];

        for ($offset = 0; $offset < self::MONTHS; $offset++) {
            $monthStart = $start->copy()->addMonths($offset)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $tzStart = $monthStart->copy()->startOfDay();
            $tzNext = $tzStart->copy()->addMonth();

            $paid = (int) self::installments($type)
                ->whereIn('status', [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial])
                ->whereBetween('paid_on', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->get(['amount', 'paid_amount', 'status'])
                ->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount());

            $refunded = PaymentLedger::refundedInWindow($tzStart->copy()->utc(), $tzNext->copy()->utc(), $type, ownOnly: false);

            $months[] = [
                'month' => $monthStart->format('Y-m'),
                'received' => $paid - $refunded,
            ];
        }

        return [
            'projects' => self::projectsBehind($type, fn ($query) => $query
                ->whereIn('payment_installments.status', [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial])
                ->where(fn ($paid) => $paid
                    ->where('payment_installments.status', PaymentInstallmentStatus::Paid)
                    ->orWhere('payment_installments.paid_amount', '>', 0))
                ->whereBetween('payment_installments.paid_on', [$start->toDateString(), $end->toDateString()])),
            'months' => $months,
        ];
    }

    /** Offene Angebote, auf Wunsch auf einen Projekttyp verengt. */
    private static function openQuotes(?ProjectType $type)
    {
        $query = Quote::query()
            ->whereIn('case_id', ClientCase::query()->select('cases.id')->whereNull('cases.closed_at')->whereNull('cases.booked_at'));

        ProjectFilter::apply($query, $type, 'quotes.case_id');

        return $query;
    }
}
