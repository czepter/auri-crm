<?php

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryVersion;
use App\Media\Enums\AssetStatus;
use App\Media\Models\Asset;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('publishing again creates a new version and leaves the previous one serving its exact original contents', function () {
    $gallery = Gallery::factory()->create(['title' => 'Verlobung']);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'a1', 'filename' => 'a1']);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'a2', 'filename' => 'a2']);

    $v1 = $gallery->fresh()->publish();

    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'a3', 'filename' => 'a3']);
    $gallery->update(['title' => 'Verlobung (korrigiert)']);
    $v2 = $gallery->fresh()->publish();

    expect($v2->id)->not->toBe($v1->id)
        ->and($v2->version)->toBe(2)
        ->and($v2->title)->toBe('Verlobung (korrigiert)')
        ->and(collect($v2->assets)->pluck('key')->all())->toBe(['a1', 'a2', 'a3']);

    // v1's exact original snapshot — untouched by the edit, untouched by v2.
    $v1->refresh();
    expect($v1->version)->toBe(1)
        ->and($v1->title)->toBe('Verlobung')
        ->and(collect($v1->assets)->pluck('key')->all())->toBe(['a1', 'a2']);

    expect($gallery->currentVersion()->first()->id)->toBe($v2->id);
    expect(collect(GalleryVersion::findByPublicId($v1->public_id)->assets)->pluck('key')->all())->toBe(['a1', 'a2']);
});

it('snapshots the rows, the design and the cover', function () {
    $gallery = Gallery::factory()->create(['design' => ['cover' => 'stripe', 'colour' => 'dark', 'grid' => 'dense', 'font' => null]]);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();

    $first = Asset::factory()->create([
        'gallery_id' => $gallery->id, 'gallery_set_id' => $set->id,
        'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg', 'taken_at' => '2026-08-22 10:00:00',
    ]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id, 'gallery_set_id' => $set->id,
        'key' => 'galleries/g/b.jpg', 'filename' => 'b.jpg', 'taken_at' => '2026-08-22 09:00:00',
    ]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id, 'gallery_set_id' => $set->id,
        'key' => 'galleries/g/c.jpg', 'filename' => 'c.jpg', 'removed_from_draft_at' => now(),
    ]);

    $gallery->update(['cover_asset_id' => $first->id]);

    $version = $gallery->fresh()->publish();

    expect(collect($version->assets)->pluck('key')->all())
        ->toBe(['galleries/g/b.jpg', 'galleries/g/a.jpg'])
        ->and(collect($version->assets)->pluck('set')->unique()->all())->toBe(['Highlights'])
        ->and($version->cover_key)->toBe('galleries/g/a.jpg')
        ->and($version->design['colour'])->toBe('dark');
});

it('excludes a Failed asset from the published snapshot', function () {
    $gallery = Gallery::factory()->create();
    $set = GallerySet::where('gallery_id', $gallery->id)->first();

    Asset::factory()->create([
        'gallery_id' => $gallery->id, 'gallery_set_id' => $set->id,
        'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg',
    ]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id, 'gallery_set_id' => $set->id,
        'status' => AssetStatus::Failed, 'key' => null, 'filename' => 'b.jpg', 'error' => 'corrupt file',
    ]);

    $version = $gallery->fresh()->publish();

    expect(collect($version->assets)->pluck('key')->all())->toBe(['galleries/g/a.jpg']);
});

// Insert order (c, a, b) matches neither the expected result nor filename
// order — a fallback to created_at or to Postgres heap order would pass
// this test by accident if it also happened to match, so the seed order is
// deliberately not alphabetical and not the result order either.
it('sorts a set by its own rule with null taken_at last and filename as the tiebreak', function () {
    $gallery = Gallery::factory()->create();
    $set = GallerySet::where('gallery_id', $gallery->id)->first();

    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/c.jpg', 'filename' => 'c.jpg']);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg', 'taken_at' => '2026-08-22 10:00:00']);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/b.jpg', 'filename' => 'b.jpg']);

    $version = $gallery->fresh()->publish();

    expect(collect($version->assets)->pluck('key')->all())
        ->toBe(['galleries/g/a.jpg', 'galleries/g/b.jpg', 'galleries/g/c.jpg']);
});

it('orders sets by position before ordering the pictures within each one', function () {
    $gallery = Gallery::factory()->create();
    $highlights = GallerySet::where('gallery_id', $gallery->id)->first();
    $highlights->update(['position' => 1]);
    $portraits = GallerySet::factory()->create(['gallery_id' => $gallery->id, 'name' => 'Portraits', 'position' => 0]);

    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $highlights->id, 'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg']);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $portraits->id, 'key' => 'galleries/g/b.jpg', 'filename' => 'b.jpg']);

    $version = $gallery->fresh()->publish();

    expect(collect($version->assets)->pluck('key')->all())->toBe(['galleries/g/b.jpg', 'galleries/g/a.jpg'])
        ->and(collect($version->assets)->pluck('set')->all())->toBe(['Portraits', 'Highlights']);
});
