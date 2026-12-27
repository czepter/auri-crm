<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\LegacyRuleOutcome;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\LegacyRuleMigration;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\LegacyRuleGraph;
use App\Automation\Support\LegacyRuleText;
use App\Automation\Support\UnmappableRule;
use App\Automation\Support\WorkflowGraphCheck;
use App\Models\StudioSettings;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AURIC-217: every legacy AutomationRule ends up covered by a standard
 * workflow, replaces a step of one, becomes a workflow of its own, or is
 * flagged for a person. A rule is migrated once; a later pass leaves it
 * alone and only notices when it changed. Without $apply the same work runs
 * inside a transaction that is rolled back, so the report is the real one.
 *
 * @phpstan-type Row array{rule: string, key: ?string, outcome: string, workflow: ?string, nodes: list<string>, note: ?string}
 */
class MigrateAutomationRules
{
    /** Rule key => standard workflow and the steps that do what the rule did. */
    private const COUNTERPARTS = [
        'inquiry-first-reply' => ['anfrage', ['eingang', 'eingang_kurz', 'eingang_konflikt', 'eingang_offen']],
        'shoot-reminder-7-days-before' => ['vorbereitung', ['woche']],
        'packing-list' => ['vorbereitung', ['packen']],
        'quote-follow-up' => ['angebot', ['erinnerung']],
        'questionnaire-before-wedding' => ['fragebogen', ['erinnerung']],
        'installment-due-soon' => ['zahlungen', ['erinnerung']],
        'review-request' => ['lieferung', ['bitte', 'bitte_spaet']],
        'wedding-anniversary' => ['hochzeitstag', ['glueckwunsch_1']],
        'booking-confirmation' => ['buchung', ['danke']],
    ];

    private const COLUMNS = [
        'name', 'trigger_type', 'event_class', 'anchor', 'offset_days', 'direction', 'notification_subject',
        'notification_body', 'recipient_type', 'condition', 'project_type', 'action', 'is_active',
    ];

    /** The tail of a standard text that a replacement must not lose. */
    private const KEPT = ['{Signatur}', '{Widerspruchshinweis}', '{Abmelde-Link}'];

    public const EDGES = ['next', 'then', 'else', 'on_event', 'on_timeout', 'free', 'booked', 'short_notice'];

    public function __construct(
        private readonly SeedWorkflowTemplates $seed,
        private readonly SaveWorkflowDraft $save,
        private readonly PublishWorkflowVersion $publish,
        private readonly WorkflowGraphCheck $check,
        private readonly LegacyRuleText $text,
        private readonly LegacyRuleGraph $graph,
    ) {}

