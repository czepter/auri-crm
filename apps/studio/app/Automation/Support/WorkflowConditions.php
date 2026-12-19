<?php

namespace App\Automation\Support;

use App\Automation\Enums\AutomationCondition;
use App\Crm\Models\ClientCase;

/**
 * Evaluates a branch's rules when the run reaches it, never earlier.
 * null means a rule could not be answered; the run then stops instead of
 * guessing a side.
 */
class WorkflowConditions
{
    public function __construct(private readonly AutomationConditions $conditions) {}

    /** @param  list<array<string, mixed>>  $rules */
    public function holds(string $match, array $rules, ClientCase $case): ?bool
    {
        $results = array_map(fn (array $rule) => $this->rule($rule, $case), $rules);

        if (in_array(null, $results, true)) {
            return null;
        }

        return $match === 'all' ? ! in_array(false, $results, true) : in_array(true, $results, true);
    }

    /** @param  array<string, mixed>  $rule */
    private function rule(array $rule, ClientCase $case): ?bool
    {
        $value = match ($rule['condition']) {
            'payment_open' => $this->conditions->holds(AutomationCondition::PaymentOpen, $case),
            'questionnaire_open' => $this->conditions->holds(AutomationCondition::QuestionnaireOpen, $case),
            'project_type' => in_array($case->type?->key, $rule['values'], true),
            default => null,
        };

        return $value === null || ! array_key_exists('is', $rule) ? $value : $value === $rule['is'];
    }
}
