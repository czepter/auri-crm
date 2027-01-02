<?php

use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::API));

function publishedVersionWithAssets(array $keys = ['galleries/g1/a.jpg', 'galleries/g1/b.jpg'])
{
    $gallery = Gallery::factory()->create();
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    foreach ($keys as $key) {
        Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => $key, 'filename' => basename($key), 'width' => 200, 'height' => 100]);
    }

    return $gallery->fresh()->publish();
}

it('is idempotent: toggling twice leaves no favorite behind and no duplicate rows', function () {
    $version = publishedVersionWithAssets();
    [$me, $pass] = confirmedGuest($version->gallery);
    $path = "/api/gallery-versions/{$version->public_id}/favorites/galleries/g1/a.jpg";

    $this->postJson($path, ['guest_pass' => $pass])->assertOk()->assertJson(['favorited' => true]);
    $this->postJson($path, ['guest_pass' => $pass])->assertOk()->assertJson(['favorited' => false]);

    expect(AssetFavorite::where('guest_identifier', $me->identifier)->count())->toBe(0);
});

it('scopes favorites per guest: one guest\'s mark is invisible to another', function () {
    $version = publishedVersionWithAssets();
    [$me, $pass] = confirmedGuest($version->gallery);
    $path = "/api/gallery-versions/{$version->public_id}/favorites/galleries/g1/a.jpg";

    $this->postJson($path, ['guest_pass' => $pass])->assertOk();

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id=guest-2")
        ->assertOk()
        ->assertJson(['favorited' => []]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_pass={$pass}")
        ->assertOk()
        ->assertJson(['favorited' => ['galleries/g1/a.jpg']]);
});

it('404s a key that is not in this version\'s own assets', function () {
    $version = publishedVersionWithAssets();
    [$me, $pass] = confirmedGuest($version->gallery);

    $this->postJson(
        "/api/gallery-versions/{$version->public_id}/favorites/galleries/g1/not-listed.jpg",
        ['guest_pass' => $pass],
    )->assertNotFound();
});

// Gate AN: ohne bestätigte Adresse kein Herz (403). Gate AUS: anonyme guest_id reicht,
// fehlende Kennung -> 422, gefälschter Pass -> 403.
it('refuses a toggle from someone who has not confirmed an address when the email gate is on, and allows guest_id when off', function () {
    $gated = publishedVersionWithAssets();
    $gated->gallery->rotateEmailVerification(true);

    $this->postJson("/api/gallery-versions/{$gated->public_id}/favorites/galleries/g1/a.jpg", ['guest_id' => 'anon-1'])
        ->assertForbidden();

    $open = publishedVersionWithAssets();

    $this->postJson("/api/gallery-versions/{$open->public_id}/favorites/galleries/g1/a.jpg", [])
        ->assertUnprocessable();

    $this->postJson(
        "/api/gallery-versions/{$open->public_id}/favorites/galleries/g1/a.jpg",
        ['guest_pass' => 'erfunden.erfunden.99999999999.erfunden'],
    )->assertForbidden();

    $this->postJson(
        "/api/gallery-versions/{$open->public_id}/favorites/galleries/g1/a.jpg",
        ['guest_id' => 'anon-1'],
    )->assertOk()->assertJson(['favorited' => true]);
});

it('returns an empty list for a pass-less read rather than every guest\'s favorites', function () {
    $version = publishedVersionWithAssets();

    AssetFavorite::factory()->for($version, 'galleryVersion')->create([
        'asset_key' => 'galleries/g1/a.jpg',
        'guest_identifier' => 'someone-else',
    ]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites")
        ->assertOk()
        ->assertJson(['favorited' => []]);
});

it('sets rather than flips when the wanted state is given', function () {
    $version = publishedVersionWithAssets();
    [$me, $pass] = confirmedGuest($version->gallery);
    $path = "/api/gallery-versions/{$version->public_id}/favorites/galleries/g1/a.jpg";

    $this->postJson($path, ['guest_pass' => $pass, 'favorited' => true])->assertOk()->assertJson(['favorited' => true]);
    $this->postJson($path, ['guest_pass' => $pass, 'favorited' => true])->assertOk()->assertJson(['favorited' => true]);

    expect(AssetFavorite::where('guest_identifier', $me->identifier)->count())->toBe(1);

    $this->postJson($path, ['guest_pass' => $pass, 'favorited' => false])->assertOk()->assertJson(['favorited' => false]);
    $this->postJson($path, ['guest_pass' => $pass, 'favorited' => false])->assertOk()->assertJson(['favorited' => false]);

    expect(AssetFavorite::where('guest_identifier', $me->identifier)->count())->toBe(0);
});
