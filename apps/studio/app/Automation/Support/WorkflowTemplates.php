<?php

namespace App\Automation\Support;

use App\Automation\Actions\Workflow\MessageAction;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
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

    /** What a newer standard would change in a studio's copy; null while the copy is current. */
    public function update(WorkflowDefinition $workflow): ?array
    {
        $template = $workflow->source_template_key === null ? null : $this->find($workflow->source_template_key);

        if ($template === null || $workflow->source_template_version >= $template['version']) {
            return null;
        }

        $versions = $workflow->versions()->orderByDesc('version')->get();
        $draft = $versions->firstWhere('status', WorkflowVersionStatus::Draft);
        $current = ($versions->firstWhere('status', WorkflowVersionStatus::Published) ?? $draft)?->graph;
        $standard = $this->graph($template);

        // The sender strips a typed greeting, so a copy differing only by one behaves like the standard.
        if ($current !== null && $this->withoutGreetings($current) == $this->withoutGreetings($standard)) {
            return null;
        }

        return [
            'current' => $current,
            'standard' => $standard,
            'liveVersion' => $versions->firstWhere('status', WorkflowVersionStatus::Published)?->version,
            'draftVersion' => $draft?->version,
            'nextVersion' => $draft?->version ?? ($versions->first()?->version ?? 0) + 1,
        ];
    }

    /** @return array<string, mixed> */
    private function withoutGreetings(array $graph): array
    {
        $graph = json_decode(json_encode($graph, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        foreach ($graph['nodes'] as &$node) {
            if (($node['params']['kind'] ?? null) === 'message' && ($node['params']['channel'] ?? null) === 'mail' && is_string($node['params']['body'] ?? null)) {
                $node['params']['body'] = MessageAction::withoutTypedGreeting($node['params']['body']);
            }
        }

        return $graph;
    }
}
