<?php

namespace App\Automation\Console\Commands;

use App\Automation\Models\WorkflowDraft;
use Illuminate\Console\Command;

class WorkflowDraftStatsCommand extends Command
{
    protected $signature = 'workflows:draft-stats {--days=28 : Drafts sent within this many days}';

    protected $description = 'Per workflow: drafts sent, and how many of them left unchanged.';

    public function handle(): int
    {
        $rows = WorkflowDraft::query()
            ->join('workflow_runs', 'workflow_runs.id', '=', 'workflow_drafts.workflow_run_id')
            ->join('workflow_definitions', 'workflow_definitions.id', '=', 'workflow_runs.workflow_definition_id')
            ->where('workflow_drafts.status', 'sent')
            ->where('workflow_drafts.decided_at', '>=', now()->subDays((int) $this->option('days')))
            ->groupBy('workflow_definitions.key')
            ->orderBy('workflow_definitions.key')
            ->selectRaw('workflow_definitions.key, count(*) as sent, count(*) filter (where workflow_drafts.sent_unchanged) as unchanged')
            ->get()
            ->map(fn ($row) => [$row->key, $row->sent, $row->unchanged, round(100 * $row->unchanged / $row->sent).' %']);

        $this->table(['Workflow', 'Sent', 'Unchanged', 'Share'], $rows);

        return self::SUCCESS;
    }
}
