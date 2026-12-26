<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Gallery\Actions\BuildGalleryZip;
use App\Gallery\Actions\IngestCompletedUpload;
use App\Gallery\Actions\PublishGallery;
use App\Gallery\Actions\WithdrawGallery;
use App\Gallery\Jobs\PurgeWithheldAssets;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\WithheldAssets;
use App\Integration\Models\ApiToken;
use App\Media\Enums\ZipBuildScope;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Media\Support\ImageVariant;
use App\Models\StudioSettings;
use App\Models\User;
use App\Support\Surface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    $this->staff = User::factory()->withMfa()->create();
});

/** Ein Bild mit Original, Derivat und Cache mit und ohne Wasserzeichen. */
function storedAsset(Gallery $gallery, string $name, ?string $key = null): Asset
{
    $key ??= "galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/{$name}/{$name}.jpg";
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id, 'gallery_set_id' => $gallery->sets()->first()->id,
        'key' => $key, 'filename' => "{$name}.jpg", 'width' => 200, 'height' => 100, 'byte_size' => strlen(syntheticJpeg(20, 10)),
    ]);
    $derivative = "galleries/{$gallery->tenant_id}/{$gallery->public_id}/derivatives/{$name}/800.webp";
    $asset->derivatives()->create(['width' => 800, 'format' => 'webp', 'key' => $derivative, 'bytes' => 1]);
    Storage::disk('media')->put($key, syntheticJpeg(20, 10));
    Storage::disk('media')->put($derivative, 'd');
    cachedVariants($key);

    return $asset;
}

/** @return list<string> */
function storedFiles(Asset $asset): array
{
    return [
        $asset->key,
        ...$asset->derivatives()->pluck('key'),
        "variants/800/webp/{$asset->key}.webp",
        "variants/400/jpeg/0123456789abcdef/{$asset->key}.jpeg",
    ];
}

/** @return array{0: Gallery, 1: list<Asset>} */
function publishedImages(int $count = 3, ?Gallery $gallery = null): array
{
    $gallery ??= Gallery::factory()->create();
    $assets = array_map(fn (int $n) => storedAsset($gallery, "bild{$n}"), range(1, $count));
    app(PublishGallery::class)($gallery->fresh());

    return [$gallery->fresh(), $assets];
}

function removeImages(Gallery $gallery, Asset ...$assets): void
{
    useSurface(Surface::ADMIN);
    test()->actingAs(test()->staff, 'staff')
        ->delete("/galerien/{$gallery->public_id}/bilder", ['asset_ids' => array_column($assets, 'public_id')])
        ->assertRedirect();
}

function republish(Gallery $gallery): void
{
    app(PublishGallery::class)($gallery->fresh());
}

function apiImage(GalleryVersion $version, Asset $asset, int $width = 400, string $format = 'jpeg')
{
    useSurface(Surface::API);

    return test()->get("/api/gallery-versions/{$version->public_id}/images/{$asset->key}?w={$width}&fmt={$format}");
}

function portalImage(GalleryVersion $version, Asset $asset, int $width = 400, string $format = 'jpeg')
{
    useSurface(Surface::PORTAL);

    return test()->get("/galerie-bilder/{$version->public_id}/{$asset->key}?w={$width}&fmt={$format}");
}

function studioImage(Gallery $gallery, Asset $asset, string $route)
{
    useSurface(Surface::ADMIN);

    return test()->actingAs(test()->staff, 'staff')
        ->get("/galerien/{$gallery->public_id}/bilder/{$asset->public_id}/{$route}");
}

function expectWithheld(Gallery $gallery, GalleryVersion $old, Asset $asset): void
{
    foreach (ImageVariant::WIDTHS as $width) {
        foreach (ImageVariant::FORMATS as $format) {
            apiImage($old, $asset, $width, $format)->assertNotFound();
            portalImage($old, $asset, $width, $format)->assertNotFound();
        }
    }

    useSurface(Surface::API);
    test()->postJson("/api/galleries/{$gallery->public_id}/download/bild", ['key' => $asset->key])->assertNotFound();
    studioImage($gallery, $asset, 'original')->assertNotFound();
    studioImage($gallery, $asset, 'vorschau?w=400&fmt=jpeg')->assertNotFound();
}

function expectPurged(Asset $asset): void
{
    foreach (storedFiles($asset) as $path) {
        Storage::disk('media')->assertMissing($path);
    }
}

function expectStored(Asset $asset): void
{
    foreach (storedFiles($asset) as $path) {
        Storage::disk('media')->assertExists($path);
    }
}

