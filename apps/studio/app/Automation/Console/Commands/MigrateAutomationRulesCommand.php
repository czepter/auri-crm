<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\MigrateAutomationRules;
use App\Models\StudioSettings;
use Illuminate\Console\Command;

class MigrateAutomationRulesCommand extends Command
{
    protected $signature = 'automations:migrate-rules {--dry-run : Report only, write nothing (default)} {--apply : Write the mappings and workflows}';

    protected $description = 'Moves the legacy automation rules into workflows and reports what became of each.';

    public function handle(MigrateAutomationRules $migrate): int
    {
        if ($this->option('dry-run') && $this->option('apply')) {
            $this->error('Entweder --dry-run oder --apply.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $rows = $migrate($apply);

        $this->line(($apply ? 'Angewendet' : 'Trockenlauf').', Zeitplanung: '.StudioSettings::current()->scheduling_engine?->value);
        $this->table(
            ['Regel', 'Schlüssel', 'Ergebnis', 'Workflow', 'Schritte', 'Hinweis'],
            array_map(fn (array $row) => [$row['rule'], $row['key'], $row['outcome'], $row['workflow'], implode(', ', $row['nodes']), $row['note']], $rows),
        );

        $counts = array_count_values(array_column($rows, 'outcome'));
        $this->line(collect($counts)->map(fn (int $count, string $outcome) => "{$count} × {$outcome}")->implode(', '));

        $review = $counts['review'] ?? 0;
        $this->line($review === 0 ? 'Bereit für den Umschalter.' : "Nicht bereit für den Umschalter: {$review} × review.");

        return self::SUCCESS;
    }
}
