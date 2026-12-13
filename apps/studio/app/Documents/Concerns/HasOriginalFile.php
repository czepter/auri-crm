<?php

namespace App\Documents\Concerns;

/**
 * Columns file_path, file_name, file_mime, file_size and file_sha256 hold the
 * uploaded original of a model. None is fillable: AttachOriginalFile writes them.
 */
trait HasOriginalFile
{
    public function initializeHasOriginalFile(): void
    {
        $this->mergeCasts(['file_size' => 'integer']);
    }

    public function hasFile(): bool
    {
        return $this->file_path !== null;
    }
}