it('serves a removed image until the republish, then blocks and purges it', function (int $removed) {
    [$gallery, $assets] = publishedImages(3);
    $old = $gallery->currentVersion;
    $gone = array_slice($assets, 0, $removed);

    removeImages($gallery, ...$gone);

    foreach ($gone as $asset) {
        apiImage($old, $asset)->assertOk();
        portalImage($old, $asset)->assertOk();
        studioImage($gallery, $asset, 'original')->assertRedirect();
        studioImage($gallery, $asset, 'vorschau?w=400&fmt=jpeg')->assertOk();
        expectStored($asset);
    }

    republish($gallery);

    foreach ($gone as $asset) {
        expectWithheld($gallery, $old, $asset);
        apiImage($gallery->fresh()->currentVersion, $asset)->assertNotFound();
        expectPurged($asset);
        expect($asset->fresh())->not->toBeNull();
    }

    apiImage($old, $assets[2])->assertOk();
    expectStored($assets[2]);
})->with(['one image' => 1, 'several images' => 2]);

it('purges a removed image when the republish goes through the api', function () {
    [$gallery, $assets] = publishedImages(2);
    removeImages($gallery, $assets[0]);

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManagePortalAccess)->create();
    $this->withHeaders(['Authorization' => 'Bearer '.bearerToken($token), 'Idempotency-Key' => 'purge-1'])
        ->postJson("/api/gallery-records/{$gallery->public_id}/publish")
        ->assertOk();

    expectPurged($assets[0]);
});

it('withholds a never published image right away', function () {
    $gallery = Gallery::factory()->create();
    $asset = storedAsset($gallery, 'entwurf');

    removeImages($gallery, $asset);

    studioImage($gallery, $asset, 'original')->assertNotFound();
    studioImage($gallery, $asset, 'vorschau?w=400&fmt=jpeg')->assertNotFound();
    expectPurged($asset);
});

it('withholds an image added after the last publish right away', function () {
    [$gallery, $assets] = publishedImages(1);
    $late = storedAsset($gallery, 'spaet');

    removeImages($gallery, $late);

    studioImage($gallery, $late, 'vorschau?w=400&fmt=jpeg')->assertNotFound();
    expectPurged($late);
    expectStored($assets[0]);
});

function replaceImage(Gallery $gallery, Asset $old): void
{
    $upload = completedUpload($gallery, syntheticJpeg(), $old->filename);
    $upload->forceFill(['gallery_set_id' => $old->gallery_set_id, 'replaces_asset_id' => $old->id])->save();

    app(IngestCompletedUpload::class)($upload);
}

it('keeps a replaced published image until the republish', function () {
    [$gallery, $assets] = publishedImages(2);
    $old = $gallery->currentVersion;

    replaceImage($gallery, $assets[0]);

    apiImage($old, $assets[0])->assertOk();
    expectStored($assets[0]);

    republish($gallery);

    apiImage($old, $assets[0])->assertNotFound();
    portalImage($old, $assets[0])->assertNotFound();
    expectPurged($assets[0]);
});

it('keeps an image replaced by the very same file, in the draft and in storage after the republish', function () {
    [$gallery, $assets] = publishedImages(2);
    $bytes = syntheticJpeg(20, 10);
    $assets[0]->forceFill(['checksum' => hash('sha256', $bytes)])->save();
    $upload = completedUpload($gallery, $bytes, $assets[0]->filename);
    $upload->forceFill(['gallery_set_id' => $assets[0]->gallery_set_id, 'replaces_asset_id' => $assets[0]->id])->save();

    app(IngestCompletedUpload::class)($upload);
    republish($gallery);

    expect($assets[0]->fresh()->removed_from_draft_at)->toBeNull()
        ->and($upload->fresh()->asset_id)->toBe($assets[0]->id)
        ->and(WithheldAssets::keysOf($gallery->fresh()->currentVersion->assets))->toContain($assets[0]->key);
    Storage::disk('media')->assertExists($assets[0]->key);
});

it('purges a replaced never published image right away', function () {
    $gallery = Gallery::factory()->create();
    $asset = storedAsset($gallery, 'entwurf');

    replaceImage($gallery, $asset);

    expectPurged($asset);
});

it('tells the duplicate check whether customers still see the duplicate', function () {
    [$gallery, $assets] = publishedImages(1);
    $draft = storedAsset($gallery, 'spaet');
    $check = function () use ($gallery, $assets, $draft) {
        useSurface(Surface::ADMIN);

        return collect(test()->actingAs(test()->staff, 'staff')->postJson("/galerien/{$gallery->public_id}/uploads/pruefen", [
            'files' => array_map(fn (Asset $asset) => ['filename' => $asset->filename, 'size' => $asset->byte_size], [$assets[0], $draft]),
        ])->assertOk()->json('duplicates'))->pluck('published', 'filename')->all();
    };

    expect($check())->toBe(['bild1.jpg' => true, 'spaet.jpg' => false]);

    app(WithdrawGallery::class)($gallery, null);

    expect($check())->toBe(['bild1.jpg' => false, 'spaet.jpg' => false]);
});

