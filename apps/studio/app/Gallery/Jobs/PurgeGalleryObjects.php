<?php

namespace App\Gallery\Jobs;

use App\Gallery\Models\Gallery;
use App\Media\Models\Asset;
use App\Media\Models\AssetDerivative;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Media\Support\ImageVariant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Löscht alles unter dem Präfix der Galerie (Originale, Derivate, ZIPs), die
 * Schlüssel außerhalb davon und zuletzt die verkleinerten Fassungen. Trägt
 * nur Zeichenketten, keine Modelle: die Zeilen sind beim Lauf schon weg. Ein
 * fehlendes Objekt ist kein Fehler, und ein zweiter Lauf findet nichts mehr.
 */
class PurgeGalleryObjects implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Ein Abruf, der die Galerie vor dem Löschen geladen hat, kann danach noch
     * eine verkleinerte Fassung schreiben. Er endet spätestens mit
     * max_execution_time (30 s); der zweite Lauf kommt weit danach.
     */
    public const SECOND_RUN_DELAY = 600;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    /** @param  list<string>  $keys */
    public function __construct(public readonly string $prefix, public readonly array $keys = [])
    {
        $this->onQueue('media.ingest');
    }

    /** Muss laufen, solange die Zeilen der Galerie noch stehen. */
    public static function for(Gallery $gallery): self
    {
        $prefix = "galleries/{$gallery->tenant_id}/{$gallery->public_id}/";
        $assets = Asset::query()->where('gallery_id', $gallery->id);
        $builds = ZipBuild::query()->whereIn('gallery_version_id', $gallery->versions()->select('id'))->select('id');

        $keys = collect()
            ->merge((clone $assets)->whereNotNull('key')->pluck('key'))
            ->merge(AssetDerivative::query()->whereIn('asset_id', (clone $assets)->select('id'))->pluck('key'))
            ->merge(ZipBuildPart::query()->whereIn('zip_build_id', $builds)->pluck('key'))
            ->merge($gallery->multipartUploads()->pluck('key'))
            // Tabelle statt Modell: Privacy liegt in der Schichtung rechts von Gallery. Das Archiv fällt mit der Zeile, seine Datei nicht.
            ->merge(DB::table('studio_exports')->where('gallery_id', $gallery->id)->whereNotNull('path')->pluck('path'))
            ->filter()
            ->unique()
            ->reject(fn (string $key) => str_starts_with($key, $prefix))
            ->values()
            ->all();

        return new self($prefix, $keys);
    }

    public function dispatchTwice(): void
    {
        dispatch($this)->afterCommit();
        dispatch(clone $this)->afterCommit()->delay(self::SECOND_RUN_DELAY);
    }

    public function handle(): void
    {
        $disk = Storage::disk('media');

        $done = $disk->deleteDirectory(rtrim($this->prefix, '/'));

        foreach (array_chunk($this->keys, 500) as $chunk) {
            $done = $disk->delete($chunk) && $done;
        }

        // Nach den Originalen: ein Abruf, der jetzt beginnt, findet keine Quelle mehr.
        $done = ImageVariant::purge($disk, $this->prefix) && $done;

        if (! $done) {
            throw new RuntimeException("Cannot delete everything under {$this->prefix}");
        }
    }
}
