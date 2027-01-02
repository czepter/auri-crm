<?php

namespace App\Reporting\Support;

use App\Crm\Enums\ProjectType;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Lead;
use App\Crm\Support\CrmVocabulary;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * S-13: what the CRM has been collecting since P-01 and never showed anyone.
 *
 * `Lead.source`, `ClientCase.close_reason` and `leads.referred_by_contact_id` are
 * written on capture and read by nothing. Every figure here is a query over
 * columns that already exist — this story adds no schema at all.
 *
 * Everything keys on the **capture** date, never the booking date. A lead
 * captured in November and booked in January belongs to November's intake on
 * both sides of the ratio; splitting it would let a month's booking rate
 * exceed 100%, the same rule S-11 established for the quote acceptance tile.
 */
class BookingFunnel
{
    /**
     * The key of the stage that means the lead was won. Read rather than
     * hardcoded: a studio may rename "Gebucht", and the funnel is counted on
     * the anchor it carries. Null keeps the filter from matching anything,
     * which is the honest answer when no stage claims the anchor.
     */
    public static function wonKey(): ?string
    {
        return app(CrmVocabulary::class)->anchored(StagePipeline::Lead, StageAnchor::Won)?->key;
    }

    /**
     * Captured and booked per month for a window, oldest first.
     *
     * @return list<array{month: string, captured: int, booked: int, rate: int|null}>
     */
    public static function byMonth(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type = null): array
    {
        $query = Lead::query()
            ->selectRaw("to_char(date_trunc('month', leads.captured_at), 'YYYY-MM') as month")
            ->selectRaw('count(*) as captured')
            ->selectRaw('count(*) filter (where leads.stage = ?) as booked', [self::wonKey()])
            ->whereBetween('leads.captured_at', [$from, $to])
            ->groupBy('month')
            ->orderBy('month');

        ProjectFilter::apply($query, $type, 'leads.case_id');

        $counted = $query->get()->keyBy('month');

        return collect(MonthRange::keys($from, $to))->map(function (string $month) use ($counted) {
            $captured = (int) ($counted[$month]->captured ?? 0);
            $booked = (int) ($counted[$month]->booked ?? 0);

            return [
                'month' => $month,
                'captured' => $captured,
                'booked' => $booked,
                // Null, not zero, on an empty denominator — S-11's rule. A month
                // with no intake had no booking rate, it did not have a bad one.
                'rate' => $captured === 0 ? null : (int) round($booked / $captured * 100),
            ];
        })->all();
    }

    /**
     * Where the work came from, and what it was worth. Revenue is the booked
     * project's payment plan total rather than its quote: the plan is what
     * the studio will actually invoice, and a quote can be accepted at one
     * figure and planned at another.
     *
     * "Sonstige" splits on its free-text detail: a bucket holding
     * Tierfotografie beside Firmenevent answers nothing.
     *
     * The label comes from LeadSource, not from a parallel i18n namespace:
     * the enum already names each case in German for the lead board, and a
     * second list of the same five words is a second thing to keep in step.
     *
     * @return list<array{source: string, label: string, captured: int, booked: int, revenue: int}>
     */
    public static function bySource(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type = null): array
    {
        $wonKey = self::wonKey();

        $query = Lead::query()
            ->select(['leads.case_id', 'leads.source', 'leads.source_other', 'leads.stage'])
            ->selectRaw('coalesce(payment_plans.total, 0) as plan_total')
            ->leftJoin('payment_plans', 'payment_plans.case_id', '=', 'leads.case_id')
            ->whereBetween('leads.captured_at', [$from, $to]);

        ProjectFilter::apply($query, $type, 'leads.case_id');

        $leads = $query->get();
        $caseIds = $leads->pluck('case_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $adjustments = RevenueReport::netAdjustmentsByCase($caseIds);

        return $leads
            ->groupBy(fn (Lead $lead) => ($lead->source?->value ?? 'unknown').($lead->source_other === null ? '' : ':'.$lead->source_other))
            ->map(function ($group, string $key) use ($wonKey, $adjustments): array {
                /** @var Lead $first */
                $first = $group->first();
                $seenCases = [];
                $revenue = 0;

                foreach ($group as $lead) {
                    $caseId = $lead->case_id === null ? null : (int) $lead->case_id;

                    if ($caseId !== null && isset($seenCases[$caseId])) {
                        continue;
                    }

                    if ($caseId !== null) {
                        $seenCases[$caseId] = true;
                    }

                    $revenue += (int) $lead->plan_total + ($caseId !== null ? ($adjustments[$caseId] ?? 0) : 0);
                }

                return [
                    'source' => $key,
                    'label' => match (true) {
                        $first->source === null => 'Unbekannt',
                        $first->source_other === null => $first->source->label(),
                        default => $first->source->label().' — '.$first->source_other,
                    },
                    'captured' => $group->count(),
                    'booked' => $wonKey === null ? 0 : $group->where('stage', $wonKey)->count(),
                    'revenue' => $revenue,
                ];
            })
            ->sortByDesc('captured')
            ->values()
            ->all();
    }

    /**
     * Who sends the studio work — S-15's referral question, answerable by
     * name because C-04 records `referred_by_contact_id` rather than a free
     * text "empfohlen von".
     *
     * @return list<array{name: string, count: int}>
     */
    public static function referrers(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type = null): array
    {
        $query = Lead::query()
            ->join('contacts', 'contacts.id', '=', 'leads.referred_by_contact_id')
            ->selectRaw('contacts.name, count(*) as count')
            ->whereBetween('leads.captured_at', [$from, $to])
            ->groupBy('contacts.name')
            ->orderByDesc('count');

        ProjectFilter::apply($query, $type, 'leads.case_id');

        return $query->get()
            ->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->count])
            ->all();
    }

    /**
     * Why the studio lost the ones it lost.
     *
     * A lead lost without a reason is counted in the funnel above and absent
     * here, rather than bucketed as "unbekannt": inventing a category for a
     * field nobody filled in would make the breakdown look complete when it
     * is not.
     *
     * T-20 split the outcome off the free text, so the breakdown groups by it
     * too: a booking the studio itself declined is not a lost one, and the
     * two counted together read as a worse quota than the studio has.
     *
     * @return list<array{outcome: string, outcomeLabel: string, reason: string, count: int}>
     */
    public static function lostReasons(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type = null): array
    {
        $query = ClientCase::query()
            ->join('leads', 'leads.case_id', '=', 'cases.id')
            ->select('cases.close_outcome', 'cases.close_reason', DB::raw('count(*) as count'))
            ->whereNotNull('cases.close_reason')
            ->whereBetween('leads.captured_at', [$from, $to])
            ->groupBy('cases.close_outcome', 'cases.close_reason')
            ->orderByDesc('count');

        ProjectFilter::apply($query, $type, 'cases.id');

        return $query->get()
            ->map(fn ($row) => [
                'outcome' => $row->close_outcome->value,
                'outcomeLabel' => $row->close_outcome->label(),
                'reason' => $row->close_reason,
                'count' => (int) $row->count,
            ])
            ->all();
    }
}