it('tells the studio grid which images customers see', function () {
    [$gallery] = publishedImages(1);
    storedAsset($gallery, 'spaet');
    useSurface(Surface::ADMIN);
    $this->actingAs($this->staff, 'staff');
    $published = fn () => collect(props("/galerien/{$gallery->public_id}")['assets'])->pluck('published', 'filename')->all();

    expect($published())->toBe(['bild1.jpg' => true, 'spaet.jpg' => false]);

    app(WithdrawGallery::class)($gallery, null);

    expect($published())->toBe(['bild1.jpg' => false, 'spaet.jpg' => false]);
});

/** @return array{zip: ZipBuild, part: ZipBuildPart, url: string} */
function zipOf(Gallery $gallery, GalleryVersion $version): array
{
    $zip = ZipBuild::factory()->for($version, 'galleryVersion')->create(['status' => ZipBuildStatus::Ready, 'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original]);
    $prefix = "galleries/{$gallery->tenant_id}/{$gallery->public_id}/zips/{$zip->public_id}";
    $part = ZipBuildPart::factory()->for($zip)->create(['part_number' => 1, 'key' => "{$prefix}/part-1.zip", 'byte_size' => 3]);
    Storage::disk('media')->put($part->key, 'zip');
    Storage::disk('media')->put("{$prefix}/toter-versuch/part-1.zip", 'zip');

    useSurface(Surface::API);
    $url = URL::temporarySignedRoute('api.galleries.download.part', now()->addHour(), [
        'gallery' => $gallery->public_id, 'zipBuildPart' => $part->public_id, 'guestId' => 'guest-1',
    ], absolute: false);

    return compact('zip', 'part', 'url');
}

it('closes an old zip link after the republish and builds the new one without the image', function () {
    [$gallery, $assets] = publishedImages(2);
    ['zip' => $zip, 'part' => $part, 'url' => $url] = zipOf($gallery, $gallery->currentVersion);
    app()->instance(S3Client::class, mockS3Client(new MockHandler([new Result(['Body' => Utils::streamFor('zip')])])));

    removeImages($gallery, $assets[0]);
    useSurface(Surface::API);
    $this->get($url)->assertOk();

    republish($gallery);

    useSurface(Surface::API);
    $this->get($url)->assertNotFound();
    Storage::disk('media')->assertMissing($part->key);
    Storage::disk('media')->assertMissing(dirname($part->key).'/toter-versuch/part-1.zip');
    expect($zip->fresh()->status)->toBe(ZipBuildStatus::Stale);

    $captured = [];
    $aborted = [];
    app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));
    $next = ZipBuild::create([
        'gallery_version_id' => $gallery->fresh()->currentVersion->id,
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Building,
    ]);
    app(BuildGalleryZip::class)($next);

    expect($next->fresh()->status)->toBe(ZipBuildStatus::Ready)
        ->and(assembledUpload($captured, 'upload-1'))->toContain('bild2.jpg')->not->toContain('bild1.jpg');
});

it('blocks a zip link even before the purge has run', function () {
    [$gallery, $assets] = publishedImages(2);
    ['url' => $url] = zipOf($gallery, $gallery->currentVersion);
    app()->instance(S3Client::class, mockS3Client(new MockHandler([])));

    Queue::fake();
    removeImages($gallery, $assets[0]);
    republish($gallery);

    useSurface(Surface::API);
    $this->get($url)->assertNotFound();
    expectStored($assets[0]);
    apiImage($gallery->versions()->where('version', 1)->sole(), $assets[0])->assertNotFound();
});

it('brings nothing back after withdrawing and publishing again', function (bool $changed) {
    [$gallery, $assets] = publishedImages(3);
    $old = $gallery->currentVersion;
    removeImages($gallery, $assets[0]);
    republish($gallery);
    app(WithdrawGallery::class)($gallery->fresh(), null);

    if ($changed) {
        removeImages($gallery, $assets[1]);
    }

    republish($gallery);

    apiImage($old, $assets[0])->assertNotFound();
    portalImage($old, $assets[0])->assertNotFound();
    expectPurged($assets[0]);
    $changed ? expectPurged($assets[1]) : expectStored($assets[1]);
})->with(['unchanged draft' => false, 'changed draft' => true]);

