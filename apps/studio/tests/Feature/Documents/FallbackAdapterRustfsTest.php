<?php

use App\Documents\Support\DocumentStorageFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    if (! getenv('STORAGE_TEST_ENDPOINT')) {
        $this->markTestSkipped('STORAGE_TEST_ENDPOINT is not set.');
    }

    foreach (['media' => 'test-media', 'documents-bucket' => 'test-documents'] as $disk => $bucket) {
        config(["filesystems.disks.{$disk}" => [
            'driver' => 's3', 'key' => 'studio', 'secret' => 'studio-media-secret', 'region' => 'us-east-1',
            'bucket' => $bucket, 'endpoint' => getenv('STORAGE_TEST_ENDPOINT'), 'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required', 'throw' => false, 'report' => false,
        ]]);
        Storage::forgetDisk($disk);

        $client = Storage::disk($disk)->getClient();

        if (! $client->doesBucketExistV2($bucket)) {
            $client->createBucket(['Bucket' => $bucket]);
        }
    }

    config(['filesystems.disks.documents' => [
        'driver' => 'documents', 'primary' => 'documents-bucket', 'fallback' => 'media', 'throw' => false, 'report' => false,
    ]]);
    Storage::forgetDisk('documents');
});

it('falls back to the media bucket for an object only it holds', function () {
    $path = 'invoices/'.uniqid().'.pdf';
    Storage::disk('media')->put($path, '%PDF-alt');

    expect(Storage::disk('documents')->exists($path))->toBeTrue()
        ->and(Storage::disk('documents')->get($path))->toBe('%PDF-alt')
        ->and(Storage::disk('documents')->copy($path, "{$path}.kopie"))->toBeTrue()
        ->and(Storage::disk('documents-bucket')->get("{$path}.kopie"))->toBe('%PDF-alt');

    Storage::disk('documents')->delete([$path, "{$path}.kopie"]);
    expect(Storage::disk('documents')->exists($path))->toBeFalse();
});

it('throws on wrong credentials instead of reporting the object missing', function () {
    config(['filesystems.disks.documents-bucket.secret' => 'falsch']);
    Storage::forgetDisk(['documents-bucket', 'documents']);

    Storage::disk('documents')->exists('invoices/a.pdf');
})->throws(DocumentStorageFailed::class);
