<?php

namespace App\Automation\Support;

use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationCondition;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\AutomationTriggerType;
use App\Automation\Models\AutomationRule;
use App\Crm\Events\LeadCaptured;

/** A legacy rule as a workflow of its own: trigger, wait, optional branch, action, end. */
class LegacyRuleGraph
{
    /** Anchor => trigger event, wait kind, anchor of a relative_date wait. */
    private const DATES = [
        'per_shoot' => ['shoot_scheduled', 'relative_date', 'shoot_date'],
        'primary_shoot' => ['shoot_scheduled', 'relative_date', 'shoot_date'],
        'quote_validity' => ['quote_sent', 'relative_date', 'quote_valid_until'],
        'installment_due' => ['installment_created', 'relative_date', 'installment_due'],
        'gallery_expiry' => ['gallery_published', 'relative_date', 'gallery_expiry'],
        // The only event a run can resolve the delivered date from: it fires on every status change, the runs of the others stop.
        'delivered' => ['shoot_status_changed', 'relative_date', 'delivered'],
        'quote_sent' => ['quote_sent', 'duration', null],
        'inquiry_captured' => ['inquiry_received', 'duration', null],
    ];

    public function __construct(private readonly LegacyRuleText $text) {}

    /**
     * @return array<string, mixed>
     *
     * @throws UnmappableRule
     */
    public function __invoke(AutomationRule $rule): array
    {
        [$event, $wait] = $this->trigger($rule);
        $branch = $this->branch($rule);

        $nodes = [[
            'id' => 'start',
            'type' => 'trigger',
            'params' => [
                'kind' => 'event',
                'event' => $event,
                'filters' => $rule->project_type === null ? [] : [['condition' => 'project_type', 'values' => [$rule->project_type]]],
            ],
        ]];

        if ($wait !== null) {
            $nodes[] = ['id' => 'warten', 'type' => 'wait', 'params' => $wait];
        }

        if ($branch !== null) {
            $nodes[] = ['id' => 'pruefen', 'type' => 'branch', 'params' => $branch, 'then' => 'aktion', 'else' => 'ende_nein'];
        }

        $nodes[] = ['id' => 'aktion', 'type' => 'action', 'params' => $this->action($rule)];
        $nodes[] = ['id' => 'ende', 'type' => 'end', 'params' => []];

        if ($branch !== null) {
            $nodes[] = ['id' => 'ende_nein', 'type' => 'end', 'params' => []];
        }

        foreach ($nodes as $i => $node) {
            if (isset($nodes[$i + 1]) && $node['type'] !== 'branch' && $node['type'] !== 'end') {
                $nodes[$i]['next'] = $nodes[$i + 1]['id'];
            }
        }

        return ['schema_version' => 1, 'nodes' => $nodes];
    }

    /** @return array{0: string, 1: ?array<string, mixed>} the trigger event and the wait after it */
    private function trigger(AutomationRule $rule): array
    {
        if ($rule->trigger_type === AutomationTriggerType::Event) {
            return [match ($rule->event_class) {
                LeadCaptured::class => 'inquiry_received',
                default => throw new UnmappableRule('Ereignis '.class_basename((string) $rule->event_class).' hat kein Workflow-Ereignis'),
            }, null];
        }

        [$event, $kind, $anchor] = self::DATES[$rule->anchor->value] ?? throw new UnmappableRule("Bezug {$rule->anchor->value} nicht abbildbar");
        $days = $rule->offset_days;

        if ($days > 365) {
            throw new UnmappableRule('Versatz über 365 Tage');
        }

        if ($kind === 'duration') {
            if ($rule->direction->value !== 'after' || $days < 1) {
                throw new UnmappableRule("Bezug {$rule->anchor->value} nur nach dem Ereignis");
            }

            return [$event, ['kind' => 'duration', 'amount' => $days, 'unit' => 'days', 'time' => '09:00']];
        }

        return [$event, ['kind' => 'relative_date', 'amount' => $days, 'unit' => 'days', 'direction' => $rule->direction->value, 'anchor' => $anchor, 'time' => '09:00']];
    }

    /** @return ?array{match: string, rules: list<array<string, mixed>>} */
    private function branch(AutomationRule $rule): ?array
    {
        $rules = match ($rule->condition) {
            null => null,
            AutomationCondition::QuoteUnanswered => [['condition' => 'quote_accepted', 'is' => false], ['condition' => 'customer_replied', 'is' => false]],
            AutomationCondition::QuestionnaireOpen => [['condition' => 'questionnaire_open', 'is' => true]],
            AutomationCondition::PaymentOpen => [['condition' => 'payment_open', 'is' => true]],
            AutomationCondition::GalleryUnopened => throw new UnmappableRule('Bedingung „Galerie nicht geöffnet“ hat kein Gegenstück'),
        };

        return $rules === null ? null : ['match' => 'all', 'rules' => $rules];
    }

    /** @return array<string, mixed> */
    private function action(AutomationRule $rule): array
    {
        $text = $this->text;

        return match (true) {
            $rule->recipient_type === AutomationRecipient::Client => [
                'kind' => 'message',
                'channel' => 'mail',
                'subject' => $text($rule->notification_subject),
                'body' => $text($rule->notification_body),
                'stop_on_reply' => true,
            ],
            $rule->action === AutomationAction::Task => ['kind' => 'task', 'title' => $text($rule->notification_subject), 'due_in_days' => 0],
            default => ['kind' => 'notify_team', 'text' => $text($rule->notification_body, team: true)],
        };
    }
}
