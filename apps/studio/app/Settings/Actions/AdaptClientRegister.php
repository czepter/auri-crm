<?php

namespace App\Settings\Actions;

use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\StarterBlockSerializer;
use App\Documents\Support\StarterTemplateCatalog;

/**
 * Stellt die Startvorlagen auf die andere Anrede um.
 * Nur eine Zeile, deren Text noch dem ausgelieferten Text im alten Ton
 * entspricht, wird angefasst; alles, was das Studio geändert hat, bleibt und
 * wird als übersprungen gezählt. Eine Zeile, die schon im neuen Ton steht,
 * zählt nicht mit.
 */
class AdaptClientRegister
{
    /** @return array{adapted: int, skipped: int} */
    public function __invoke(string $to, bool $dryRun = false): array
    {
        $from = $to === 'formal' ? 'informal' : 'formal';
        $counts = ['adapted' => 0, 'skipped' => 0];

        $target = collect(StarterTemplateCatalog::all($to))->keyBy('key');

        foreach (StarterTemplateCatalog::all($from) as $entry) {
            $next = $target[$entry['key']];
            $blocks = $next['blocks'];
            $oldSubject = $entry['subject'] ?? null;
            $newSubject = $next['subject'] ?? null;

            if ($blocks === $entry['blocks'] && $newSubject === $oldSubject) {
                continue;
            }

            $template = DocumentTemplate::query()->current()->where('type', $entry['type'])->where('name', $entry['name'])->first();

            if ($template === null) {
                continue;
            }

            $this->settle(
                $counts,
                ['subject' => $template->subject, 'blocks' => $template->blocks],
                ['subject' => $oldSubject, 'blocks' => $entry['blocks']],
                ['subject' => $newSubject, 'blocks' => $blocks],
                $dryRun,
                fn () => $template->newVersion([
                    'name' => $template->name,
                    'subject' => $newSubject,
                    'body' => StarterBlockSerializer::toHtml($blocks),
                    'blocks' => $blocks,
                ]),
            );
        }

        return $counts;
    }

    private function settle(array &$counts, array $current, array $old, array $new, bool $dryRun, callable $apply): void
    {
        if ($current == $new) {
            return;
        }

        if ($current != $old) {
            $counts['skipped']++;

            return;
        }

        $counts['adapted']++;

        if (! $dryRun) {
            $apply();
        }
    }
}
