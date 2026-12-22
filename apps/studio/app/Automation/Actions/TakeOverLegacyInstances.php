<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationAnchor;
use App\Automation\Enums\AutomationOffsetDirection;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\AutomationTriggerType;
use App\Automation\Enums\LegacyRuleOutcome;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\LegacyRuleMigration;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowClock;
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
 * The legacy sweep stores no schedule: an instance is an anchor whose date
 * lies offset_days away from its fire day, and it exists only until the sweep
 * claims it. At the cutover each instance that has not fired yet becomes a run
 * of its workflow, waiting where the legacy rule would have fired it, and one
 * whose day has passed is recorded as not sent. Nothing here ever sends.
 *
 * @phpstan-type Report array{rule: string, instances: int, taken_over: int, covered: int, overdue: int, stopped_earlier: int, drafts: int, first: ?CarbonImmutable, last: ?CarbonImmutable}
 */
class TakeOverLegacyInstances
{
    /** Fire days from this far back are still reported; older ones are history. */
    private const LOOKBACK_DAYS = 7;

    private const LOOKAHEAD_DAYS = 400;

    public function __construct(
        private readonly CrmVocabulary $stages,
        private readonly WorkflowAnchors $anchors,
        private readonly WorkflowClock $clock,
    ) {}

    /** @return list<Report> */
    public function __invoke(): array
    {
        $zone = StudioSettings::current()->localTimezone();
        $today = CarbonImmutable::now($zone)->startOfDay();
        $reports = [];
        $instances = [];

        $mappings = LegacyRuleMigration::query()
            ->whereIn('outcome', [LegacyRuleOutcome::Covered, LegacyRuleOutcome::Replaced, LegacyRuleOutcome::Own])
            ->with(['rule', 'definition.published'])
            ->orderBy('automation_rule_id')
            ->get()
            ->filter(fn (LegacyRuleMigration $mapping) => $mapping->rule->is_active && $mapping->rule->trigger_type === AutomationTriggerType::DateOffset);

        foreach ($mappings as $mapping) {
            $rule = $mapping->rule;
            $reports[$rule->id] = ['rule' => $rule->name, 'instances' => 0, 'taken_over' => 0, 'covered' => 0, 'overdue' => 0, 'stopped_earlier' => 0, 'first' => null, 'last' => null]
                + ['drafts' => AutomationRun::query()->where('automation_rule_id', $rule->id)->where('status', AutomationRunStatus::AwaitingApproval)->count()];

            // The anchor date sits offset_days after the fire day for a rule before it, before it for a rule after.
            $shift = $rule->direction === AutomationOffsetDirection::Before ? $rule->offset_days : -$rule->offset_days;

            foreach ($this->anchorsBetween($rule, $today->subDays(self::LOOKBACK_DAYS)->addDays($shift), $today->addDays(self::LOOKAHEAD_DAYS)->addDays($shift)) as [$anchor, $day]) {
                $instances[] = [
                    'mapping' => $mapping,
                    'anchor' => $anchor,
                    'key' => $this->idempotencyKey($rule, $anchor, $day),
                    'fires' => CarbonImmutable::parse($day, $zone)->subDays($shift),
                ];
            }
        }

        // The earliest instance of a case places the run; a later one of the same workflow finds it open.
        usort($instances, fn (array $a, array $b) => $a['fires'] <=> $b['fires'] ?: $a['mapping']->automation_rule_id <=> $b['mapping']->automation_rule_id);

        foreach ($instances as $instance) {
            $id = $instance['mapping']->automation_rule_id;
            [$bucket, $wake] = $this->handle($instance['mapping'], $instance['anchor'], $instance['key'], $instance['fires'], $today);

            $reports[$id]['instances']++;
            $reports[$id][$bucket]++;

            if ($wake !== null) {
                $reports[$id]['first'] = min($reports[$id]['first'] ?? $wake, $wake);
                $reports[$id]['last'] = max($reports[$id]['last'] ?? $wake, $wake);
            }
        }

        return array_values($reports);
    }

