<?php

namespace App\Documents\Actions;

use App\Documents\Jobs\PurgeDocumentObjects;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The one place that writes the file columns and bytes of a model using
 * HasOriginalFile. Type, extension and storage path come from the file's
 * content, never from what the client called it.
 */
class AttachOriginalFile
{
    private const EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    /** $replace is for the admin edit: the old object goes after commit. */
    public function __invoke(Model $model, UploadedFile $file, bool $replace = false): Model
    {
        $mime = $file->getMimeType();
        $extension = self::EXTENSIONS[$mime] ?? null;

        if ($extension === null) {
            throw ValidationException::withMessages(['file' => __('validation.mimes', ['attribute' => __('validation.attributes.file'), 'values' => 'pdf, jpg, png'])]);
        }

        $hash = hash_file('sha256', $file->getRealPath());

        DB::transaction(function () use ($model, $file, $mime, $extension, $hash, $replace) {
            $locked = $model::query()->lockForUpdate()->findOrFail($model->getKey());

            abort_if(! $replace && $locked->hasFile(), 409, __('payments.fileExists'));

            $path = "legacy-documents/{$locked->tenant_id}/{$locked->public_id}-".substr($hash, 0, 8).".{$extension}";
            $previous = $locked->file_path;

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
                throw ValidationException::withMessages(['file' => __('payments.fileTwice')]);
            }

            // The disk can answer false instead of throwing.
            if (Storage::disk('documents')->putFileAs(dirname($path), $file, basename($path)) === false) {
                throw new RuntimeException('The original file could not be stored.');
            }

            if ($previous !== null && $previous !== $path) {
                PurgeDocumentObjects::dispatch([$previous])->afterCommit();
            }
        });

        return $model->refresh();
    }

    private function displayName(UploadedFile $file, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\"\']+/u', '', $name) ?? '';
        $stem = trim(pathinfo($name, PATHINFO_FILENAME));

        return $stem === '' ? "dokument.{$extension}" : mb_substr($stem, 0, 200 - strlen($extension) - 1).'.'.$extension;
    }
}
