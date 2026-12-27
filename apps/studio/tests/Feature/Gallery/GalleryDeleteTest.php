<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Gallery\Jobs\PurgeGalleryObjects;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryDownloadLink;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryView;
use App\Media\Models\Asset;
use App\Media\Models\AssetDerivative;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Media\Support\ImageVariant;
use App\Media\Support\Watermark;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents');
    $this->admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $this->actingAs($this->admin, 'staff');

    $this->seed = function (Gallery $gallery): Asset {
        $base = "galleries/{$gallery->tenant_id}/{$gallery->public_id}";
        $asset = Asset::factory()->create(['gallery_id' => $gallery->id, 'key' => "{$base}/originals/a/x.jpg", 'filename' => 'x.jpg']);
        AssetDerivative::factory()->create(['asset_id' => $asset->id, 'key' => "{$base}/derivatives/a/800.webp"]);
        Storage::disk('media')->put($asset->key, 'original');
        Storage::disk('media')->put("{$base}/derivatives/a/800.webp", 'derivative');
        Storage::disk('media')->put("{$base}/zips/b/part-1.zip", 'zip');

        return $asset;
    };
});

it('removes rows and storage objects, writes the export and a project note, and spares another gallery', function () {
    $case = ClientCase::factory()->create();
    $gallery = Gallery::factory()->create(['title' => 'Hochzeit', 'case_id' => $case->id]);
    $other = Gallery::factory()->create();
    ($this->seed)($gallery);
    $kept = ($this->seed)($other);

    $version = $gallery->publish();
    AssetFavorite::factory()->create(['gallery_version_id' => $version->id, 'asset_key' => 'originals/a/x.jpg']);
    AssetComment::factory()->create(['gallery_version_id' => $version->id, 'asset_key' => 'originals/a/x.jpg', 'body' => 'Schön']);

    AssetHide::create(['gallery_id' => $gallery->id, 'asset_key' => 'originals/a/x.jpg', 'contact_id' => Contact::factory()->create()->id]);
    GalleryView::create(['gallery_id' => $gallery->id, 'visitor_identifier' => 'v', 'viewed_on' => today()]);
    GalleryGuest::create(['gallery_id' => $gallery->id, 'email' => 'g@example.test', 'name' => 'G', 'identifier' => 'gid']);
    GalleryDownloadLink::create(['gallery_id' => $gallery->id, 'token_hash' => 'h', 'expires_at' => now()->addDay()]);
    $build = ZipBuild::factory()->create(['gallery_version_id' => $version->id]);
    ZipBuildPart::factory()->create(['zip_build_id' => $build->id, 'key' => 'elsewhere/part-1.zip']);
    Storage::disk('media')->put('elsewhere/part-1.zip', 'zip');

    $this->delete("/galerien/{$gallery->public_id}", ['title' => 'Hochzeit'])->assertRedirect(route('galleries.index'));

    expect(Gallery::find($gallery->id))->toBeNull()
        ->and(Asset::where('gallery_id', $gallery->id)->count())->toBe(0)
        ->and(AssetFavorite::count() + AssetComment::count() + AssetHide::count() + GalleryView::count() + GalleryGuest::count() + GalleryDownloadLink::count() + ZipBuild::count() + ZipBuildPart::count())->toBe(0)
        ->and(Storage::disk('media')->exists('elsewhere/part-1.zip'))->toBeFalse()
        ->and(Storage::disk('media')->allFiles("galleries/{$gallery->tenant_id}/{$gallery->public_id}"))->toBe([])
        ->and(Storage::disk('media')->exists($kept->key))->toBeTrue()
        ->and(Gallery::find($other->id))->not->toBeNull()
        ->and(Storage::disk('documents')->get("exports/galleries/{$gallery->public_id}.json"))->toContain('Schön')
        ->and($case->notes()->first()->body)->toContain("exports/galleries/{$gallery->public_id}.json")
        ->and(AuditLog::where('event', 'gallery.deleted')->count())->toBe(1);
});

