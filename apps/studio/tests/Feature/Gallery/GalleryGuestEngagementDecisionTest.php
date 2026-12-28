<?php

use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Support\GalleryActivity;
use App\Media\Models\Asset;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function uxDecisionGallery(array $attributes = []): Gallery
{
    $gallery = Gallery::factory()->create($attributes);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'galleries/ux/a.jpg',
        'filename' => 'a.jpg',
        'width' => 200,
        'height' => 100,
    ]);
    $gallery->fresh()->publish();

    return $gallery->fresh();
}

it('enforces email verification only at download, never before opening the gallery', function () {
    $gallery = uxDecisionGallery(['requires_verified_email' => true]);

    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$gallery->public_id}")->assertOk();

    useSurface(Surface::PORTAL);
    $this->get("/galerien/{$gallery->public_id}")->assertOk();
    $this->get("/galerien/{$gallery->public_id}/download")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('step', 'email'));
});

it('lets a guest favorite and read favorites via API with guest_id only, without email or name', function () {
    useSurface(Surface::API);

    $gallery = uxDecisionGallery(['requires_verified_email' => true]);
    $version = $gallery->currentVersion;
    $path = "/api/gallery-versions/{$version->public_id}/favorites/galleries/ux/a.jpg";

    $this->postJson($path, ['guest_id' => 'anon-browser-1'])
        ->assertOk()
        ->assertJson(['favorited' => true]);

    expect(AssetFavorite::where('guest_identifier', 'anon-browser-1')->count())->toBe(1);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id=anon-browser-1")
        ->assertOk()
        ->assertJson(['favorited' => ['galleries/ux/a.jpg']]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id=anon-browser-2")
        ->assertOk()
        ->assertJson(['favorited' => []]);

    // Missing both guest_pass and guest_id is rejected; forged pass stays 403
    $this->postJson($path, [])->assertUnprocessable();
    $this->postJson($path, ['guest_pass' => 'forged.pass.9999999999.sig'])->assertForbidden();
});

it('lets a guest comment via API with a name and guest_id only, without email verification, and rejects nameless comments', function () {
    useSurface(Surface::API);

    $gallery = uxDecisionGallery([
        'requires_verified_email' => true,
        'permissions' => ['guest' => ['comments' => true]],
    ]);
    $version = $gallery->currentVersion;

    // Without name -> 422
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_id' => 'anon-browser-1',
        'asset_key' => 'galleries/ux/a.jpg',
        'body' => 'Tolles Bild',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    // With name + guest_id -> 201, no email required
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_id' => 'anon-browser-1',
        'name' => 'Tante Erna',
        'asset_key' => 'galleries/ux/a.jpg',
        'body' => 'Tolles Bild',
    ])
        ->assertCreated()
        ->assertJsonPath('comment.author', 'Tante Erna')
        ->assertJsonPath('comment.own', true);

    $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key=galleries/ux/a.jpg&guest_id=anon-browser-1")
        ->assertOk()
        ->assertJsonPath('comments.0.author', 'Tante Erna')
        ->assertJsonPath('comments.0.own', true);

    $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key=galleries/ux/a.jpg&guest_id=other-browser")
        ->assertOk()
        ->assertJsonPath('comments.0.author', 'Tante Erna')
        ->assertJsonPath('comments.0.own', false);

    // Studio activity shows the commenter's name too
    $activity = app(GalleryActivity::class)($gallery, $version);
    $commentEvent = collect($activity['events'])->firstWhere('type', 'comment');
    expect($commentEvent['who'])->toBe('Tante Erna');
});

it('requires a name for unauthenticated portal guest comments and stores it without email', function () {
    useSurface(Surface::PORTAL);

    $gallery = uxDecisionGallery([
        'requires_verified_email' => true,
        'permissions' => ['guest' => ['comments' => true]],
    ]);

    // Favorite works with neither email nor name
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => 'galleries/ux/a.jpg'])
        ->assertOk()
        ->assertJson(['favorited' => true]);

    // Guest comment without name is rejected
    $this->postJson("/galerien/{$gallery->public_id}/kommentar", [
        'key' => 'galleries/ux/a.jpg',
        'body' => 'Wunderschön',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    // Guest comment with name succeeds
    $this->postJson("/galerien/{$gallery->public_id}/kommentar", [
        'key' => 'galleries/ux/a.jpg',
        'name' => 'Onkel Bernd',
        'body' => 'Wunderschön',
    ])
        ->assertCreated()
        ->assertJsonPath('comment.author', 'Onkel Bernd');

    expect(AssetComment::sole()->author_name)->toBe('Onkel Bernd');
});
