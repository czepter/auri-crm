<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\CutOverToWorkflows;
use App\Automation\Actions\MigrateAutomationRules;
use App\Automation\Actions\RollBackCutover;
use App\Automation\Support\CutoverRefused;
use App\Models\StudioSettings;
use Illuminate\Console\Command;

class MigrateAutomationRulesCommand extends Command
{
    protected $signature = 'automations:migrate-rules
        {--dry-run : Report only, write nothing (default)}
        {--apply : Write the mappings and workflows}
        {--shadow : Set the studio to shadow and report what the cutover would do}
        {--cutover : Hand the schedule to the workflows and take over open instances}
        {--rollback : Give the schedule back to the legacy sweep}';

    protected $description = 'Moves the legacy automation rules into workflows and reports what became of each.';

    public function handle(MigrateAutomationRules $migrate, CutOverToWorkflows $cutOver, RollBackCutover $rollBack): int
    {
        if (count(array_filter(['dry-run', 'apply', 'shadow', 'cutover', 'rollback'], fn (string $mode) => $this->option($mode))) > 1) {
            $this->error('Nur eine Option: --dry-run, --apply, --shadow, --cutover oder --rollback.');

            return self::FAILURE;
        }

        try {
            if ($this->option('shadow')) {
                $this->report($cutOver->shadow());

                return self::SUCCESS;
            }

            if ($this->option('cutover')) {
                $this->report($cutOver());
                $this->line('Umgestellt.');

                return self::SUCCESS;
            }

            if ($this->option('rollback')) {
                $counts = $rollBack();
                $this->line("Zurückgenommen: {$counts['stopped']} Läufe gestoppt, {$counts['locked']} Schlüssel gesperrt.");

                return self::SUCCESS;
            }
        } catch (CutoverRefused $e) {
            $this->error($e->getMessage());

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

    /** @param  list<array<string, mixed>>  $report */
    private function report(array $report): void
    {
        $this->table(
            ['Regel', 'Instanzen', 'Übernommen', 'Abgedeckt', 'Überfällig', 'Ohne Platz', 'Früher beendet', 'Entwürfe', 'Erster Lauf', 'Letzter Lauf'],
            array_map(fn (array $row) => [
                $row['rule'], $row['instances'], $row['taken_over'], $row['covered'], $row['overdue'], $row['unplaceable'], $row['stopped_earlier'], $row['drafts'],
                $row['first']?->setTimezone(StudioSettings::current()->localTimezone())->format('d.m.Y H:i'),
                $row['last']?->setTimezone(StudioSettings::current()->localTimezone())->format('d.m.Y H:i'),
            ], $report),
        );
    }
}
