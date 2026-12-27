<?php

namespace App\Documents\Support;

use App\Documents\Concerns\HasOriginalFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The stored original as an attachment: the bytes are foreign, so nothing in them may run in our origin. */
final class OriginalDownload
{
    /** @param  Model&HasOriginalFile  $model */
    public static function response(Model $model): StreamedResponse
    {
        abort_unless($model->hasFile(), 404);

        return Storage::disk('documents')->download($model->file_path, $model->file_name, [
            'Content-Type' => $model->file_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