it('leaves other galleries and other studios alone', function () {
    [$gallery, $assets] = publishedImages(2);
    [$neighbour, $theirs] = publishedImages(1, Gallery::factory()->create());
    $shared = Asset::factory()->create([
        'gallery_id' => $neighbour->id, 'gallery_set_id' => $neighbour->sets()->first()->id, 'key' => $assets[0]->key,
    ]);
    $home = config('tenancy.tenant_id');
    $settings = StudioSettings::current()->replicate()->forceFill(['tenant_id' => '00000000-0000-4000-8000-000000000002', 'public_id' => Str::lower(Str::random(24))]);
    config(['tenancy.tenant_id' => $settings->tenant_id]);
    $settings->save();
    [$foreign, $foreignAssets] = publishedImages(1);
    config(['tenancy.tenant_id' => $home]);

    removeImages($gallery, $assets[0]);
    republish($gallery);

    Storage::disk('media')->assertExists($shared->key);
    expectStored($theirs[0]);
    apiImage($neighbour->currentVersion, $theirs[0])->assertOk();

    config(['tenancy.tenant_id' => $foreign->tenant_id]);
    expectStored($foreignAssets[0]);
    apiImage($foreign->currentVersion, $foreignAssets[0])->assertOk();
});

it('runs twice and takes a variant written between the runs', function () {
    [$gallery, $assets] = publishedImages(2);
    Queue::fake();
    removeImages($gallery, $assets[0]);
    republish($gallery);

    $jobs = Queue::pushed(PurgeWithheldAssets::class);
    expect($jobs)->toHaveCount(2)
        ->and($jobs[1]->delay)->toBe(600);

    $jobs[0]->handle();
    cachedVariants($assets[0]->key);
    $jobs[1]->handle();

    expectPurged($assets[0]);
});

it('keeps the original of an image the job no longer finds withheld', function () {
    [$gallery, $assets] = publishedImages(1);
    $assets[0]->update(['removed_from_draft_at' => now()]);

    (new PurgeWithheldAssets([$assets[0]->id]))->handle();

    expectStored($assets[0]);
});

it('lists old removed images and deletes them only with --delete', function () {
    [$gallery, $assets] = publishedImages(2);
    $old = storedAsset($gallery, 'alt');
    $old->update(['removed_from_draft_at' => now()]);
    $assets[0]->update(['removed_from_draft_at' => now()]);

    $this->artisan('galleries:removed-images')
        ->expectsOutputToContain("{$gallery->tenant_id} {$gallery->public_id} {$old->public_id} {$old->key}")
        ->doesntExpectOutputToContain($assets[0]->public_id)
        ->assertSuccessful();
    expectStored($old);

    $this->artisan('galleries:removed-images --delete')
        ->expectsOutputToContain($old->public_id)
        ->assertSuccessful();
    expectPurged($old);
    expectStored($assets[0]);
    expectStored($assets[1]);
});

it('answers every screen after a referenced image was purged', function () {
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    [$gallery, $assets] = publishedImages(2, Gallery::factory()->for($project, 'case')->create());
    $gone = $assets[0];
    $old = $gallery->currentVersion;
    $gallery->update(['cover_asset_id' => $gone->id]);
    AssetFavorite::create(['gallery_version_id' => $old->id, 'asset_key' => $gone->key, 'guest_identifier' => 'g-1']);
    AssetComment::create(['gallery_version_id' => $old->id, 'asset_key' => $gone->key, 'guest_identifier' => 'g-1', 'body' => 'schön']);
    $list = GalleryList::unnamedFor($gallery, $contact);
    $list->items()->create(['asset_key' => $gone->key]);
    GalleryList::albumFor($gallery, $contact)->items()->create(['asset_key' => $gone->key]);

    removeImages($gallery, $gone);
    republish($gallery);

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal');
    $page = props("/galerien/{$gallery->public_id}");
    expect(json_encode([$page['assets'], $page['hiddenAssets'], $page['lists'], $page['coverImage']], JSON_UNESCAPED_SLASHES))->not->toContain($gone->key)
        ->and($page['album']['count'])->toBe(0)
        ->and($page['guests']['comments'])->toBe(0)
        ->and($list->items()->count())->toBe(1);

    useSurface(Surface::ADMIN);
    $this->actingAs($this->staff, 'staff');
    $images = props("/galerien/{$gallery->public_id}/bilder");
    expect(array_column($images['assets'], 'key'))->toBe([$assets[1]->key]);
    $activity = props("/galerien/{$gallery->public_id}/aktivitaet");
    expect(json_encode($activity, JSON_UNESCAPED_SLASHES))->not->toContain($gone->public_id);

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageShoots)->create();
    $this->withHeader('Authorization', 'Bearer '.bearerToken($token));
    $this->getJson("/api/gallery-records/{$gallery->public_id}")->assertOk();
    $this->getJson("/api/gallery-records/{$gallery->public_id}/favorites")->assertOk()->assertJsonPath('data', []);
});
