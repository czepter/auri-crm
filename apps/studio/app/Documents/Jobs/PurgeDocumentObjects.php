<?php

namespace App\Documents\Jobs;

use App\Documents\Support\DocumentStorageFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;

/** Löscht Dokumente, deren Zeilen schon weg sind. Trägt nur Pfade. */
class PurgeDocumentObjects implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    /** @param  list<string>  $paths */
    public function __construct(public readonly array $paths)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        foreach (array_chunk($this->paths, 500) as $chunk) {
            // Without the fallback driver a failed delete only answers false.
            if (! Storage::disk('documents')->delete($chunk)) {
                throw new DocumentStorageFailed('Cannot delete '.implode(', ', $chunk));
            }
        }
    }
}
