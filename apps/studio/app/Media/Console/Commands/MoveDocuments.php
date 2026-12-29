<?php

namespace App\Media\Console\Commands;

use App\Payments\Support\MergeDataSnapshot;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** ADR-0002: copies the documents into their own bucket, --reverse copies them back. */
class MoveDocuments extends Command
{
    private const DOCUMENT_PREFIXES = [
        'invoices/', 'credit-notes/', 'contracts/', 'legacy-documents/', 'form-instance-files/',
        'branding/', 'catalog/', 'showcase/', 'exports/galleries/',
    ];

    private const MEDIA_PREFIXES = ['galleries/', 'variants/', 'quarantine/', 'exports/'];

    private const PATH_COLUMNS = [
        'invoices' => ['pdf_path', 'file_path'],
        'credit_notes' => ['pdf_path', 'file_path'],
        'quotes' => ['file_path', 'showcase_paths'],
        'legacy_documents' => ['file_path'],
        'contracts' => ['artifact_path'],
        'form_instance_files' => ['path'],
        'studio_settings' => ['logo_path', 'portal_contact_avatar_path', 'gallery_watermark_logo_path'],
        'package_items' => ['image_path'],
        'quote_items' => ['image_path'],
        'packages' => ['showcase_paths', 'portal_image_path'],
    ];

    protected $signature = 'storage:move-documents {--dry-run : Nur vergleichen} {--reverse : Vom Dokument- in den Medienbucket}';

    protected $description = 'Kopiert Dokumente vom Medien- in den Dokumentbucket';

    private bool $failed = false;

    public function handle(): int
    {
        // Artisan reuses the command instance within one process.
        $this->failed = false;

        if (config('filesystems.disks.documents.driver') !== 'documents') {
            $this->error('DOCUMENTS_BUCKET is not set.');

            return self::FAILURE;
        }

        if ($this->location('media') === $this->location('documents-bucket')) {
            $this->error('documents and media point at the same endpoint and bucket.');

            return self::FAILURE;
        }

        $reverse = (bool) $this->option('reverse');
        $source = Storage::disk($reverse ? 'documents-bucket' : 'media');
        $target = Storage::disk($reverse ? 'media' : 'documents-bucket');

        foreach (array_keys($this->documents($source, reportUnknown: true)) as $key) {
            $this->copy($source, $target, $key, $reverse);
        }

        $this->compare($source, $target, $reverse);

        // The way back has no database check: the documents bucket is authoritative there.
        if (! $reverse) {
            $this->checkDatabase($source, $target);
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function location(string $disk): array
    {
        return [rtrim((string) config("filesystems.disks.{$disk}.endpoint"), '/'), config("filesystems.disks.{$disk}.bucket")];
    }

    /** @return array<string, int> path => size */
    private function documents(FilesystemAdapter $disk, bool $reportUnknown = false): array
    {
        $files = [];

        foreach ($disk->getDriver()->listContents('', true) as $item) {
            if (! $item->isFile()) {
                continue;
            }

            if (str($item->path())->startsWith(self::DOCUMENT_PREFIXES)) {
                $files[$item->path()] = $item->fileSize();
            } elseif ($reportUnknown && ! str($item->path())->startsWith(self::MEDIA_PREFIXES)) {
                $this->line("unknown prefix: {$item->path()}");
            }
        }

        return $files;
    }

    private function copy(FilesystemAdapter $source, FilesystemAdapter $target, string $key, bool $reverse): void
    {
        if ($target->fileExists($key)) {
            // Forward, an existing target is already copied or newer than the source.
            if (! $reverse || $this->hash($source, $key) === $this->hash($target, $key)) {
                return;
            }
        }

        if ($this->option('dry-run')) {
            $this->line("would copy: {$key}");

            return;
        }

        $stream = $source->readStream($key);

        if ($stream === null || ! $target->writeStream($key, $stream)) {
            if ($source->fileExists($key)) {
                $this->problem("copy failed: {$key}");
            }

            return;
        }

        // Deleted while the copy ran: the deletion must win.
        if (! $reverse && ! $source->fileExists($key)) {
            if (! $target->delete($key)) {
                $this->problem("delete failed: {$key}");
            }

            return;
        }

        $this->line("copied: {$key}");
    }

    private function compare(FilesystemAdapter $source, FilesystemAdapter $target, bool $reverse): void
    {
        $from = $this->documents($source);
        $to = $this->documents($target);

        foreach (self::DOCUMENT_PREFIXES as $prefix) {
            $count = fn (array $files) => collect($files)->filter(fn (int $size, string $key) => str_starts_with($key, $prefix));
            [$a, $b] = [$count($from), $count($to)];

            $this->line("{$prefix} source {$a->count()} files {$a->sum()} bytes, target {$b->count()} files {$b->sum()} bytes");
        }

        // Only source keys count: new documents exist in the target alone.
        foreach (array_keys($from) as $key) {
            if (! isset($to[$key])) {
                $this->problem("missing in target: {$key}");
            } elseif ($this->hash($source, $key) !== $this->hash($target, $key)) {
                [$sourceTime, $targetTime] = [$source->lastModified($key), $target->lastModified($key)];
                $line = sprintf('differs: %s (source %s, target %s)', $key, date('c', $sourceTime), date('c', $targetTime));

                // Forward, a newer target is a logo or contact picture uploaded again after the deploy.
                ! $reverse && $targetTime > $sourceTime ? $this->line($line) : $this->problem($line);
            }
        }
    }

    private function hash(FilesystemAdapter $disk, string $key): ?string
    {
        $stream = $disk->readStream($key);

        if ($stream === null) {
            $this->problem("unreadable: {$key}");

            return null;
        }

        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        fclose($stream);

        return hash_final($hash);
    }

    private function checkDatabase(FilesystemAdapter $source, FilesystemAdapter $target): void
    {
        foreach (self::PATH_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                foreach (DB::table($table)->whereNotNull($column)->pluck($column) as $value) {
                    foreach ($column === 'showcase_paths' ? json_decode($value, true) ?? [] : [$value] as $path) {
                        $snapshot = MergeDataSnapshot::pathFor($path);
                        $paths = $column === 'pdf_path' && $source->fileExists($snapshot) ? [$path, $snapshot] : [$path];

                        foreach ($paths as $expected) {
                            if (! $target->fileExists($expected)) {
                                $this->problem("missing file: {$table}.{$column} {$expected}");
                            }
                        }
                    }
                }
            }
        }
    }

    private function problem(string $line): void
    {
        $this->failed = true;
        $this->line($line);
    }
}
