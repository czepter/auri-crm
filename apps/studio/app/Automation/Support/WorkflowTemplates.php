<?php

namespace App\Automation\Support;

use App\Models\StudioSettings;
use stdClass;

/**
 * The standard workflows in resources/workflows, one file each. A file's
 * version goes up whenever its graph changes; a studio's copy remembers the
 * version it came from, and a newer file is only offered, never merged.
 */
class WorkflowTemplates
{
    /** @return list<array{key: string, name: string, version: int, graph: array<string, mixed>, formal: array<string, array<string, string>>}> */
    public function all(): array
    {
        return array_map(
            fn (string $file) => json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR),
            glob(resource_path('workflows/*.json')),
        );
    }

    /** @return array{key: string, name: string, version: int, graph: array<string, mixed>, formal: array<string, array<string, string>>}|null */
    public function find(string $key): ?array
    {
        return collect($this->all())->firstWhere('key', $key);
    }

    /**
     * The graph in the studio's register: the file carries the informal
     * texts and, per node, the fields that differ when the studio says Sie.
     *
     * @param  array{graph: array<string, mixed>, formal: array<string, array<string, string>>}  $template
     * @return array<string, mixed>
     */
    public function graph(array $template): array
    {
        $graph = $template['graph'];
        $formal = StudioSettings::current()->client_register === 'formal';

        foreach ($graph['nodes'] as &$node) {
            $params = [...$node['params'], ...($formal ? $template['formal'][$node['id']] ?? [] : [])];
            // The shape WorkflowGraph serves, so a template compares equal to the version seeded from it.
            $node['params'] = $params === [] ? new stdClass : $params;
        }

        return $graph;
    }
}
