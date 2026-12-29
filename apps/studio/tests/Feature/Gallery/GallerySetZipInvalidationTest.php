<?php

use App\Gallery\Actions\BuildGalleryZip;
use App\Gallery\Actions\DeleteGallerySet;
use App\Gallery\Actions\NotifyZipWaiters;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Media\Enums\AssetStatus;
use App\Media\Enums\ZipBuildScope;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Media\Models\ZipBuildWaiter;
use App\Support\Surface;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::ADMIN));

it('marks ready and building guest zip builds stale when set access changes, leaving client builds ready', function () {
    $staff = staffMember();
    $gallery = Gallery::factory()->create();
    $set = $gallery->sets()->first();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/a.jpg', 'status' => AssetStatus::Ready]);
    $version = $gallery->fresh()->publish();

    $guestReady = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Ready, 'guests' => true,
    ]);
    $guestBuilding = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Web, 'status' => ZipBuildStatus::Building, 'guests' => true,
    ]);
    $clientReady = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Ready, 'guests' => false,
    ]);

    // Renaming the set alone must not invalidate any build.
    $this->actingAs($staff, 'staff')
        ->patch("/galerien/{$gallery->public_id}/sets/{$set->public_id}", ['name' => 'Umbenannt'])
        ->assertRedirect();

    expect($guestReady->fresh()->status)->toBe(ZipBuildStatus::Ready)
        ->and($guestBuilding->fresh()->status)->toBe(ZipBuildStatus::Building)
        ->and($clientReady->fresh()->status)->toBe(ZipBuildStatus::Ready);

    // Changing access to internal invalidates guest Ready & Building builds only.
    $this->actingAs($staff, 'staff')
        ->patch("/galerien/{$gallery->public_id}/sets/{$set->public_id}", ['access' => GallerySet::INTERNAL])
        ->assertRedirect();

    expect($guestReady->fresh()->status)->toBe(ZipBuildStatus::Stale)
        ->and($guestBuilding->fresh()->status)->toBe(ZipBuildStatus::Stale)
        ->and($clientReady->fresh()->status)->toBe(ZipBuildStatus::Ready);
});

it('does not notify waiters when a zip build is stale', function () {
    Notification::fake();
    Storage::fake('media');
    $gallery = Gallery::factory()->create();
    $set = $gallery->sets()->first();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/a.jpg', 'status' => AssetStatus::Ready]);
    Storage::disk('media')->put('galleries/g/a.jpg', 'jpeg-bytes');
    $version = $gallery->fresh()->publish();

    $build = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Stale, 'guests' => true,
    ]);
    ZipBuildPart::factory()->for($build)->create(['part_number' => 1]);
    [$guest] = confirmedGuest($gallery, 'anna@example.test');
    $waiter = ZipBuildWaiter::create(['zip_build_id' => $build->id, 'gallery_guest_id' => $guest->id]);

    app(NotifyZipWaiters::class)($build);

    Notification::assertNothingSent();
    expect($waiter->fresh()->notified_at)->toBeNull();

    // An in-flight build turned stale mid-flight also neither turns Ready nor notifies.
    $captured = [];
    $aborted = [];
    app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));
    app(BuildGalleryZip::class)($build, attempt: 'a1');

    Notification::assertNothingSent();
    expect($build->fresh()->status)->toBe(ZipBuildStatus::Stale);
});

it('keeps assets hidden from guests when an internal set is deleted into another internal set and invalidates guest zips across access boundaries', function () {
    $gallery = Gallery::factory()->create();
    $publicSet = $gallery->sets()->first();
    $publicSet->update(['access' => GallerySet::GUESTS, 'name' => 'Öffentlich']);

    $internalA = $gallery->sets()->create(['name' => 'Intern A', 'position' => 1, 'access' => GallerySet::INTERNAL]);
    $internalB = $gallery->sets()->create(['name' => 'Intern B', 'position' => 2, 'access' => GallerySet::INTERNAL]);

    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $publicSet->id, 'key' => 'galleries/g/pub.jpg', 'status' => AssetStatus::Ready]);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $internalA->id, 'key' => 'galleries/g/secret.jpg', 'status' => AssetStatus::Ready]);

    $version = $gallery->fresh()->publish();
    $guestZip = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Ready, 'guests' => true,
    ]);

    app(DeleteGallerySet::class)($internalA, $internalB);

    expect(collect($version->fresh()->assetsFor(false))->pluck('key')->all())->toBe(['galleries/g/pub.jpg'])
        ->and($guestZip->fresh()->status)->toBe(ZipBuildStatus::Ready);

    app(DeleteGallerySet::class)($publicSet, $internalB);

    expect($version->fresh()->assetsFor(false))->toBe([])
        ->and($guestZip->fresh()->status)->toBe(ZipBuildStatus::Stale);
});

it('does not notify waiters when the gallery expired or was withdrawn while building', function () {
    Notification::fake();
    $gallery = Gallery::factory()->create(['expires_at' => now()->subDay()->toDateString()]);
    $set = $gallery->sets()->first();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/a.jpg', 'status' => AssetStatus::Ready]);
    $version = $gallery->fresh()->publish();

    $build = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Ready, 'guests' => true,
    ]);
    ZipBuildPart::factory()->for($build)->create(['part_number' => 1]);
    [$guest] = confirmedGuest($gallery, 'anna@example.test');
    $waiter = ZipBuildWaiter::create(['zip_build_id' => $build->id, 'gallery_guest_id' => $guest->id]);

    app(NotifyZipWaiters::class)($build);

    Notification::assertNothingSent();
    expect($waiter->fresh()->notified_at)->toBeNull();
});
