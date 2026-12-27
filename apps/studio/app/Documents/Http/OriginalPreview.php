<?php

namespace App\Documents\Http;

use App\Documents\Concerns\HasOriginalFile;
use App\Media\Support\LibvipsDerivativePipeline;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** The stored original as page images: the browser never gets the foreign file itself. */
final class OriginalPreview
{
    public function __construct(private readonly LibvipsDerivativePipeline $vips) {}

    /** @param  Model&HasOriginalFile  $model */
    public function pages(Model $model): JsonResponse
    {
        return $this->withCopy($model, fn (string $path) => response()->json(['pages' => $this->readable(fn () => $this->vips->pages($path))]));
    }

    /**
     * @param  Model&HasOriginalFile  $model
     * @param  int  $page  1-based
     */
    public function page(Model $model, int $page): Response
    {
        return $this->withCopy($model, function (string $path) use ($model, $page) {
            abort_if($page < 1 || $page > $this->readable(fn () => $this->vips->pages($path)), 404);

            $image = "{$path}.webp";

            try {
                $this->readable(fn () => $this->vips->renderPage($path, $model->file_mime === 'application/pdf' ? $page - 1 : null, $image));

                return response(file_get_contents($image), 200, [
                    'Content-Type' => 'image/webp',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Security-Policy' => "default-src 'none'; sandbox",
                    'Cache-Control' => 'private, no-store',
                ]);
            } finally {
                @unlink($image);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Model&HasOriginalFile  $model
     * @param  callable(string): T  $use
     * @return T
     */
    private function withCopy(Model $model, callable $use): mixed
    {
        abort_unless($model->hasFile(), 404);
        $source = Storage::disk('documents')->readStream($model->file_path);
        abort_if($source === null, 404);

        $path = tempnam(sys_get_temp_dir(), 'original');

        try {
            file_put_contents($path, $source);

            return $use($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Only around vips calls: an HttpException is a RuntimeException too.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function readable(callable $call): mixed
    {
        try {
            return $call();
        } catch (RuntimeException $unreadable) {
            report($unreadable);
            abort(422);
        }
    }
}
