<?php

namespace App\Documents\Actions;

use App\Documents\Models\LegacyDocument;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The one place that writes a legacy document's file columns and bytes. Type,
 * extension and storage path come from the file's content, never from what
 * the client called it.
 */
class AttachLegacyDocumentFile
{
    private const EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __invoke(LegacyDocument $document, UploadedFile $file, ?User $actor = null, bool $audit = true): LegacyDocument
    {
        $mime = $file->getMimeType();
        $extension = self::EXTENSIONS[$mime] ?? null;

        if ($extension === null) {
            throw ValidationException::withMessages(['file' => __('validation.mimes', ['attribute' => __('validation.attributes.file'), 'values' => 'pdf, jpg, png'])]);
        }

        $hash = hash_file('sha256', $file->getRealPath());

        DB::transaction(function () use ($document, $file, $mime, $extension, $hash) {
            $locked = LegacyDocument::query()->lockForUpdate()->findOrFail($document->id);

            abort_if($locked->hasFile(), 409, 'Dieses Altdokument hat bereits eine Datei.');

            $path = "legacy-documents/{$locked->tenant_id}/{$locked->public_id}.{$extension}";

            try {
                // Own savepoint: Postgres refuses every later statement of the outer transaction after a unique violation.
                DB::transaction(fn () => $locked->forceFill([
                    'file_path' => $path,
                    'file_name' => $this->displayName($file, $extension),
                    'file_mime' => $mime,
                    'file_size' => $file->getSize(),
                    'file_sha256' => $hash,
                ])->save());
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['file' => 'Diese Datei liegt schon im Archiv.']);
            }

            // The disk can answer false instead of throwing.
            if (Storage::disk('s3')->putFileAs(dirname($path), $file, basename($path)) === false) {
                throw new RuntimeException('The legacy document file could not be stored.');
            }
        });

        $document->refresh();

        if ($audit) {
            AuditLogger::record(
                event: 'legacy_document.file_attached',
                actor: $actor,
                context: ['type' => $document->type->value, 'contact' => $document->contact?->public_id],
                subject: $document->public_id,
                projectId: $document->case_id,
            );
        }

        return $document;
    }

    private function displayName(UploadedFile $file, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\"\']+/u', '', $name) ?? '';
        $stem = trim(pathinfo($name, PATHINFO_FILENAME));

        return $stem === '' ? "altdokument.{$extension}" : mb_substr($stem, 0, 200 - strlen($extension) - 1).'.'.$extension;
    }
}
