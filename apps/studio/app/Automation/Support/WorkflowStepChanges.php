<?php

namespace App\Automation\Support;

use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;

/**
 * What an audit row says about a graph edit: which step, by block kind and
 * position. Titles, subjects and bodies are never read, so no mail text and
 * no personal data reaches the log.
 */
final class WorkflowStepChanges
{
    /** @return ?array<string, mixed> the graph an edit starts from: the open draft, else the published version */
    public static function base(WorkflowDefinition $definition): ?array
    {
        return ($definition->versions()->where('status', WorkflowVersionStatus::Draft)->first() ?? $definition->published)?->graph;
    }

    /**
     * @param  ?array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array{steps?: list<array<string, mixed>>}
     */
    public static function context(?array $old, array $new): array
    {
        $steps = self::between($old, $new);

        return $steps === [] ? [] : ['steps' => $steps];
    }

    /**
     * @param  ?array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<array{id: string, kind: string, position: int, change: string, off?: array{bool, bool}, span?: array{array{int, string}, array{int, string}}}>
     */
    public static function between(?array $old, array $new): array
    {
        $before = self::index($old);
        $after = self::index($new);
        $steps = [];

        foreach ($after as $id => [$position, $node]) {
            if (! isset($before[$id])) {
                $steps[] = ['id' => $id, 'kind' => self::kind($node), 'position' => $position, 'change' => 'added'];

                continue;
            }

            $wasOff = self::off($before[$id][1]);
            $isOff = self::off($node);

            if (self::canonical($before[$id][1]) !== self::canonical($node)) {
                $steps[] = ['id' => $id, 'kind' => self::kind($node), 'position' => $position, 'change' => 'changed', ...($wasOff !== $isOff ? ['off' => [$wasOff, $isOff]] : []), ...self::span($before[$id][1], $node)];
            }
        }

        foreach (array_diff_key($before, $after) as $id => [$position, $node]) {
            $steps[] = ['id' => $id, 'kind' => self::kind($node), 'position' => $position, 'change' => 'removed'];
        }

        return $steps;
    }

    /** @return array{span?: array{array{int, string}, array{int, string}}} */
    private static function span(array $old, array $new): array
    {
        if ($new['type'] !== 'wait' || $old['type'] !== 'wait') {
            return [];
        }

        $was = (array) ($old['params'] ?? []);
        $is = (array) ($new['params'] ?? []);

        if (! in_array($was['kind'] ?? null, ['duration', 'relative_date'], true) || ! in_array($is['kind'] ?? null, ['duration', 'relative_date'], true)
            || ! is_int($was['amount'] ?? null) || ! is_int($is['amount'] ?? null) || ! is_string($was['unit'] ?? null) || ! is_string($is['unit'] ?? null)
            || ($was['amount'] === $is['amount'] && $was['unit'] === $is['unit'])) {
            return [];
        }

        return ['span' => [[$was['amount'], $was['unit']], [$is['amount'], $is['unit']]]];
    }

    /** @return array<string, array{int, array<string, mixed>}> */
    private static function index(?array $graph): array
    {
        $index = [];

        foreach (array_values($graph['nodes'] ?? []) as $i => $node) {
            $index[(string) $node['id']] = [$i + 1, $node];
        }

        return $index;
    }

    private static function off(array $node): bool
    {
        return (((array) ($node['params'] ?? []))['off'] ?? false) === true;
    }

    private static function kind(array $node): string
    {
        $params = (array) ($node['params'] ?? []);

        return match ($node['type']) {
            'wait' => 'wait',
            'action' => ($params['kind'] ?? '') === 'message' ? 'message_'.($params['channel'] ?? 'mail') : (string) ($params['kind'] ?? 'action'),
            default => $node['type'],
        };
    }

    private static function canonical(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (is_object($v)) {
                $v = (array) $v;
            }

            if (! is_array($v)) {
                return $v;
            }

            $v = array_map($sort, $v);
            array_is_list($v) || ksort($v);

            return $v;
        };

        return json_encode($sort($value));
    }
}
