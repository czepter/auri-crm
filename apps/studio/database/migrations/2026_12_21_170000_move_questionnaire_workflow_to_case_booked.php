<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

return new class extends Migration
{
    private const STANDARD = ['kind' => 'event', 'event' => 'quote_accepted', 'filters' => []];

    public function up(): void
    {
        DB::transaction(function () {
            foreach (DB::table('workflow_definitions')->where('source_template_key', 'fragebogen')->get() as $definition) {
                $adapted = false;
                $next = DB::table('workflow_versions')->where('workflow_definition_id', $definition->id)->max('version') + 1;

                $rows = DB::table('workflow_versions')
                    ->where('workflow_definition_id', $definition->id)
                    ->whereIn('status', ['draft', 'published'])
                    ->get();

                foreach ($rows as $row) {
                    $graph = json_decode($row->graph);
                    $trigger = collect($graph->nodes)->first(fn ($node) => $node->type === 'trigger');

                    if ($trigger === null || (array) $trigger->params != self::STANDARD) {
                        continue;
                    }

                    $trigger->params->event = 'case_booked';
                    $encoded = json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $templateVersion = $row->source_template_version == 2 ? 3 : $row->source_template_version;
                    $adapted = true;

                    if ($row->status === 'draft') {
                        DB::table('workflow_versions')->where('id', $row->id)->update([
                            'graph' => $encoded,
                            'source_template_version' => $templateVersion,
                            'updated_at' => now(),
                        ]);

                        continue;
                    }

                    // The published graph is frozen; the new trigger ships as a new version.
                    DB::table('workflow_versions')->where('id', $row->id)->update(['status' => 'archived', 'updated_at' => now()]);
                    DB::table('workflow_versions')->insert([
                        'tenant_id' => $row->tenant_id,
                        'public_id' => (string) new Cuid2,
                        'workflow_definition_id' => $definition->id,
                        'version' => $next++,
                        'status' => 'published',
                        'graph' => $encoded,
                        'validated_at' => now(),
                        'published_at' => now(),
                        'source_template_version' => $templateVersion,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // A draft stays the newest version, as the editor numbers it.
                DB::table('workflow_versions')
                    ->where('workflow_definition_id', $definition->id)
                    ->where('status', 'draft')
                    ->where('version', '<', $next - 1)
                    ->update(['version' => $next]);

                if ($adapted && $definition->source_template_version == 2) {
                    DB::table('workflow_definitions')->where('id', $definition->id)->update(['source_template_version' => 3]);
                }
            }
        });
    }

    public function down(): void
    {
        // Deliberately empty: the old trigger would release the questionnaire for quotes that never book.
    }
};
