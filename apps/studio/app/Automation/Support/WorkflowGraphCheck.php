<?php

namespace App\Automation\Support;

/**
 * The structural half of resources/js/lib/workflow/validate.ts, with its
 * codes and messages: what the interpreter needs to walk a graph without
 * looping or losing its place. Publishing runs in PHP and the production
 * image has no Node, so the zod parameter checks stay with the editor and API.
 */
class WorkflowGraphCheck
{
    private const EDGES = ['next', 'then', 'else', 'on_event', 'on_timeout', 'free', 'booked', 'short_notice'];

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
        if (($graph['schema_version'] ?? null) !== 1 || ! array_is_list($graph['nodes'] ?? null) || $graph['nodes'] === []) {
            return [$this->error(null, 'invalid_shape', 'Unbekannte Form des Workflows.')];
        }

        $errors = [];
        $byId = [];

        foreach ($graph['nodes'] as $node) {
            if (! is_string($node['id'] ?? null) || ! in_array($node['type'] ?? null, ['trigger', 'action', 'wait', 'branch', 'calendar', 'end'], true)) {
                return [$this->error(null, 'invalid_shape', 'Unbekannte Form eines Schritts.')];
            }

            if (isset($byId[$node['id']])) {
                $errors[] = $this->error($node['id'], 'duplicate_id', 'Die ID kommt mehrfach vor.');
            }

            $byId[$node['id']] = $node;

            if ($node['type'] === 'wait' && ! $this->amountValid((array) ($node['params'] ?? []))) {
                $errors[] = $this->error($node['id'], 'invalid_shape', 'Bitte eine Anzahl eingeben.');
            }

            $days = ((array) ($node['params'] ?? []))['short_notice_days'] ?? null;

            if ($node['type'] === 'calendar' && $days !== null && (! is_int($days) || $days < 1 || $days > 365)) {
                $errors[] = $this->error($node['id'], 'invalid_shape', 'Ungültige Angabe in „short_notice_days“.');
            }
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

                if (! in_array($edge, $this->expectedEdges($node), true)) {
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

            if (array_filter($edges, fn (string $edge) => ! isset($byId[$node[$edge] ?? null])) !== []) {
                $errors[] = $this->error($node['id'], 'path_not_ending', 'Dieser Zweig endet nicht. Füge „Ende“ hinzu.');
            }

            foreach ($edges as $edge) {
                if (isset($byId[$node[$edge] ?? null])) {
                    $walk($byId[$node[$edge]]);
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
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function expectedEdges(array $node): array
    {
        return match ($node['type']) {
            'end' => [],
            'branch' => ['then', 'else'],
            'calendar' => ['free', 'booked', 'short_notice'],
            'wait' => ($node['params']['kind'] ?? null) === 'event' ? ['on_event', 'on_timeout'] : ['next'],
            default => ['next'],
        };
    }

    /** @return array{node_id: ?string, code: string, message: string} */
    /** @param  array<string, mixed>  $params */
    private function amountValid(array $params): bool
    {
        return match ($params['kind'] ?? null) {
            'duration' => is_int($params['amount'] ?? null) && $params['amount'] >= 1,
            'relative_date' => is_int($params['amount'] ?? null) && $params['amount'] >= 0,
            'event' => ! isset($params['timeout']) || (is_int(((array) $params['timeout'])['amount'] ?? null) && ((array) $params['timeout'])['amount'] >= 1),
            default => true,
        };
    }

    private function error(?string $nodeId, string $code, string $message): array
    {
        return ['node_id' => $nodeId, 'code' => $code, 'message' => $message];
    }
}
