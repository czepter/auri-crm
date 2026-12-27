<?php

namespace App\Automation\Support;

use stdClass;

/**
 * The structural and parameter contract of resources/js/lib/workflow/validate.ts
 * and resources/workflow/contract.json: what the interpreter needs to walk a
 * graph without looping, losing its place, or freezing malformed node params.
 */
class WorkflowGraphCheck
{
    private const EDGES = ['next', 'then', 'else', 'on_event', 'on_timeout', 'free', 'booked', 'short_notice'];

    private const TRIGGER_EVENTS = [
        'inquiry_received', 'quote_sent', 'quote_accepted', 'case_booked', 'installment_created',
        'payment_received', 'questionnaire_submitted', 'shoot_scheduled', 'shoot_status_changed',
        'shoot_completed', 'gallery_published', 'album_ordered', 'message_received', 'task_completed',
        'campaign_created', 'voucher_issued',
    ];

    private const WAIT_EVENTS = [
        'customer_replied', 'studio_replied', 'task_completed', 'quote_accepted',
        'payment_received', 'questionnaire_submitted', 'shoot_status_changed',
    ];

    private const ANCHORS = [
        'inquiry_captured', 'quote_valid_until', 'installment_due', 'questionnaire_due', 'shoot_date',
        'delivered', 'gallery_expiry', 'recurring_date', 'campaign_date', 'voucher_expiry',
    ];

    private const YEARLY_ANCHORS = ['wedding_date', 'birth_date', 'shoot_date'];

    private const SIMPLE_CONDITIONS = [
        'customer_replied', 'appointment_exists', 'appointment_past', 'quote_accepted', 'payment_open',
        'questionnaire_open', 'gallery_published', 'wish_date_known', 'calendar_free', 'calendar_conflict',
        'short_notice', 'care_mail_allowed', 'sales_opt_in', 'review_marked', 'first_occurrence', 'voucher_open',
    ];

    private const MAX_WAIT = [
        'hours' => 8760,
        'days' => 365,
        'weeks' => 52,
        'months' => 12,
    ];

    /** A draft is never stored with an empty wait amount, so it cannot turn into 0 on the way. */
    public const AMOUNT_RULES = [
        'graph.nodes.*.params.amount' => ['sometimes', 'integer', 'min:0'],
        'graph.nodes.*.params.timeout.amount' => ['sometimes', 'integer', 'min:1'],
    ];

    public const AMOUNT_MESSAGES = [
        'graph.nodes.*.params.amount' => 'Bitte eine Anzahl eingeben.',
        'graph.nodes.*.params.timeout.amount' => 'Bitte eine Anzahl eingeben.',
    ];

