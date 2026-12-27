<?php

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::API));

/** A tiny real image, so imagecreatefromstring() has something to decode. */
function fakeOriginalBytes(): string
{
    $image = imagecreatetruecolor(200, 100);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 120, 60));
    ob_start();
    imagejpeg($image);

    return ob_get_clean();
}

function publishedVersionWithAsset(string $key = 'galleries/g1/a.jpg')
{
    Storage::fake('media');
    Storage::disk('media')->put($key, fakeOriginalBytes());

    $gallery = Gallery::factory()->create();
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => $key, 'filename' => basename($key), 'width' => 200, 'height' => 100]);

    return $gallery->fresh()->publish();
}

it('rejects a width outside the allowed set', function () {
    $version = publishedVersionWithAsset();

    $this->get("/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg?w=999&fmt=webp")
        ->assertStatus(422);
});

it('rejects a format outside the allowed set', function () {
    $version = publishedVersionWithAsset();

    $this->get("/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg?w=400&fmt=gif")
        ->assertStatus(422);
});

it('404s a key that is not in this version\'s own assets, even if it exists on the disk', function () {
    $version = publishedVersionWithAsset();
    Storage::disk('media')->put('galleries/g1/not-listed.jpg', fakeOriginalBytes());

    $this->get("/api/gallery-versions/{$version->public_id}/images/galleries/g1/not-listed.jpg?w=400&fmt=webp")
        ->assertNotFound();
});

it('streams a resized webp variant with an immutable cache header', function () {
    $version = publishedVersionWithAsset();

    $response = $this->get("/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg?w=400&fmt=webp");

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/webp');

    // Symfony's ResponseHeaderBag reorders Cache-Control directives when it
    // composes the header, so assert on the directives themselves.
    $cacheControl = $response->headers->get('Cache-Control');
    expect($cacheControl)->toContain('public')
        ->toContain('immutable')
        ->toContain('max-age=31536000');

    $decoded = getimagesizefromstring($response->streamedContent());
    expect($decoded[0])->toBe(200); // the 200x100 source is narrower than the 400 requested — never upscaled
});

it('streams an avif variant', function () {
    $version = publishedVersionWithAsset();

    $response = $this->get("/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg?w=400&fmt=avif");

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/avif');
});

it('keeps serving an old version\'s image after a republish, unchanged', function () {
    Storage::fake('media');
    Storage::disk('media')->put('galleries/g1/a.jpg', fakeOriginalBytes());

    $gallery = Gallery::factory()->create();
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    $asset = Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g1/a.jpg', 'filename' => 'a.jpg', 'width' => 200, 'height' => 100]);
    $v1 = $gallery->fresh()->publish();

    $asset->set->assets()->save(Asset::factory()->make(['gallery_id' => $gallery->id]));
    $gallery->fresh()->publish();

    $this->get("/api/gallery-versions/{$v1->public_id}/images/galleries/g1/a.jpg?w=400&fmt=webp")
        ->assertOk();
});

// G-01 (#229): the filmstrip asks for 33 previews at once, and every one of
// them re-decoded the original until the encode was kept.
it('encodes a width and format once and serves the stored bytes after that', function () {
    $version = publishedVersionWithAsset();
    $url = "/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg?w=400&fmt=webp";

    $first = $this->get($url)->assertOk()->streamedContent();

    Storage::disk('media')->assertExists('variants/400/webp/galleries/g1/a.jpg.webp');

    // Nothing left to decode: a second answer can only come from the store.
    Storage::disk('media')->delete('galleries/g1/a.jpg');

    expect($this->get($url)->assertOk()->streamedContent())->toBe($first);
});

it('serves precomputed unwatermarked derivatives directly without re-encoding or downloading the original', function () {
    Storage::fake('media');
    $gallery = Gallery::factory()->create();
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    $key = 'galleries/g1/originals/a.jpg';
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => $key,
        'filename' => 'a.jpg',
        'width' => 4000,
        'height' => 3000,
    ]);

    foreach ([[800, 'webp', 'precomputed-800-webp'], [2560, 'avif', 'precomputed-2560-avif']] as [$w, $fmt, $bytes]) {
        $dKey = "galleries/g1/derivatives/{$asset->public_id}/{$w}.{$fmt}";
        Storage::disk('media')->put($dKey, $bytes);
        $asset->derivatives()->create(['width' => $w, 'format' => $fmt, 'key' => $dKey, 'bytes' => strlen($bytes)]);
    }

    $version = $gallery->fresh()->publish();
    Process::fake();

    $guestWebp = $this->get("/api/gallery-versions/{$version->public_id}/images/{$key}?w=800&fmt=webp")->assertOk();
    expect($guestWebp->streamedContent())->toBe('precomputed-800-webp');

    $guestAvif2400 = $this->get("/api/gallery-versions/{$version->public_id}/images/{$key}?w=2400&fmt=avif")->assertOk();
    expect($guestAvif2400->streamedContent())->toBe('precomputed-2560-avif');

    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create();
    $preview = $this->actingAs($staff, 'staff')
        ->get("/galerien/{$gallery->public_id}/bilder/{$asset->public_id}/vorschau?w=2400&fmt=avif")
        ->assertOk();
    expect($preview->streamedContent())->toBe('precomputed-2560-avif')
        ->and(Storage::disk('media')->allFiles('variants'))->toBe([]);

    Process::assertNothingRan();
});

it('caches an image variant in the media area', function () {
    $version = publishedVersionWithAsset();
    Storage::fake('documents');

    $this->get("/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg?w=400&fmt=webp")->assertOk();

    Storage::disk('media')->assertExists('variants/400/webp/galleries/g1/a.jpg.webp');
    Storage::disk('documents')->assertMissing('variants/400/webp/galleries/g1/a.jpg.webp');
});
