<?php

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\GalleryActivity;
use App\Media\Models\Asset;
use App\Media\Models\DownloadEvent;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    Storage::fake('media');
});

function galleryWithOriginal(): Gallery
{
    $gallery = Gallery::factory()->create();
    $asset = Asset::factory()->for($gallery)->create(['key' => 'galleries/t/a/original.jpg', 'filename' => 'IMG_0001.jpg']);
    Storage::disk('media')->put($asset->key, 'bytes');
    GalleryVersion::factory()->for($gallery)->create(['assets' => [['key' => $asset->key, 'width' => 4000, 'height' => 3000]]]);

    return $gallery->fresh();
}

function downloadImage(Gallery $gallery, array $body = [])
{
    return test()->postJson("/api/galleries/{$gallery->public_id}/download/bild", ['key' => 'galleries/t/a/original.jpg', ...$body]);
}

it('hands out one original under its own file name', function () {
    $response = downloadImage(galleryWithOriginal())->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('IMG_0001.jpg')
        ->and($response->streamedContent())->toBe('bytes');
});

it('records the download with the confirmed guest and the file name', function () {
    $gallery = galleryWithOriginal();
    [$guest, $pass] = confirmedGuest($gallery);

    downloadImage($gallery, ['guest_pass' => $pass])->assertOk();

    $event = DownloadEvent::sole();
    expect($event->zip_build_id)->toBeNull()
        ->and($event->asset_key)->toBe('galleries/t/a/original.jpg')
        ->and($event->requester_identifier)->toBe($guest->identifier);

    $shown = collect(app(GalleryActivity::class)($gallery, $gallery->currentVersion)['events'])->firstWhere('type', 'download');
    expect($shown['what'])->toBe('Gast Gästin · IMG_0001.jpg')->and($shown['size'])->toBe('original');
});

it('refuses when the gallery gives no downloads', function () {
    $gallery = galleryWithOriginal();
    $gallery->forceFill(['download_rule' => 'off'])->save();

    downloadImage($gallery)->assertForbidden();
});

it('refuses when originals are not offered', function () {
    $gallery = galleryWithOriginal();
    $gallery->forceFill(['download_sizes' => ['web']])->save();

    downloadImage($gallery)->assertNotFound();
});

it('wants the download pin when the gallery has one', function () {
    $gallery = galleryWithOriginal();
    $gallery->rotateDownloadPin('4711');

    downloadImage($gallery)->assertStatus(422);
    downloadImage($gallery, ['pin' => '0000'])->assertStatus(422);
    downloadImage($gallery, ['pin' => '4711'])->assertOk();
});

it('throttles wrong image download pins per IP without locking out a clean IP', function () {
    $gallery = galleryWithOriginal();
    $gallery->rotateDownloadPin('4711');
    $url = "/api/galleries/{$gallery->public_id}/download/bild";

    foreach (range(1, 30) as $ignored) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.21'])
            ->postJson($url, ['key' => 'galleries/t/a/original.jpg', 'pin' => '0000'])
            ->assertStatus(422);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.21'])
        ->postJson($url, ['key' => 'galleries/t/a/original.jpg', 'pin' => '4711'])
        ->assertStatus(422);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.22'])
        ->postJson($url, ['key' => 'galleries/t/a/original.jpg', 'pin' => '4711'])
        ->assertOk();
});

it('wants a confirmed guest when the gallery verifies addresses', function () {
    $gallery = galleryWithOriginal();
    $gallery->forceFill(['requires_verified_email' => true])->save();
    [, $pass] = confirmedGuest($gallery);

    downloadImage($gallery)->assertForbidden();
    downloadImage($gallery, ['guest_pass' => $pass])->assertOk();
});

it('wants the view pass of a locked gallery', function () {
    $gallery = galleryWithOriginal();
    $gallery->rotateViewPassword('geheim');

    downloadImage($gallery)->assertNotFound();
});

it('refuses a withdrawn gallery and a picture outside the version', function () {
    $gallery = galleryWithOriginal();

    downloadImage($gallery, ['key' => 'galleries/t/other.jpg'])->assertNotFound();

    $gallery->forceFill(['unpublished_at' => now()])->save();

    downloadImage($gallery)->assertNotFound();
});
