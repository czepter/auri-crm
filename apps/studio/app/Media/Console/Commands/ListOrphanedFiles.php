<?php

namespace App\Media\Console\Commands;

use App\Media\Models\MultipartUpload;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * AURIC-337: Dateien, die vor dem Fix keine Löschung erreicht hat. Verwaist
 * ist eine Datei, zu der in keinem Studio mehr eine Zeile gehört. Läuft nur
 * von Hand; ohne --delete bleibt alles liegen.
 */
class ListOrphanedFiles extends Command
{
    /** Jünger ist, was ein Upload, ein Abruf oder DeleteGallery gerade schreibt, bevor die Zeile committet ist. */
    private const MIN_AGE = 86400;

    protected $signature = 'storage:orphans {--delete : Verwaiste Dateien entfernen}';

    protected $description = 'Listet Dateien ohne zugehörigen Datensatz';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $owners = [];

    public function handle(): int
    {
        // Artisan reuses the command instance within one process.
        $this->failed = false;
        $this->owners = [];

        $media = Storage::disk('media');
        $documents = Storage::disk('documents');

        $this->sweep($media, 'variants/', function (string $key) {
            if (preg_match('#^variants/\d+/\w+/(?:[0-9a-f]{16}/)?galleries/[^/]+/([^/]+)/#', $key, $match) !== 1) {
                return null;
            }

            return $this->owned('galleries', $match[1]);
        });

        $this->sweep($media, MultipartUpload::QUARANTINE_PREFIX, fn (string $key) => $this->owned('multipart_uploads', $key, 'key'));

        $this->sweep($documents, 'exports/galleries/', function (string $key) use ($documents) {
            $gallery = basename($key, '.json');
            $tenant = DB::table('audit_logs')->where('event', 'gallery.deleted')->where('subject', $gallery)->value('tenant_id');

            if ($tenant === null) {
                return $this->owned('galleries', $gallery);
            }

            $this->unattributed($documents, $key, $tenant);

            return true;
        });

        // Contracts are never auto-deleted by a sweep: a signed PDF cannot be regenerated.
        $this->sweep($documents, 'contracts/', function (string $key) {
            if (preg_match('#^contracts/[^/]+/([^/]+)\.pdf$#', $key, $match) !== 1) {
                return null;
            }

            return $this->owned('contracts', $match[1]);
        }, deletable: false);

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param  callable(string): ?bool  $owned  null for a key it cannot read */
    private function sweep(FilesystemAdapter $disk, string $prefix, callable $owned, bool $deletable = true): void
    {
        $orphans = 0;

        foreach ($disk->getDriver()->listContents(rtrim($prefix, '/'), true) as $item) {
            if (! $item->isFile() || $item->lastModified() > now()->getTimestamp() - self::MIN_AGE) {
                continue;
            }

            $owner = $owned($item->path());

            if ($owner === null) {
                $this->line("unknown: {$item->path()}");
            }

            if ($owner !== false) {
                continue;
            }

            $orphans++;

            if (! $deletable || ! $this->option('delete')) {
                $this->line("orphan: {$item->path()}");
            } elseif ($disk->delete($item->path())) {
                $this->line("deleted: {$item->path()}");
            } else {
                $this->problem("delete failed: {$item->path()}");
            }
        }

        $this->line("{$prefix} {$orphans} orphans");
    }

    private function owned(string $table, string $value, string $column = 'public_id'): bool
    {
        return $this->owners["{$table}:{$value}"] ??= DB::table($table)->where($column, $value)->exists();
    }

    /** Einträge vor AURIC-337 tragen nur den Namen; eine DSGVO-Löschung nimmt sie nur, wenn genau ein Kontakt so heißt. */
    private function unattributed(FilesystemAdapter $disk, string $key, string $tenant): void
    {
        $export = json_decode((string) $disk->get($key), true) ?? [];
        $count = 0;

        foreach ([...$export['favorites'] ?? [], ...$export['comments'] ?? []] as $entry) {
            if (! array_key_exists('contact', $entry) && is_string($entry['by'] ?? null)
                && DB::table('contacts')->where('tenant_id', $tenant)->where('name', $entry['by'])->count() !== 1) {
                $count++;
            }
        }

        if ($count > 0) {
            $this->line("unattributed: {$key} ({$count} entries)");
        }
    }

    private function problem(string $line): void
    {
        $this->failed = true;
        $this->line($line);
    }
}
