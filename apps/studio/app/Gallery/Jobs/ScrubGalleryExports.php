<?php

namespace App\Gallery\Jobs;

use App\Documents\Support\DocumentStorageFailed;
use App\Documents\Support\FallbackAdapter;
use App\Gallery\Actions\DeleteGallery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;

/**
 * Nimmt die Favoriten und Kommentare eines gelöschten Kontakts aus den
 * Dateien gelöschter Galerien. Ein Eintrag mit `contact` gehört, wem die ID
 * gehört. Ein älterer trägt nur den Namen; er geht nur, wenn beim Löschen
 * kein anderer Kontakt so hieß ($nameHash sonst null). Der Name selbst steht
 * nie in der Queue, nur sein Hash.
 *
 * AURIC-344: In den Dateien aus $untitled, den gelöschten Galerien der
 * Projekte dieser Person, wird außerdem `title` geleert; den tragen alle
 * Dateien, die älteren ohne `contact` eingeschlossen.
 */
class ScrubGalleryExports implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    /**
     * Not promoted: a job queued before this property existed unserializes
     * to the default instead of an uninitialized property.
     *
     * @var list<string>
     */
    public array $untitled = [];

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $untitled
     */
    public function __construct(public readonly array $paths, public readonly string $contact, public readonly ?string $nameHash, array $untitled = [])
    {
        $this->untitled = $untitled;
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $disk = Storage::disk('documents');

        foreach (array_unique([...$this->paths, ...$this->untitled]) as $path) {
            $json = $disk->get($path);

            if ($json === null) {
                if ($disk->exists($path)) {
                    throw new DocumentStorageFailed("Cannot read {$path}");
                }

                continue;
            }

            $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $kept = $export;

            foreach (['favorites', 'comments'] as $list) {
                $kept[$list] = array_values(array_filter($export[$list] ?? [], fn (array $entry) => ! $this->theirs($entry)));
            }

            if (in_array($path, $this->untitled, true) && isset($export['title'])) {
                $kept['title'] = null;
            }

            $adapter = $disk->getAdapter();
            $fallback = $adapter instanceof FallbackAdapter ? $adapter : null;

            if ($kept != $export) {
                // One PUT: the object is replaced whole or not at all.
                if (! $disk->put($path, json_encode($kept, DeleteGallery::EXPORT_JSON))) {
                    throw new DocumentStorageFailed("Cannot write {$path}");
                }
            } elseif (! $fallback?->existsInPrimary($path)) {
                // Nothing to change and not moved yet: the media copy is the only one.
                continue;
            }

            // Also on a retry that finds the clean copy already written: the old one still carries the person.
            $fallback?->deleteFallback($path);
        }
    }

    private function theirs(array $entry): bool
    {
        if (array_key_exists('contact', $entry)) {
            return $entry['contact'] === $this->contact;
        }

        return $this->nameHash !== null && is_string($entry['by'] ?? null) && hash_equals($this->nameHash, hash('sha256', $entry['by']));
    }
}
