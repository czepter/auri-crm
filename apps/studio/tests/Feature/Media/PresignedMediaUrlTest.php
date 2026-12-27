<?php

use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Media\Enums\AssetStatus;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Models\User;
use App\Privacy\Models\StudioExport;
use App\Settings\Enums\StudioExportKind;
use App\Support\PublicSigningS3Adapter;
use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('signs media temporaryUrl against the public host while keeping internal client and document disks unchanged', function () {
    Carbon::setTestNow('2026-12-27 12:00:00');

    config([
        'filesystems.disks.media' => [
            'driver' => 's3',
            'key' => 'studio-key',
            'secret' => 'studio-secret',
            'region' => 'us-east-1',
            'bucket' => 'media',
            'endpoint' => 'http://rustfs:9000',
            'temporary_url' => 'https://files.studio.example:9443',
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'throw' => false,
            'report' => false,
        ],
        'filesystems.disks.documents-bucket' => [
            'driver' => 's3',
            'key' => 'docs-key',
            'secret' => 'docs-secret',
            'region' => 'us-east-1',
            'bucket' => 'documents',
            'endpoint' => 'http://rustfs-documents:9000',
            'url' => null,
            'temporary_url' => null,
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'throw' => false,
            'report' => false,
        ],
    ]);
    Storage::forgetDisk(['media', 'documents-bucket', 'documents']);

    $media = Storage::disk('media');
    $docsBucket = Storage::disk('documents-bucket');

    expect($media)->toBeInstanceOf(PublicSigningS3Adapter::class)
        ->and((string) $media->getClient()->getEndpoint())->toBe('http://rustfs:9000')
        ->and($docsBucket)->toBeInstanceOf(AwsS3V3Adapter::class)
        ->and($docsBucket)->not->toBeInstanceOf(PublicSigningS3Adapter::class)
        ->and((string) $docsBucket->getClient()->getEndpoint())->toBe('http://rustfs-documents:9000');

    $expires = now()->addMinutes(5);
    $presigned = $media->temporaryUrl('galleries/t/g/originals/a.jpg', $expires);

    $directPublicClient = new S3Client([
        'version' => 'latest',
        'region' => 'us-east-1',
        'endpoint' => 'https://files.studio.example:9443',
        'use_path_style_endpoint' => true,
        'request_checksum_calculation' => 'when_required',
        'credentials' => ['key' => 'studio-key', 'secret' => 'studio-secret'],
    ]);
    $expected = (string) $directPublicClient->createPresignedRequest(
        $directPublicClient->getCommand('GetObject', ['Bucket' => 'media', 'Key' => 'galleries/t/g/originals/a.jpg']),
        $expires,
    )->getUri();

    $internalClient = $media->getClient();
    $internalSigned = (string) $internalClient->createPresignedRequest(
        $internalClient->getCommand('GetObject', ['Bucket' => 'media', 'Key' => 'galleries/t/g/originals/a.jpg']),
        $expires,
    )->getUri();

    parse_str((string) parse_url($presigned, PHP_URL_QUERY), $presignedQuery);
    parse_str((string) parse_url($expected, PHP_URL_QUERY), $expectedQuery);
    parse_str((string) parse_url($internalSigned, PHP_URL_QUERY), $internalQuery);

    expect(parse_url($presigned, PHP_URL_HOST))->toBe('files.studio.example')
        ->and(parse_url($presigned, PHP_URL_PORT))->toBe(9443)
        ->and($presignedQuery['X-Amz-SignedHeaders'])->toBe('host')
        ->and($presignedQuery['X-Amz-Signature'])->toBe($expectedQuery['X-Amz-Signature'])
        ->and($presignedQuery['X-Amz-Signature'])->not->toBe($internalQuery['X-Amz-Signature']);
});

it('serves gallery original and studio export presigned links with HTTP 200 against RustFS when public host differs', function () {
    $socket = @fsockopen('rustfs', 9000, $errno, $errstr, 1.0);

    if ($socket === false) {
        $this->markTestSkipped('RustFS is not running.');
    }

    fclose($socket);

    $rustfsIp = gethostbyname('rustfs');
    expect($rustfsIp)->not->toBe('rustfs');

    config([
        'filesystems.disks.media' => [
            ...config('filesystems.disks.media'),
            'endpoint' => 'http://rustfs:9000',
            'temporary_url' => "http://{$rustfsIp}:9000",
        ],
    ]);
    Storage::forgetDisk('media');

    $owner = User::factory()->create(['role' => StaffRole::Admin]);
    $gallery = Gallery::factory()->create(['title' => 'Hochzeit Test']);
    $originalKey = "galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/test-presign.jpg";
    $exportKey = "exports/{$gallery->tenant_id}/export-presign.zip";

    Storage::disk('media')->put($originalKey, 'jpeg-original-bytes');
    Storage::disk('media')->put($exportKey, 'zip-archive-bytes');

    try {
        $asset = Asset::factory()->for($gallery)->create([
            'key' => $originalKey,
            'status' => AssetStatus::Ready,
        ]);

        $originalResponse = $this->actingAs($owner, 'staff')
            ->get("/galerien/{$gallery->public_id}/bilder/{$asset->public_id}/original")
            ->assertRedirect();

        $originalUrl = (string) $originalResponse->headers->get('Location');
        expect(parse_url($originalUrl, PHP_URL_HOST))->toBe($rustfsIp);

        $fetchedOriginal = Http::get($originalUrl);
        expect($fetchedOriginal->status())->toBe(200)
            ->and($fetchedOriginal->body())->toBe('jpeg-original-bytes');

        $export = StudioExport::create([
            'kind' => StudioExportKind::Daten,
            'status' => ZipBuildStatus::Ready,
            'path' => $exportKey,
            'size' => 17,
            'expires_at' => now()->addDay(),
            'requested_by_id' => $owner->id,
        ]);

        $exportResponse = $this->actingAs($owner, 'staff')
            ->get($export->asRow()['url'])
            ->assertRedirect();

        $exportUrl = (string) $exportResponse->headers->get('Location');
        expect(parse_url($exportUrl, PHP_URL_HOST))->toBe($rustfsIp);

        $fetchedExport = Http::get($exportUrl);
        expect($fetchedExport->status())->toBe(200)
            ->and($fetchedExport->body())->toBe('zip-archive-bytes')
            ->and((string) $fetchedExport->header('Content-Disposition'))->toContain('attachment; filename="daten-');
    } finally {
        Storage::disk('media')->delete([$originalKey, $exportKey]);
    }
});
