<?php

namespace App\Documents\Support;

use Aws\Exception\AwsException;
use Aws\S3\Exception\S3Exception;
use Closure;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter as Disk;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use Throwable;

/**
 * ADR-0002: writes go to the documents bucket, reads fall back to the media
 * bucket, deletes hit both. Only a definite "missing" may fall back: a guard
 * that sees false during an outage renders an issued invoice anew.
 */
class FallbackAdapter implements FilesystemAdapter
{
    public function __construct(private readonly Disk $primary, private readonly Disk $fallback) {}

    public function fileExists(string $path): bool
    {
        return $this->has($this->primary, 'fileExists', $path) || $this->has($this->fallback, 'fileExists', $path);
    }

    public function directoryExists(string $path): bool
    {
        return $this->has($this->primary, 'directoryExists', $path) || $this->has($this->fallback, 'directoryExists', $path);
    }

    public function read(string $path): string
    {
        return $this->from($path, fn (FilesystemAdapter $adapter) => $adapter->read($path));
    }

    public function readStream(string $path)
    {
        return $this->from($path, fn (FilesystemAdapter $adapter) => $adapter->readStream($path));
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->from($path, fn (FilesystemAdapter $adapter) => $adapter->mimeType($path));
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->from($path, fn (FilesystemAdapter $adapter) => $adapter->fileSize($path));
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->from($path, fn (FilesystemAdapter $adapter) => $adapter->lastModified($path));
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->from($path, fn (FilesystemAdapter $adapter) => $adapter->visibility($path));
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->primary->getAdapter()->write($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->primary->getAdapter()->writeStream($path, $contents, $config);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->primary->getAdapter()->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->primary->getAdapter()->setVisibility($path, $visibility);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $stream = $this->readStream($source);
            $this->writeStream($destination, $stream, $config);
        } catch (UnableToReadFile|UnableToWriteFile $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        if ($source === $destination) {
            return;
        }

        try {
            $this->copy($source, $destination, $config);
        } catch (UnableToCopyFile $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }

        $this->delete($source);
    }

    public function delete(string $path): void
    {
        $this->onBoth($path, fn (FilesystemAdapter $adapter) => $adapter->delete($path));
    }

    public function deleteDirectory(string $path): void
    {
        $this->onBoth($path, fn (FilesystemAdapter $adapter) => $adapter->deleteDirectory($path));
    }

    /** Throws when the documents bucket cannot answer. */
    public function existsInPrimary(string $path): bool
    {
        return $this->has($this->primary, 'fileExists', $path);
    }

    /** After a rewrite: the old copy in the media bucket would keep what the new one dropped. */
    public function deleteFallback(string $path): void
    {
        try {
            $this->fallback->getAdapter()->delete($path);
        } catch (Throwable $e) {
            throw new DocumentStorageFailed("Cannot delete {$path} on media", previous: $e);
        }
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $seen = [];

        foreach ([$this->primary, $this->fallback] as $disk) {
            foreach ($disk->getAdapter()->listContents($path, $deep) as $item) {
                if (! isset($seen[$item->path()])) {
                    $seen[$item->path()] = true;

                    yield $item;
                }
            }
        }
    }

    private function from(string $path, Closure $operation): mixed
    {
        foreach ([$this->primary, $this->fallback] as $disk) {
            try {
                return $operation($disk->getAdapter());
            } catch (FilesystemException $e) {
                // The read exception looks the same for a missing object and an outage.
                if ($this->has($disk, 'fileExists', $path)) {
                    throw new DocumentStorageFailed("Cannot read {$path} on {$this->side($disk)}", previous: $e);
                }

                $missing = $e;
            }
        }

        throw $missing;
    }

    private function has(Disk $disk, string $check, string $path): bool
    {
        try {
            return $disk->getAdapter()->{$check}($path);
        } catch (FilesystemException $e) {
            $cause = $e->getPrevious() ?? $e;

            if ($check === 'fileExists' && $this->deniedOnReachableBucket($disk, $cause)) {
                return false;
            }

            throw new DocumentStorageFailed("Cannot check {$path} on {$this->side($disk)}", previous: $cause);
        }
    }

    // AURIC-77: some S3 backends answer 403 for a missing object. A HEAD has no body, so only HeadBucket tells that apart from bad credentials.
    private function deniedOnReachableBucket(Disk $disk, Throwable $cause): bool
    {
        if (! $disk instanceof AwsS3V3Adapter || ! $cause instanceof S3Exception || $cause->getStatusCode() !== 403) {
            return false;
        }

        try {
            $disk->getClient()->headBucket(['Bucket' => $disk->getConfig()['bucket']]);
        } catch (AwsException) {
            return false;
        }

        return true;
    }

    private function onBoth(string $path, Closure $operation): void
    {
        $failed = [];

        // Media first: storage:move-documents re-checks the source after copying, which only catches a copy written after the media delete.
        foreach ([$this->fallback, $this->primary] as $disk) {
            try {
                $operation($disk->getAdapter());
            } catch (Throwable $e) {
                $failed[] = $this->side($disk);
                $previous = $e;
            }
        }

        if ($failed !== []) {
            throw new DocumentStorageFailed("Cannot delete {$path} on ".implode(', ', $failed), previous: $previous);
        }
    }

    private function side(Disk $disk): string
    {
        return $disk === $this->primary ? 'documents-bucket' : 'media';
    }
}