    /** @return list<Row> */
    public function __invoke(bool $apply): array
    {
        DB::beginTransaction();

        try {
            ($this->seed)();

            $rows = AutomationRule::query()->orderBy('id')->get()->map(fn (AutomationRule $rule) => $this->migrate($rule))->all();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $apply ? DB::commit() : DB::rollBack();

        return $rows;
    }

    /** @return Row */
    private function migrate(AutomationRule $rule): array
    {
        $checksum = $this->checksum($rule);
        $done = LegacyRuleMigration::query()->where('automation_rule_id', $rule->id)->with('definition')->first();

        if ($done !== null && $done->outcome !== LegacyRuleOutcome::Review) {
            return $done->checksum === $checksum
                ? $this->row($rule, $done->outcome, $done->definition?->key, $done->node_ids ?? [], $done->note)
                : $this->row($rule, LegacyRuleOutcome::Review, $done->definition?->key, $done->node_ids ?? [], 'changed_since_migration');
        }

        try {
            [$outcome, $definition, $version, $nodes, $note] = $this->decide($rule);
        } catch (UnmappableRule $e) {
            [$outcome, $definition, $version, $nodes, $note] = [LegacyRuleOutcome::Review, null, null, [], $e->getMessage()];
        }

        LegacyRuleMigration::query()->updateOrCreate(['automation_rule_id' => $rule->id], [
            'workflow_definition_id' => $definition?->id,
            'workflow_version_id' => $version?->id,
            'node_ids' => $nodes,
            'outcome' => $outcome,
            'note' => $note,
            'checksum' => $checksum,
            'migrated_at' => now(),
        ]);

        return $this->row($rule, $outcome, $definition?->key, $nodes, $note);
    }

    /**
     * @return array{0: LegacyRuleOutcome, 1: ?WorkflowDefinition, 2: ?WorkflowVersion, 3: list<string>, 4: ?string}
     *
     * @throws UnmappableRule
     */
    private function decide(AutomationRule $rule): array
    {
        if ($rule->name === 'Neue Regel' && ! $rule->runs()->exists()) {
            return [LegacyRuleOutcome::Discarded, null, null, [], null];
        }

        $counterpart = self::COUNTERPARTS[$rule->key ?? ''] ?? null;

        if ($counterpart !== null) {
            return $this->switchedOff($rule) ? $this->switchedOffStandard($counterpart[0]) : $this->standard($rule, ...$counterpart);
        }

        return $this->own($rule, $rule->is_active ? LegacyRuleOutcome::Own : LegacyRuleOutcome::Inactive);
    }

    /** A client rule is seeded off until its text was previewed; only turning off a rule that ran is the studio's decision. */
    private function switchedOff(AutomationRule $rule): bool
    {
        $entry = collect(config('automation.rules'))->firstWhere('key', $rule->key);
        $seededOn = $entry['is_active'] ?? ($entry['recipient_type'] ?? AutomationRecipient::Client) !== AutomationRecipient::Client;

        return ! $rule->is_active && ($seededOn || $rule->previewed_at !== null);
    }

    /**
     * A rule the studio switched off whose standard workflow is off sends on neither side; only a running workflow needs the studio's decision.
     *
     * @return array{0: LegacyRuleOutcome, 1: WorkflowDefinition, 2: null, 3: list<string>, 4: string}
     *
     * @throws UnmappableRule
     */
    private function switchedOffStandard(string $key): array
    {
        $definition = WorkflowDefinition::query()->where('key', $key)->firstOrFail();

        if ($definition->mode !== WorkflowMode::Off) {
            throw new UnmappableRule('Regel deaktiviert, Standardschritt aktiv');
        }

        return [LegacyRuleOutcome::Inactive, $definition, null, [], 'Regel deaktiviert, Workflow aus'];
    }

    /**
     * @return array{0: LegacyRuleOutcome, 1: WorkflowDefinition, 2: WorkflowVersion, 3: list<string>, 4: ?string}
     *
     * @throws UnmappableRule
     */
    private function own(AutomationRule $rule, LegacyRuleOutcome $outcome): array
    {
        $graph = ($this->graph)($rule);
        $this->assertValid($graph);

        $definition = WorkflowDefinition::query()->firstOrCreate(
            ['key' => "regel-{$rule->public_id}"],
            ['name' => $rule->name, 'mode' => WorkflowMode::Off],
        );
        ($this->save)($definition, $graph);

        $note = $rule->recipient_type === AutomationRecipient::Crew ? 'Crew-Empfänger wird Studio-Team' : null;

        return [$outcome, $definition, ($this->publish)($definition), array_column($graph['nodes'], 'id'), $note];
    }

    /**
     * @param  list<string>  $steps
     * @return array{0: LegacyRuleOutcome, 1: WorkflowDefinition, 2: WorkflowVersion, 3: list<string>, 4: ?string}
     *
     * @throws UnmappableRule
     */
    private function standard(AutomationRule $rule, string $key, array $steps): array
    {
        $definition = WorkflowDefinition::query()->where('key', $key)->with('published')->firstOrFail();
        $published = $definition->published ?? throw new UnmappableRule("Workflow {$key} ist nicht veröffentlicht");
        $graph = $published->graph;

        // A graph published from an older template has fewer branches; the steps it has still cover the rule.
        $steps = array_values(array_filter($steps, fn (string $id) => $this->node($graph, $id) !== null));

        if ($steps === []) {
            throw new UnmappableRule("Schritt fehlt in {$key}");
        }

        $changed = $this->changed($rule);

        if ($changed === []) {
            return [LegacyRuleOutcome::Covered, $definition, $published, $steps, null];
        }

        if (array_diff($changed, ['notification_subject', 'notification_body', 'offset_days']) !== []) {
            throw new UnmappableRule('Geändert: '.implode(', ', array_diff($changed, ['notification_subject', 'notification_body', 'offset_days'])));
        }

        if ($definition->versions()->where('status', WorkflowVersionStatus::Draft)->exists()) {
            throw new UnmappableRule("Workflow {$key} hat einen offenen Entwurf");
        }

        foreach ($steps as $id) {
            $graph = $this->replaceStep($graph, $id, $rule, $changed);
        }

        $this->assertValid($graph);
        ($this->save)($definition, $graph);

        return [LegacyRuleOutcome::Replaced, $definition, ($this->publish)($definition), $steps, null];
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  list<string>  $changed
     * @return array<string, mixed>
     *
     * @throws UnmappableRule
     */
    private function replaceStep(array $graph, string $id, AutomationRule $rule, array $changed): array
    {
        $index = $this->index($graph, $id);
        $params = (array) $graph['nodes'][$index]['params'];

        if (in_array('notification_subject', $changed, true)) {
            $params[$params['kind'] === 'task' ? 'title' : 'subject'] = ($this->text)($rule->notification_subject);
        }

        if (in_array('notification_body', $changed, true)) {
            if ($params['kind'] !== 'message') {
                throw new UnmappableRule('Beschreibung hat im Schritt kein Gegenstück');
            }

            $body = ($this->text)($rule->notification_body);

            foreach (self::KEPT as $kept) {
                if (str_contains($params['body'], $kept) && ! str_contains($body, $kept)) {
                    $body .= "\n\n{$kept}";
                }
            }

            $params['body'] = $body;
        }

        $graph['nodes'][$index]['params'] = $params;

        return in_array('offset_days', $changed, true) ? $this->moveWait($graph, $id, $rule->offset_days) : $graph;
    }

    /**
     * The wait right before the step, if nothing else hangs on it and the new
     * amount keeps the order of the waits on the same date.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     *
     * @throws UnmappableRule
     */
    private function moveWait(array $graph, string $id, int $days): array
    {
        $before = array_values(array_filter($graph['nodes'], fn (array $node) => in_array($id, array_map(fn (string $edge) => $node[$edge] ?? null, self::EDGES), true)));
        $wait = count($before) === 1 && $before[0]['type'] === 'wait' && ($before[0]['next'] ?? null) === $id ? $before[0] : null;
        $params = $wait === null ? null : (array) $wait['params'];

        if ($params === null || ! in_array($params['kind'], ['relative_date', 'duration'], true)) {
            throw new UnmappableRule("Versatz: vor {$id} steht kein eigenes Warten");
        }

        if ($params['kind'] === 'relative_date') {
            $own = ($params['direction'] === 'before' ? -1 : 1) * $days;

            foreach ($graph['nodes'] as $other) {
                $otherParams = (array) $other['params'];

                if ($other['id'] === $wait['id'] || $other['type'] !== 'wait' || ($otherParams['kind'] ?? null) !== 'relative_date' || $otherParams['anchor'] !== $params['anchor']) {
                    continue;
                }

                $at = ($otherParams['direction'] === 'before' ? -1 : 1) * $this->days($otherParams);

                if (($this->reaches($graph, $other['id'], $wait['id']) && $at >= $own) || ($this->reaches($graph, $wait['id'], $other['id']) && $at <= $own)) {
                    throw new UnmappableRule("Versatz bricht die Reihenfolge der Wartezeiten ({$other['id']})");
                }
            }
        }

        $graph['nodes'][$this->index($graph, $wait['id'])]['params'] = [...$params, 'amount' => $days, 'unit' => 'days'];

        return $graph;
    }

    /** @param  array<string, mixed>  $wait */
    private function days(array $wait): int
    {
        return $wait['amount'] * ['days' => 1, 'weeks' => 7, 'months' => 30][$wait['unit']];
    }

    /** @param  array<string, mixed>  $graph */
    private function reaches(array $graph, string $from, string $to, array $seen = []): bool
    {
        $node = $this->node($graph, $from);

        foreach (self::EDGES as $edge) {
            $next = $node[$edge] ?? null;

            if ($next === $to || ($next !== null && ! in_array($next, $seen, true) && $this->reaches($graph, $next, $to, [...$seen, $next]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return ?array<string, mixed>
     */
    private function node(array $graph, string $id): ?array
    {
        return collect($graph['nodes'])->firstWhere('id', $id);
    }

    /** @param  array<string, mixed>  $graph */
    private function index(array $graph, string $id): int
    {
        return array_search($id, array_column($graph['nodes'], 'id'), true);
    }

    /**
     * @param  array<string, mixed>  $graph
     *
     * @throws UnmappableRule
     */
    private function assertValid(array $graph): void
    {
        $errors = $this->check->errors($graph);

        if ($errors !== []) {
            throw new UnmappableRule($errors[0]['message']);
        }
    }

    /**
     * The columns that differ from the shipped rule in the studio's register.
     * The name and is_active say nothing about what the rule does.
     *
     * @return list<string>
     */
    private function changed(AutomationRule $rule): array
    {
        $entry = collect(config('automation.rules'))->firstWhere('key', $rule->key);
        $register = StudioSettings::current()->client_register;
        $entry = array_map(fn ($value) => is_array($value) ? $value[$register] : $value, $entry);
        $client = ($entry['recipient_type'] ?? AutomationRecipient::Client) === AutomationRecipient::Client;
        $entry += ['recipient_type' => AutomationRecipient::Client, 'action' => $client ? AutomationAction::MailDraft : AutomationAction::Notice];

        return array_values(array_filter(
            array_diff(self::COLUMNS, ['name', 'is_active']),
            fn (string $column) => $this->plain($rule->{$column}) !== $this->plain($entry[$column] ?? null),
        ));
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    public function checksum(AutomationRule $rule): string
    {
        return hash('sha256', json_encode(array_map(fn (string $column) => $rule->getRawOriginal($column), self::COLUMNS)));
    }

    /**
     * @param  list<string>  $nodes
     * @return Row
     */
    private function row(AutomationRule $rule, LegacyRuleOutcome $outcome, ?string $workflow, array $nodes, ?string $note): array
    {
        return ['rule' => $rule->name, 'key' => $rule->key, 'outcome' => $outcome->value, 'workflow' => $workflow, 'nodes' => $nodes, 'note' => $note];
    }
}
