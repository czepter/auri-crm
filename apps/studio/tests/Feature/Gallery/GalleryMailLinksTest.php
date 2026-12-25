<?php

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\GalleryGuestCode;
use App\Gallery\Notifications\GalleryZipReady;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    Notification::fake();
    config(['services.gallery.url' => 'https://galerie.studio.test']);
});

function sentMailHtml(string $class): string
{
    $html = null;

    Notification::assertSentOnDemand($class, function ($notification, $channels, $notifiable) use (&$html) {
        $html = (string) $notification->toMail($notifiable)->render();

        return true;
    });

    return $html;
}

it('links the guest code mail to the public gallery address', function () {
    $gallery = Gallery::factory()->create();

    $this->postJson("/api/galleries/{$gallery->public_id}/guest", ['email' => 'anna@example.test', 'name' => 'Anna'])
        ->assertOk();

    expect(sentMailHtml(GalleryGuestCode::class))
        ->toContain("https://galerie.studio.test/{$gallery->prefix}/{$gallery->slug}?bestaetigung=")
        ->not->toContain('localhost');
});

it('links the download mail to the public gallery address when the archive already stands', function () {
    $version = GalleryVersion::factory()->for(Gallery::factory())->create();
    $gallery = $version->gallery;
    $build = ZipBuild::factory()->for($version, 'galleryVersion')->create(['status' => ZipBuildStatus::Ready, 'size' => ZipBuildSize::Web, 'guests' => true]);
    ZipBuildPart::factory()->for($build)->create(['part_number' => 1]);

    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", ['email' => 'anna@example.test', 'size' => 'web'])
        ->assertStatus(202);

    expect(sentMailHtml(GalleryZipReady::class))
        ->toContain("https://galerie.studio.test/{$gallery->prefix}/{$gallery->slug}/download/")
        ->not->toContain('localhost');
});
