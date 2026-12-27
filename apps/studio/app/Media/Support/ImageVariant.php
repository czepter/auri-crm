<?php

namespace App\Media\Support;

use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * G-08: the widths and formats the gallery grid is allowed to ask for, plus
 * the resize/encode itself. libvips shrinks first, because GD holding a
 * camera original does not fit the 128M limit.
 * GD ships with the `gd` extension this app already requires (composer.json,
 * CI) and covers AVIF/WebP encoding natively as of PHP 8.1 — no Intervention
 * Image, no second image library for what one already-installed extension does.
 *
 * The encode happens once per width and format, keyed by the original's own
 * object key rather than by the GalleryVersion or Gallery asking for it: two
 * different requests for the same original at the same width and format —
 * a published version and its own still-open draft, or two versions that
 * both kept the picture — decode and encode exactly once between them. G-01
 * (#229) is what set the target this had been waiting for — a filmstrip of
 * 33 previews re-decoding 33 originals on every open.
 */
class ImageVariant
{
    /** @var list<int> */
    public const WIDTHS = [400, 800, 1200, 1600, 2400];

    /** @var list<string> */
    public const FORMATS = ['avif', 'webp', 'jpeg'];

    /** Below max_execution_time, so a waiting request still gets its 503 out. */
    private const SLOT_WAIT_SECONDS = 15;

    public static function isAllowed(int $width, string $format): bool
    {
        return in_array($width, self::WIDTHS, true) && in_array($format, self::FORMATS, true);
    }

    public static function mimeType(string $format): string
    {
        return "image/{$format}";
    }

    /** The image at $path, resized to $width (never upscaled) and encoded as $format. */
    public static function fromFile(string $path, int $width, string $format, ?Watermark $watermark = null): string
    {
        return self::inSlot(function () use ($path, $width, $format, $watermark) {
            $workDir = sys_get_temp_dir().'/variant-'.Str::random(12);
            File::ensureDirectoryExists($workDir);

            try {
                $shrunk = "{$workDir}/shrunk.png";
                app(LibvipsDerivativePipeline::class)->shrink($path, $shrunk, $width);

                return self::encode($shrunk, $format, $watermark);
            } finally {
                File::deleteDirectory($workDir);
            }
        });
    }

    /**
     * flock is per open file, so threads of one FrankenPHP process exclude
     * each other, and the kernel frees the slot of a process that dies.
     *
     * @param  Closure(): string  $work
     */
    private static function inSlot(Closure $work): string
    {
        $deadline = now()->addSeconds(self::SLOT_WAIT_SECONDS);

        while (true) {
            for ($slot = 0; $slot < config('filesystems.image_variant_slots'); $slot++) {
                $handle = fopen(sys_get_temp_dir()."/image-variant-{$slot}.lock", 'c');

                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    try {
                        return $work();
                    } finally {
                        fclose($handle);
                    }
                }

                fclose($handle);
            }

            abort_if(now()->gte($deadline), 503, headers: ['Retry-After' => '5']);
            Sleep::usleep(50_000);
        }
    }

    private static function encode(string $png, string $format, ?Watermark $watermark): string
    {
        $target = @imagecreatefrompng($png);
        if ($target === false) {
            throw new RuntimeException('Not a decodable image.');
        }

        imagepalettetotruecolor($target);

        // jpeg has no alpha channel, so transparent pixels are matted to black.
        // Only then a second canvas: two at 2400 × 3600 crowd the 128M limit.
        // Byte 25 is the PNG colour type, bit 4 its alpha channel.
        if ($format !== 'jpeg') {
            imagesavealpha($target, true);
        } elseif (ord(file_get_contents($png, offset: 25, length: 1)) & 4) {
            $source = $target;
            $target = imagecreatetruecolor(imagesx($source), imagesy($source));
            imagecopy($target, $source, 0, 0, 0, 0, imagesx($source), imagesy($source));
        }

        $watermark?->paint($target);

        // No imagedestroy() calls: a no-op since PHP 8.0 (GD images are
        // refcounted like any other value) and deprecated outright in 8.5.
        ob_start();
        match ($format) {
            'avif' => imageavif($target),
            'webp' => imagewebp($target),
            'jpeg' => imagejpeg($target, quality: 82),
        };
        $encoded = ob_get_clean();

        if ($encoded === false || $encoded === '') {
            throw new RuntimeException("Failed to encode image as {$format}.");
        }

        return $encoded;
    }

    /**
     * The encoded bytes for $key at $width/$format, from the `media` disk if
     * this combination has been asked for before, otherwise produced and
     * cached there for next time. Callers own confirming that $key is one
     * this request is allowed to see — this only knows how to fetch it.
     *
     * No lock: two requests racing on the same variant both write the same
     * bytes to the same key.
     */
    public static function deliver(string $key, int $width, string $format, ?Watermark $watermark = null): string
    {
        $disk = Storage::disk('media');
        $cached = $watermark === null
            ? "variants/{$width}/{$format}/{$key}.{$format}"
            : "variants/{$width}/{$format}/{$watermark->key()}/{$key}.{$format}";

        if ($disk->exists($cached)) {
            return $disk->get($cached);
        }

        abort_unless($disk->exists($key), 404);

        $original = tempnam(sys_get_temp_dir(), 'original-');

        try {
            stream_copy_to_stream($disk->readStream($key), $local = fopen($original, 'wb'));
            fclose($local);
            $variant = self::fromFile($original, $width, $format, $watermark);
        } finally {
            unlink($original);
        }

        $disk->put($cached, $variant);

        return $variant;
    }

    /**
     * Every cached variant of the keys under $prefix, with and without
     * watermark. False if a delete failed.
     */
    public static function purge(FilesystemAdapter $disk, string $prefix): bool
    {
        $prefix = rtrim($prefix, '/');
        $done = true;

        foreach (self::cacheDirectories($disk) as $dir => $format) {
            $done = $disk->deleteDirectory("{$dir}/{$prefix}") && $done;
        }

        return $done;
    }

    /**
     * Die Fassungen einzelner Originale, Datei für Datei: alte Schlüssel
     * liegen flach, ein Verzeichnis träfe die ganze Galerie.
     *
     * @param  list<string>  $keys
     */
    public static function purgeKeys(FilesystemAdapter $disk, array $keys): bool
    {
        if ($keys === []) {
            return true;
        }

        $files = [];

        foreach (self::cacheDirectories($disk) as $dir => $format) {
            foreach ($keys as $key) {
                $files[] = "{$dir}/{$key}.{$format}";
            }
        }

        $done = true;

        foreach (array_chunk($files, 500) as $chunk) {
            $done = $disk->delete($chunk) && $done;
        }

        return $done;
    }

    /**
     * Watermark keys change with the studio name and logo, so the old ones are
     * found by listing, never derived.
     *
     * @return iterable<string, string> cache directory => format
     */
    private static function cacheDirectories(FilesystemAdapter $disk): iterable
    {
        foreach (self::WIDTHS as $width) {
            foreach (self::FORMATS as $format) {
                $root = "variants/{$width}/{$format}";
                $watermarked = array_filter($disk->directories($root), fn (string $dir) => preg_match('#/[0-9a-f]{16}$#', $dir) === 1);

                foreach ([$root, ...$watermarked] as $dir) {
                    yield $dir => $format;
                }
            }
        }
    }
}
