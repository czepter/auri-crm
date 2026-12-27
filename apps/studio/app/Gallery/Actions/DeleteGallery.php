<?php

namespace App\Gallery\Actions;

use App\Crm\Models\InternalNote;
use App\Gallery\Jobs\PurgeGalleryObjects;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Hart, wie die Spezifikation (#24) es will: Favoriten und Kommentare gehen
 * zuerst als Datei in den Speicher, das Projekt bekommt eine Notiz mit dem
 * Pfad, danach fallen die Zeilen per Fremdschlüssel. Die Objekte räumt
 * PurgeGalleryObjects weg, nicht diese Anfrage.
 */
class DeleteGallery
{
    public const EXPORT_JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public static function exportPath(string $galleryPublicId): string
    {
        return "exports/galleries/{$galleryPublicId}.json";
    }

    /**
     * AURIC-344: the title may carry an erased name. Only notes in the exact
     * shape written below change; one the studio wrote stays as it is.
     */
    public static function untitleNotes(int $projectId): void
    {
        $shape = '/^'.strtr(preg_quote(__('gallery.deleted_note', ['title' => "\x01", 'path' => "\x02"]), '/'), [
            "\x01" => '.*',
            "\x02" => '(exports\/galleries\/[^\s\/]+\.json)',
        ]).'$/su';

        foreach (InternalNote::query()->where('case_id', $projectId)->where('body', 'like', '%exports/galleries/%')->get() as $note) {
            if (preg_match($shape, $note->body, $match) === 1) {
                $note->forceFill(['body' => __('gallery.deleted_note_untitled', ['path' => $match[1]])])->save();
            }
        }
    }

    public function __invoke(Gallery $gallery, ?User $actor): void
    {
        $path = self::exportPath($gallery->public_id);

        Storage::disk('documents')->put($path, json_encode($this->export($gallery), self::EXPORT_JSON));

        $purge = PurgeGalleryObjects::for($gallery);

        DB::transaction(function () use ($gallery, $actor, $path) {
            if ($gallery->case_id !== null) {
                InternalNote::create([
                    'case_id' => $gallery->case_id,
                    'author_id' => $actor?->id,
                    'body' => __('gallery.deleted_note', ['title' => $gallery->title ?? '', 'path' => $path]),
                ]);
            }

            AuditLogger::record(
                event: 'gallery.deleted',
                actor: $actor,
                context: ['export' => $path],
                subject: $gallery->public_id,
                projectId: $gallery->case_id,
            );

            $gallery->delete();
        });

        $purge->dispatchTwice();
    }

    /**
     * `contact` trägt erst AURIC-337; ältere Dateien nennen nur den Namen.
     *
     * @return array<string, mixed>
     */
    private function export(Gallery $gallery): array
    {
        $versions = $gallery->versions()->pluck('id');

        return [
            'gallery' => $gallery->public_id,
            'title' => $gallery->title,
            'favorites' => AssetFavorite::query()->whereIn('gallery_version_id', $versions)->with('contact')->get()
                ->map(fn (AssetFavorite $row) => [
                    'file' => basename($row->asset_key),
                    'by' => $row->contact?->name,
                    'contact' => $row->contact?->public_id,
                    'at' => $row->created_at?->toIso8601String(),
                ])->all(),
            'comments' => AssetComment::query()->whereIn('gallery_version_id', $versions)->with('contact')->get()
                ->map(fn (AssetComment $row) => [
                    'file' => basename($row->asset_key),
                    'by' => $row->contact?->name,
                    'contact' => $row->contact?->public_id,
                    'body' => $row->body,
                    'at' => $row->created_at?->toIso8601String(),
                ])->all(),
        ];
    }
}