    /**
     * @param  array<string, mixed>  $graph
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    public function errors(array $graph): array
    {
        if (
            ($graph['schema_version'] ?? null) !== 1
            || ! array_is_list($graph['nodes'] ?? null)
            || $graph['nodes'] === []
            || array_diff(array_keys($graph), ['schema_version', 'nodes']) !== []
        ) {
            return [$this->error(null, 'invalid_shape', 'Unbekannte Form des Workflows.')];
        }

        $errors = [];
        $byId = [];
        $allowedNodeKeys = ['id', 'type', 'label', 'params', ...self::EDGES];

        foreach ($graph['nodes'] as $node) {
            if (
                ! is_array($node)
                || ! is_string($node['id'] ?? null)
                || $node['id'] === ''
                || ! in_array($node['type'] ?? null, ['trigger', 'action', 'wait', 'branch', 'calendar', 'end'], true)
            ) {
                return [$this->error(null, 'invalid_shape', 'Unbekannte Form eines Schritts.')];
            }

            if (isset($byId[$node['id']])) {
                $errors[] = $this->error($node['id'], 'duplicate_id', 'Die ID kommt mehrfach vor.');
            }

            $byId[$node['id']] = $node;

            if (array_diff(array_keys($node), $allowedNodeKeys) !== []) {
                $errors[] = $this->error($node['id'], 'invalid_shape', 'Unbekannte Form eines Schritts.');
            }

            if (array_key_exists('label', $node) && $node['label'] !== null && ! is_string($node['label'])) {
                $errors[] = $this->error($node['id'], 'invalid_shape', 'Ungültige Angabe in „label“.');
            }

            if (! array_key_exists('params', $node) || (! is_array($node['params']) && ! $node['params'] instanceof stdClass)) {
                $errors[] = $this->error($node['id'], 'field_required', 'Pflichtfeld „params“ fehlt.');

                continue;
            }

            $params = $node['params'] instanceof stdClass ? (array) $node['params'] : $node['params'];

            if ($params !== [] && array_is_list($params)) {
                $errors[] = $this->error($node['id'], 'invalid_shape', 'Ungültige Angabe in „params“.');

                continue;
            }

            array_push($errors, ...$this->paramErrors($node['id'], $node['type'], $params));
        }

        $triggers = array_values(array_filter($graph['nodes'], fn (array $node) => $node['type'] === 'trigger'));

        if ($triggers === []) {
            $errors[] = $this->error(null, 'trigger_missing', 'Der Workflow braucht einen Auslöser.');
        }

        foreach (array_slice($triggers, 1) as $extra) {
            $errors[] = $this->error($extra['id'], 'trigger_multiple', 'Nur ein Auslöser ist erlaubt.');
        }

        foreach ($graph['nodes'] as $node) {
            foreach (self::EDGES as $edge) {
                $target = $node[$edge] ?? null;

                if ($target === null) {
                    continue;
                }

                if (! is_string($target) || $target === '') {
                    $errors[] = $this->error($node['id'], 'invalid_shape', "Ungültige Angabe in „{$edge}“.");
                } elseif (! in_array($edge, $this->expectedEdges($node), true)) {
                    $errors[] = $this->error($node['id'], 'edge_unexpected', "„{$edge}“ passt nicht zu diesem Schritt.");
                } elseif (! isset($byId[$target])) {
                    $errors[] = $this->error($node['id'], 'edge_target_unknown', "„{$edge}“ zeigt auf einen Schritt, den es nicht gibt.");
                }
            }
        }

        if ($triggers === []) {
            return $errors;
        }

        $reached = [];
        $onPath = [];
        $walk = function (array $node) use (&$walk, &$reached, &$onPath, &$errors, $byId) {
            if (isset($onPath[$node['id']])) {
                $errors[] = $this->error($node['id'], 'cycle', 'Der Ablauf führt im Kreis.');

                return;
            }

            if (isset($reached[$node['id']])) {
                return;
            }

            $reached[$node['id']] = $onPath[$node['id']] = true;
            $edges = $this->expectedEdges($node);

            if (array_filter($edges, fn (string $edge) => ! is_string($node[$edge] ?? null) || ! isset($byId[$node[$edge]])) !== []) {
                $errors[] = $this->error($node['id'], 'path_not_ending', 'Dieser Zweig endet nicht. Füge „Ende“ hinzu.');
            }

            foreach ($edges as $edge) {
                $target = $node[$edge] ?? null;
                if (is_string($target) && isset($byId[$target])) {
                    $walk($byId[$target]);
                }
            }

            unset($onPath[$node['id']]);
        };
        $walk($triggers[0]);

        foreach (array_keys($byId) as $id) {
            if (! isset($reached[$id])) {
                $errors[] = $this->error((string) $id, 'unreachable', 'Dieser Schritt wird nie erreicht.');
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function paramErrors(string $nodeId, string $type, array $params): array
    {
        return match ($type) {
            'trigger' => $this->triggerErrors($nodeId, $params),
            'branch' => $this->branchErrors($nodeId, $params),
            'wait' => $this->waitErrors($nodeId, $params),
            'action' => $this->actionErrors($nodeId, $params),
            'calendar' => $this->calendarErrors($nodeId, $params),
            'end' => $params === [] ? [] : [$this->error($nodeId, 'invalid_shape', 'Ungültige Angabe in „params“.')],
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function triggerErrors(string $nodeId, array $params): array
    {
        $kind = $params['kind'] ?? null;

        if ($kind === null || $kind === '') {
            return [$this->required($nodeId, 'kind')];
        }

        return match ($kind) {
            'event' => [
                ...$this->unknownKeys($nodeId, $params, ['kind', 'event', 'filters']),
                ...$this->enumField($nodeId, $params, 'event', self::TRIGGER_EVENTS),
                ...$this->conditionListErrors($nodeId, $params, 'filters'),
            ],
            'yearly' => [
                ...$this->unknownKeys($nodeId, $params, ['kind', 'anchor', 'filters']),
                ...$this->enumField($nodeId, $params, 'anchor', self::YEARLY_ANCHORS),
                ...$this->conditionListErrors($nodeId, $params, 'filters'),
            ],
            'schedule' => [
                ...$this->unknownKeys($nodeId, $params, ['kind', 'every']),
                ...$this->enumField($nodeId, $params, 'every', ['quarter', 'year']),
            ],
            default => [$this->invalid($nodeId, 'kind')],
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function branchErrors(string $nodeId, array $params): array
    {
        return [
            ...$this->unknownKeys($nodeId, $params, ['match', 'rules']),
            ...$this->enumField($nodeId, $params, 'match', ['all', 'any']),
            ...$this->conditionListErrors($nodeId, $params, 'rules'),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function waitErrors(string $nodeId, array $params): array
    {
        $kind = $params['kind'] ?? null;

        if ($kind === null || $kind === '') {
            return [$this->required($nodeId, 'kind')];
        }

        return match ($kind) {
            'duration' => $this->durationWaitErrors($nodeId, $params),
            'relative_date' => $this->relativeDateWaitErrors($nodeId, $params),
            'event' => $this->eventWaitErrors($nodeId, $params),
            default => [$this->invalid($nodeId, 'kind')],
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function durationWaitErrors(string $nodeId, array $params): array
    {
        $errors = [
            ...$this->unknownKeys($nodeId, $params, ['kind', 'amount', 'unit', 'time']),
            ...$this->enumField($nodeId, $params, 'unit', ['hours', 'days', 'weeks', 'months']),
            ...$this->timeField($nodeId, $params),
        ];

        $amount = $params['amount'] ?? null;
        if (! is_int($amount) || $amount < 1) {
            $errors[] = $this->error($nodeId, $amount === null ? 'field_required' : 'invalid_shape', 'Bitte eine Anzahl eingeben.');
        } elseif (is_string($params['unit'] ?? null) && isset(self::MAX_WAIT[$params['unit']]) && $amount > self::MAX_WAIT[$params['unit']]) {
            $errors[] = $this->error($nodeId, 'wait_too_long', 'Höchstens ein Jahr warten.');
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function relativeDateWaitErrors(string $nodeId, array $params): array
    {
        $errors = [
            ...$this->unknownKeys($nodeId, $params, ['kind', 'amount', 'unit', 'direction', 'anchor', 'time']),
            ...$this->enumField($nodeId, $params, 'unit', ['days', 'weeks', 'months']),
            ...$this->enumField($nodeId, $params, 'direction', ['before', 'after']),
            ...$this->enumField($nodeId, $params, 'anchor', self::ANCHORS),
            ...$this->timeField($nodeId, $params),
        ];

        $amount = $params['amount'] ?? null;
        if (! is_int($amount) || $amount < 0) {
            $errors[] = $this->error($nodeId, $amount === null ? 'field_required' : 'invalid_shape', 'Bitte eine Anzahl eingeben.');
        } elseif (is_string($params['unit'] ?? null) && isset(self::MAX_WAIT[$params['unit']]) && $amount > self::MAX_WAIT[$params['unit']]) {
            $errors[] = $this->error($nodeId, 'wait_too_long', 'Höchstens ein Jahr warten.');
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function eventWaitErrors(string $nodeId, array $params): array
    {
        $errors = [
            ...$this->unknownKeys($nodeId, $params, ['kind', 'event', 'timeout']),
            ...$this->enumField($nodeId, $params, 'event', self::WAIT_EVENTS),
        ];

        if (! array_key_exists('timeout', $params) || $params['timeout'] === null) {
            $errors[] = $this->error($nodeId, 'wait_limit_missing', 'Warten auf ein Ereignis braucht ein Zeitlimit.');

            return $errors;
        }

        $timeout = $params['timeout'] instanceof stdClass ? (array) $params['timeout'] : $params['timeout'];

        if (! is_array($timeout) || ($timeout !== [] && array_is_list($timeout))) {
            $errors[] = $this->invalid($nodeId, 'timeout');

            return $errors;
        }

        array_push(
            $errors,
            ...$this->unknownKeys($nodeId, $timeout, ['amount', 'unit']),
            ...$this->enumField($nodeId, $timeout, 'unit', ['hours', 'days', 'weeks', 'months']),
        );

        $amount = $timeout['amount'] ?? null;
        if (! is_int($amount) || $amount < 1) {
            $errors[] = $this->error($nodeId, $amount === null ? 'field_required' : 'invalid_shape', 'Bitte eine Anzahl eingeben.');
        } elseif (is_string($timeout['unit'] ?? null) && isset(self::MAX_WAIT[$timeout['unit']]) && $amount > self::MAX_WAIT[$timeout['unit']]) {
            $errors[] = $this->error($nodeId, 'wait_too_long', 'Höchstens ein Jahr warten.');
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function actionErrors(string $nodeId, array $params): array
    {
        $kind = $params['kind'] ?? null;

        if (! is_string($kind) || ! in_array($kind, ['message', 'manual_send', 'task', 'note', 'set_status', 'notify_team', 'release_questionnaire'], true)) {
            return [$this->error($nodeId, 'action_unknown', 'Unbekannte Aktion.')];
        }

        $errors = $this->optionalBool($nodeId, $params, 'off');

        return [
            ...$errors,
            ...match ($kind) {
                'message' => [
                    ...$this->unknownKeys($nodeId, $params, ['kind', 'off', 'channel', 'subject', 'body', 'stop_on_reply', 'ai', 'sales']),
                    ...$this->enumField($nodeId, $params, 'channel', ['mail', 'whatsapp']),
                    ...$this->requiredString($nodeId, $params, 'body'),
                    ...$this->requiredBool($nodeId, $params, 'stop_on_reply'),
                    ...$this->optionalString($nodeId, $params, 'subject'),
                    ...(($params['channel'] ?? null) === 'mail' && (! is_string($params['subject'] ?? null) || trim($params['subject']) === '')
                        ? [$this->required($nodeId, 'subject')]
                        : []),
                    ...$this->optionalBool($nodeId, $params, 'ai'),
                    ...$this->optionalBool($nodeId, $params, 'sales'),
                ],
                'manual_send' => [
                    ...$this->unknownKeys($nodeId, $params, ['kind', 'off', 'channel', 'body']),
                    ...$this->enumField($nodeId, $params, 'channel', ['whatsapp', 'sms', 'instagram']),
                    ...$this->requiredString($nodeId, $params, 'body'),
                ],
                'task' => [
                    ...$this->unknownKeys($nodeId, $params, ['kind', 'off', 'title', 'due_in_days', 'assignee', 'waits_on_previous']),
                    ...$this->requiredString($nodeId, $params, 'title'),
                    ...$this->intRange($nodeId, $params, 'due_in_days', 0, 365),
                    ...$this->optionalString($nodeId, $params, 'assignee'),
                    ...$this->optionalBool($nodeId, $params, 'waits_on_previous'),
                ],
                'note', 'notify_team' => [
                    ...$this->unknownKeys($nodeId, $params, ['kind', 'off', 'text']),
                    ...$this->requiredString($nodeId, $params, 'text'),
                ],
                'set_status' => [
                    ...$this->unknownKeys($nodeId, $params, ['kind', 'off', 'stage']),
                    ...$this->requiredString($nodeId, $params, 'stage'),
                ],
                'release_questionnaire' => $this->unknownKeys($nodeId, $params, ['kind', 'off']),
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function calendarErrors(string $nodeId, array $params): array
    {
        $errors = $this->unknownKeys($nodeId, $params, ['short_notice_days']);
        $days = $params['short_notice_days'] ?? null;

        if ($days !== null && (! is_int($days) || $days < 1 || $days > 365)) {
            $errors[] = $this->invalid($nodeId, 'short_notice_days');
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function conditionListErrors(string $nodeId, array $params, string $field): array
    {
        if (! array_key_exists($field, $params) || $params[$field] === null) {
            return [$this->required($nodeId, $field)];
        }

        if (! is_array($params[$field]) || ! array_is_list($params[$field])) {
            return [$this->invalid($nodeId, $field)];
        }

        $errors = [];
        foreach ($params[$field] as $rule) {
            $rule = $rule instanceof stdClass ? (array) $rule : $rule;

            if (! is_array($rule) || ($rule !== [] && array_is_list($rule))) {
                $errors[] = $this->invalid($nodeId, $field);

                continue;
            }

            array_push($errors, ...$this->conditionErrors($nodeId, $rule));
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function conditionErrors(string $nodeId, array $rule): array
    {
        $condition = $rule['condition'] ?? null;

        if (! is_string($condition)) {
            return [$this->error($nodeId, 'condition_unknown', 'Unbekannte Bedingung.')];
        }

        if (in_array($condition, self::SIMPLE_CONDITIONS, true)) {
            return [
                ...$this->unknownKeys($nodeId, $rule, ['condition', 'is']),
                ...$this->requiredBool($nodeId, $rule, 'is'),
            ];
        }

        if ($condition === 'project_type') {
            $errors = $this->unknownKeys($nodeId, $rule, ['condition', 'values']);
            $values = $rule['values'] ?? null;

            if ($values === null) {
                $errors[] = $this->required($nodeId, 'values');
            } elseif (! is_array($values) || $values === [] || ! array_is_list($values) || array_any($values, fn ($v) => ! is_string($v) || trim($v) === '')) {
                $errors[] = $this->invalid($nodeId, 'values');
            }

            return $errors;
        }

        if ($condition === 'contact_within_days') {
            return [
                ...$this->unknownKeys($nodeId, $rule, ['condition', 'days', 'is']),
                ...$this->intRange($nodeId, $rule, 'days', 1, 365),
                ...$this->requiredBool($nodeId, $rule, 'is'),
            ];
        }

        return [$this->error($nodeId, 'condition_unknown', 'Unbekannte Bedingung.')];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $allowed
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function unknownKeys(string $nodeId, array $params, array $allowed): array
    {
        return array_values(array_map(
            fn (string $key) => $this->invalid($nodeId, $key),
            array_diff(array_keys($params), $allowed),
        ));
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $values
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function enumField(string $nodeId, array $params, string $field, array $values): array
    {
        $value = $params[$field] ?? null;

        if ($value === null || $value === '') {
            return [$this->required($nodeId, $field)];
        }

        return is_string($value) && in_array($value, $values, true) ? [] : [$this->invalid($nodeId, $field)];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function requiredString(string $nodeId, array $params, string $field): array
    {
        if (! array_key_exists($field, $params) || $params[$field] === null) {
            return [$this->required($nodeId, $field)];
        }

        if (! is_string($params[$field])) {
            return [$this->invalid($nodeId, $field)];
        }

        return trim($params[$field]) === '' ? [$this->required($nodeId, $field)] : [];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function optionalString(string $nodeId, array $params, string $field): array
    {
        return array_key_exists($field, $params) && $params[$field] !== null && ! is_string($params[$field])
            ? [$this->invalid($nodeId, $field)]
            : [];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function requiredBool(string $nodeId, array $params, string $field): array
    {
        if (! array_key_exists($field, $params) || $params[$field] === null) {
            return [$this->required($nodeId, $field)];
        }

        return is_bool($params[$field]) ? [] : [$this->invalid($nodeId, $field)];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function optionalBool(string $nodeId, array $params, string $field): array
    {
        return array_key_exists($field, $params) && $params[$field] !== null && ! is_bool($params[$field])
            ? [$this->invalid($nodeId, $field)]
            : [];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function intRange(string $nodeId, array $params, string $field, int $min, int $max): array
    {
        if (! array_key_exists($field, $params) || $params[$field] === null) {
            return [$this->required($nodeId, $field)];
        }

        return is_int($params[$field]) && $params[$field] >= $min && $params[$field] <= $max
            ? []
            : [$this->invalid($nodeId, $field)];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{node_id: ?string, code: string, message: string}>
     */
    private function timeField(string $nodeId, array $params): array
    {
        if (! array_key_exists('time', $params) || $params['time'] === null) {
            return [];
        }

        return is_string($params['time']) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $params['time']) === 1
            ? []
            : [$this->invalid($nodeId, 'time')];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function expectedEdges(array $node): array
    {
        $params = isset($node['params']) && ($node['params'] instanceof stdClass || is_array($node['params']))
            ? (array) $node['params']
            : [];

        return match ($node['type']) {
            'end' => [],
            'branch' => ['then', 'else'],
            'calendar' => ['free', 'booked', 'short_notice'],
            'wait' => ($params['kind'] ?? null) === 'event' ? ['on_event', 'on_timeout'] : ['next'],
            default => ['next'],
        };
    }

    /** @return array{node_id: ?string, code: string, message: string} */
    private function required(?string $nodeId, string $field): array
    {
        return $this->error($nodeId, 'field_required', $field === 'amount' ? 'Bitte eine Anzahl eingeben.' : "Pflichtfeld „{$field}“ fehlt.");
    }

    /** @return array{node_id: ?string, code: string, message: string} */
    private function invalid(?string $nodeId, string $field): array
    {
        return $this->error($nodeId, 'invalid_shape', $field === 'amount' ? 'Bitte eine Anzahl eingeben.' : "Ungültige Angabe in „{$field}“.");
    }

    /** @return array{node_id: ?string, code: string, message: string} */
    private function error(?string $nodeId, string $code, string $message): array
    {
        return ['node_id' => $nodeId, 'code' => $code, 'message' => $message];
    }
}
