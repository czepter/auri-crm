<?php

namespace App\Automation\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * A graph as an array, except that a node's empty params stay an object:
 * decoded as an array, the end node's {} would leave as [] and fail the
 * editor's schema (AURIC-189). Versions stored as [] before read the same.
 *
 * @implements CastsAttributes<array<string, mixed>, array<string, mixed>>
 */
class WorkflowGraph implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $value === null ? null : $this->objectParams(json_decode($value, true));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : json_encode($this->objectParams($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    private function objectParams(array $graph): array
    {
        foreach ($graph['nodes'] ?? [] as $i => $node) {
            if (is_array($node) && ($node['params'] ?? null) === []) {
                $graph['nodes'][$i]['params'] = new stdClass;
            }
        }

        return $graph;
    }
}