    /** @return array{0: string, 1: ?CarbonImmutable} the bucket the instance lands in, and the wake time of a run made for it */
    private function handle(LegacyRuleMigration $mapping, Model $anchor, string $key, CarbonImmutable $fires, CarbonImmutable $today): array
    {
        if (AutomationRun::query()->where('idempotency_key', $key)->exists()) {
            return ['covered', null];
        }

        if ($fires->lessThanOrEqualTo($today)) {
            return [$this->overdue($mapping, $anchor, $key, $fires), null];
        }

        $case = AutomationRun::projectOf($anchor);

        if ($case === null || $case->isClosed()) {
            return ['covered', null];
        }

        $runs = WorkflowRun::query()->where('workflow_definition_id', $mapping->workflow_definition_id)->where('case_id', $case->id);
        $earlier = (clone $runs)->where('dedupe_key', "legacy:{$key}")->first();

        if ($earlier !== null) {
            return [in_array($earlier->status, [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting], true) ? 'covered' : 'stopped_earlier', null];
        }

        if ($mapping->outcome !== LegacyRuleOutcome::Own && (clone $runs)->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])->exists()) {
            return ['covered', null];
        }

        $version = $mapping->definition?->published;
        $wait = $version === null ? null : $this->placement($version->graph, $mapping);

        if ($wait === null) {
            return [$this->overdue($mapping, $anchor, $key, $fires), null];
        }

        $params = $wait['params'];
        $wake = $params['kind'] === 'relative_date'
            ? $this->anchors->wake($params, $case)
            : $this->clock->offset($fires, 0, 'days', $params['time'] ?? '09:00');

        if ($wake === null) {
            return ['covered', null];
        }

        if ($wake->lessThanOrEqualTo(now())) {
            return [$this->overdue($mapping, $anchor, $key, $fires), null];
        }

        WorkflowRun::query()->create([
            'workflow_definition_id' => $mapping->workflow_definition_id,
            'workflow_version_id' => $version->id,
            'case_id' => $case->id,
            'status' => WorkflowRunStatus::Waiting,
            'current_node_id' => $wait['id'],
            'wake_at' => $wake,
            'wait_anchor' => $params['kind'] === 'relative_date' ? $params['anchor'] : null,
            'dedupe_key' => "legacy:{$key}",
        ]);

        return ['taken_over', $wake];
    }

    /** fired_at carries the day the sweep would have fired, which is what the studio's list shows. */
    private function overdue(LegacyRuleMigration $mapping, Model $anchor, string $key, CarbonImmutable $fires): string
    {
        AutomationRun::query()->forceCreate([
            'idempotency_key' => $key,
            'automation_rule_id' => $mapping->automation_rule_id,
            'anchorable_type' => $anchor->getMorphClass(),
            'anchorable_id' => $anchor->getKey(),
            'fired_at' => $fires->utc(),
            'status' => AutomationRunStatus::Skipped,
            'error' => AutomationRun::OVERDUE,
        ]);

        return 'overdue';
    }

    /**
     * The wait node a taken-over run stands on: an own workflow's only wait,
     * otherwise the nearest timer before the rule's first step. null when
     * there is none.
     *
     * @param  array<string, mixed>  $graph
     * @return ?array<string, mixed>
     */
    private function placement(array $graph, LegacyRuleMigration $mapping): ?array
    {
        $nodes = collect($graph['nodes'])->keyBy('id');
        $timer = fn (array $node) => $node['type'] === 'wait' && in_array($node['params']['kind'], ['relative_date', 'duration'], true) ? $node : null;

        if ($mapping->outcome === LegacyRuleOutcome::Own) {
            return $nodes->has('warten') ? $timer($nodes->get('warten')) : null;
        }

        $queue = [$mapping->node_ids[0] ?? ''];

        if (! $nodes->has($queue[0])) {
            return null;
        }

        $seen = [$queue[0]];

        while ($queue !== []) {
            $id = array_shift($queue);

            foreach ($nodes as $parent) {
                if (in_array($parent['id'], $seen, true) || ! in_array($id, array_map(fn (string $edge) => $parent[$edge] ?? null, MigrateAutomationRules::EDGES), true)) {
                    continue;
                }

                // A wait for an event lies on the way: the run starts at the timer before it and passes it like any other.
                if ($timer($parent) !== null) {
                    return $parent;
                }

                $seen[] = $parent['id'];
                $queue[] = $parent['id'];
            }
        }

        return null;
    }

    /** The key the legacy sweep claimed an instance under; it has to stay what it wrote. */
    private function idempotencyKey(AutomationRule $rule, Model $anchor, string $triggerDate): string
    {
        return hash('sha256', implode('|', [$rule->getKey(), $anchor->getMorphClass(), $anchor->getKey(), $triggerDate]));
    }

    /**
     * What this rule fires against for anchor dates from $from to $to, each
     * with its anchor date. Two shapes of query, kept apart by the anchor
     * rather than by a flag: shoots carry the date for the first two, a sent
     * quote's validity carries it for the third.
     *
     * @return list<array{0: Model, 1: string}>
     */
    private function anchorsBetween(AutomationRule $rule, CarbonImmutable $from, CarbonImmutable $to): array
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
