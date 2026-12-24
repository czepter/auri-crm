<?php

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\GalleryEmailVerificationLink;
use App\Gallery\Support\GalleryActivity;
use App\Media\Models\Asset;
use App\Media\Models\DownloadEvent;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Storage::fake('media');
});

function portalGalleryWithOriginal(): Gallery
{
    $gallery = Gallery::factory()->create();
    $asset = Asset::factory()->for($gallery)->create(['key' => 'galleries/t/a/original.jpg', 'filename' => 'IMG_0001.jpg']);
    Storage::disk('media')->put($asset->key, 'bytes');
    GalleryVersion::factory()->for($gallery)->create(['assets' => [['key' => $asset->key, 'width' => 4000, 'height' => 3000]]]);

    return $gallery->fresh();
}

function portalDownloadImage(Gallery $gallery, string $key = 'galleries/t/a/original.jpg')
{
    return test()->get("/galerien/{$gallery->public_id}/download/bild?key=".urlencode($key));
}

it('hands out one original under its own file name', function () {
    $response = portalDownloadImage(portalGalleryWithOriginal())->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('IMG_0001.jpg')
        ->and($response->streamedContent())->toBe('bytes');
});

it('refuses when the gallery gives no downloads', function () {
    $gallery = portalGalleryWithOriginal();
    $gallery->forceFill(['download_rule' => 'off'])->save();

    portalDownloadImage($gallery)->assertForbidden();
});

it('refuses when originals are not offered', function () {
    $gallery = portalGalleryWithOriginal();
    $gallery->forceFill(['download_sizes' => ['web']])->save();

    portalDownloadImage($gallery)->assertNotFound();
});

it('sends a guest who has not cleared the pin to the download screen', function () {
    $gallery = portalGalleryWithOriginal();
    $gallery->rotateDownloadPin('4821');

    portalDownloadImage($gallery)->assertRedirect("/galerien/{$gallery->public_id}/download");

    $this->post("/galerien/{$gallery->public_id}/download/pin", ['pin' => '4821']);

    portalDownloadImage($gallery)->assertOk();
});

it('sends a guest without a verified address to the download screen', function () {
    Notification::fake();
    $gallery = portalGalleryWithOriginal();
    $gallery->rotateEmailVerification(true);

    portalDownloadImage($gallery)->assertRedirect("/galerien/{$gallery->public_id}/download");

    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'anna@example.test']);
    $token = null;
    Notification::assertSentOnDemand(GalleryEmailVerificationLink::class, function ($notification, $channels, $notifiable) use (&$token) {
        $token = (string) str($notification->toMail($notifiable)->actionUrl)->afterLast('/');

        return true;
    });
    $this->get("/galerien/{$gallery->public_id}/download/email/{$token}");

    portalDownloadImage($gallery)->assertOk();
});

it('refuses a picture outside the version and a withdrawn gallery', function () {
    $gallery = portalGalleryWithOriginal();

    portalDownloadImage($gallery, 'galleries/t/other.jpg')->assertNotFound();

    $gallery->forceFill(['unpublished_at' => now()])->save();

    portalDownloadImage($gallery)->assertNotFound();
});

it('records the download with the confirmed guest and the file name', function () {
    $gallery = portalGalleryWithOriginal();
    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'anna@example.test', 'name' => 'Anna Beispiel']);

    portalDownloadImage($gallery)->assertOk();

    $event = DownloadEvent::sole();
    expect($event->zip_build_id)->toBeNull()
        ->and($event->asset_key)->toBe('galleries/t/a/original.jpg')
        ->and($event->gallery_version_id)->toBe($gallery->currentVersion->id);

    $shown = collect(app(GalleryActivity::class)($gallery, $gallery->currentVersion)['events'])->firstWhere('type', 'download');
    expect($shown['what'])->toContain('IMG_0001.jpg')->and($shown['size'])->toBe('original');
});