it('refuses a wrong title', function () {
    $gallery = Gallery::factory()->create(['title' => 'Hochzeit']);

    $this->delete("/galerien/{$gallery->public_id}", ['title' => 'hochzeit '])->assertSessionHasErrors('title');

    expect(Gallery::find($gallery->id))->not->toBeNull();
});

it('is forbidden without the owner capability', function () {
    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Manager]), 'staff');
    $gallery = Gallery::factory()->create(['title' => 'Hochzeit']);

    $this->delete("/galerien/{$gallery->public_id}", ['title' => 'Hochzeit'])->assertForbidden();
});

it('purges idempotently and tolerates objects that are gone', function () {
    Storage::disk('media')->put('galleries/t/g/originals/a/x.jpg', 'x');
    Storage::disk('media')->put('quarantine/q/x.jpg', 'x');

    $job = new PurgeGalleryObjects('galleries/t/g/', ['quarantine/q/x.jpg', 'quarantine/missing.jpg']);
    $job->handle();
    $job->handle();

    expect(Storage::disk('media')->allFiles())->toBe([]);
});

it('writes the export of a deleted gallery into the documents area', function () {
    $gallery = Gallery::factory()->create(['title' => 'Hochzeit']);

    $this->delete("/galerien/{$gallery->public_id}", ['title' => 'Hochzeit']);

    Storage::disk('documents')->assertExists("exports/galleries/{$gallery->public_id}.json");
    Storage::disk('media')->assertMissing("exports/galleries/{$gallery->public_id}.json");
});

it('removes the cached variants with and without watermark and keeps those of another gallery', function () {
    $gallery = Gallery::factory()->create(['title' => 'Hochzeit']);
    $other = Gallery::factory()->create();
    $media = Storage::disk('media');

    $variants = fn (Asset $asset) => collect([[400, 'jpeg', null], [800, 'webp', new Watermark('Studio', null)], [800, 'webp', new Watermark('Alter Name', null)]])
        ->each(function (array $variant) use ($asset, $media) {
            $media->put($asset->key, syntheticJpeg());
            ImageVariant::deliver($asset->key, ...$variant);
        });
    $variants(($this->seed)($gallery));
    $variants(($this->seed)($other));
    $kept = $media->allFiles('variants');
    expect($kept)->toHaveCount(6);

    $lena = Contact::factory()->create(['name' => 'Lena Meier']);
    $version = $gallery->publish();
    AssetFavorite::factory()->create(['gallery_version_id' => $version->id, 'asset_key' => 'originals/a/x.jpg', 'contact_id' => $lena->id]);

    $this->delete("/galerien/{$gallery->public_id}", ['title' => 'Hochzeit'])->assertRedirect(route('galleries.index'));

    $prefix = "galleries/{$other->tenant_id}/{$other->public_id}/";
    expect($media->allFiles('variants'))->toHaveCount(3)
        ->and(collect($media->allFiles('variants'))->every(fn (string $path) => str_contains($path, $prefix)))->toBeTrue()
        ->and(json_decode(Storage::disk('documents')->get("exports/galleries/{$gallery->public_id}.json"), true)['favorites'][0])
        ->toMatchArray(['by' => 'Lena Meier', 'contact' => $lena->public_id]);
});

it('runs the purge a second time, after any request that loaded the gallery before', function () {
    Queue::fake();
    $gallery = Gallery::factory()->create(['title' => 'Hochzeit']);

    $this->delete("/galerien/{$gallery->public_id}", ['title' => 'Hochzeit']);

    Queue::assertPushed(PurgeGalleryObjects::class, 2);
    Queue::assertPushed(PurgeGalleryObjects::class, fn (PurgeGalleryObjects $job) => $job->delay === PurgeGalleryObjects::SECOND_RUN_DELAY);
});

it('fails the purge visibly when the storage refuses a delete', function () {
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('directories')->andReturn([]);
    $disk->shouldReceive('deleteDirectory')->andReturnFalse();
    Storage::set('media', $disk);

    (new PurgeGalleryObjects('galleries/t/g/'))->handle();
})->throws(RuntimeException::class, 'Cannot delete everything under galleries/t/g/');
