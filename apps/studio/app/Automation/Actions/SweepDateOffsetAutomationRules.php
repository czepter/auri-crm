<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationAnchor;
use App\Automation\Enums\AutomationOffsetDirection;
use App\Automation\Models\AutomationRule;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Crm\Support\CrmVocabulary;
use App\Gallery\Models\Gallery;
use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The date-offset half of E-08 — run daily from bootstrap/app.php's own
 * withSchedule(), the same pattern G-01a's reaper and T-07's overdue scan
 * already use. Finds every shoot or quote crossing today ± each active
 * rule's offset and fires it: the "seven days before the shoot" case, and
 * now "seven days before the quote expires".
 *
 * Three anchors, two shapes of query: `per_shoot` matches EVERY shoot in the
 * tenant on its own date and fires against the Shoot — an engagement shoot
 * and a wedding day on the same project each get their own reminder, on
 * their own day. `primary_shoot` matches only shoots flagged is_primary and
 * fires against the Shoot's Project instead — "after the wedding" is a
 * project-level event, not a fact about that one Shoot row. `quote_validity`
 * matches sent quotes by valid_until and also fires against the Project —
 * see AutomationAnchor::QuoteValidity's own docblock for why the Quote row
 * itself is the wrong anchor.
 *
 * A redeployed scheduler re-running today's sweep a second time fires
 * nothing new: this class's job is only to find what's due; App\Automation\
 * Actions\FireAutomationRule's idempotency claim is what actually holds.
 */
class SweepDateOffsetAutomationRules
{
    public function __construct(
        private readonly FireAutomationRule $fire,
        private readonly CrmVocabulary $stages,
    ) {}

    public function __invoke(?CarbonImmutable $today = null): int
    {
        // The schedule runs at 00:00 studio time, when UTC east of Greenwich
        // still reads yesterday.
        $today = ($today ?? CarbonImmutable::now(StudioSettings::current()->localTimezone()))->startOfDay();
        $fired = 0;

        foreach (AutomationRule::query()->active()->dateOffset()->get() as $rule) {
            $targetDate = $this->targetDateFor($rule, $today);

            foreach ($this->anchorsBetween($rule, $targetDate, $targetDate) as [$anchor, $day]) {
                if (($this->fire)($rule, $anchor, $day) !== null) {
                    $fired++;
                }
            }
        }

        return $fired;
    }

    private function targetDateFor(AutomationRule $rule, CarbonImmutable $today): CarbonImmutable
    {
        return $rule->direction === AutomationOffsetDirection::Before
            ? $today->addDays($rule->offset_days)
            : $today->subDays($rule->offset_days);
    }

    /**
     * What this rule fires against for anchor dates from $from to $to, each
     * with its anchor date. Two shapes of query, kept apart by the anchor
     * rather than by a flag: shoots carry the date for the first two, a sent
     * quote's validity carries it for the third.
     *
     * @return list<array{0: Model, 1: string}>
     */
    public function anchorsBetween(AutomationRule $rule, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // E-16: three more dates, each with its own "still open" filter — the
        // same shape uncancelled() gives the shoots below. A paid rate and a
        // deleted gallery are not reminded about.
        if ($rule->anchor === AutomationAnchor::InstallmentDue) {
            return $this->dated(PaymentInstallment::query()
                ->own()
                ->notAwaitingInvoice()
                ->whereIn('status', [PaymentInstallmentStatus::Scheduled, PaymentInstallmentStatus::Invoiced])
                ->with('plan.case'), 'due_on', $from, $to);
        }

        if ($rule->anchor === AutomationAnchor::GalleryExpiry) {
            return $this->dated(Gallery::query()->with('case'), 'expires_at', $from, $to);
        }

        if ($rule->anchor === AutomationAnchor::QuestionnaireDue) {
            return $this->dated(Task::query()
                ->open()
                ->where('audience', TaskAudience::Client)
                ->with('case'), 'due_on', $from, $to);
        }

        if ($rule->anchor === AutomationAnchor::Delivered) {
            return $this->dated(Shoot::query()
                ->uncancelled()
                ->where('is_primary', true)
                ->where('status', $this->stages->anchored(StagePipeline::Project, StageAnchor::Delivered)?->key)
                ->with('case'), 'status_entered_at', $from, $to, fn (Shoot $shoot) => $shoot->case);
        }

        if ($rule->anchor === AutomationAnchor::QuoteSent) {
            return $this->dated(Quote::query()
                ->own()
                ->where('status', QuoteStatus::Sent)
                ->with('case'), 'sent_at', $from, $to, fn (Quote $quote) => $quote->case);
        }

        if ($rule->anchor === AutomationAnchor::InquiryCaptured) {
            return $this->dated(Lead::query()
                ->open()
                ->unbooked()
                ->where('stage', $this->stages->anchored(StagePipeline::Lead, StageAnchor::Entry)?->key)
                ->with('case'), 'captured_at', $from, $to, fn (Lead $lead) => $lead->case);
        }

        if ($rule->anchor === AutomationAnchor::QuoteValidity) {
            return $this->dated(Quote::query()
                ->own()
                ->where('status', QuoteStatus::Sent)
                ->with('case'), 'valid_until', $from, $to, fn (Quote $quote) => $quote->case);
        }

        $isPrimary = $rule->anchor === AutomationAnchor::PrimaryShoot;

        return $this->dated(Shoot::query()
            ->uncancelled()
            // An inquiry's requested date is a shoot row too; only a booking has a shooting to remind of.
            ->whereHas('case', fn ($project) => $project->booked())
            ->when($isPrimary, fn ($query) => $query->where('is_primary', true))
            ->with('case'), 'date', $from, $to, fn (Shoot $shoot) => $isPrimary ? $shoot->case : $shoot);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  (Closure(Model): ?Model)|null  $anchor
     * @return list<array{0: Model, 1: string}>
     */
    private function dated(Builder $query, string $column, CarbonImmutable $from, CarbonImmutable $to, ?Closure $anchor = null): array
    {
        $qualified = $query->getModel()->qualifyColumn($column);

        return $query
            ->whereDate($column, '>=', $from->toDateString())
            ->whereDate($column, '<=', $to->toDateString())
            ->select($query->getModel()->qualifyColumn('*'))
            ->selectRaw($query->getQuery()->getGrammar()->wrap($qualified).'::date as anchor_day')
            ->get()
            ->map(fn (Model $model) => [$anchor === null ? $model : $anchor($model), (string) $model->getAttribute('anchor_day')])
            ->all();
    }
}
