<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Actions\NotifyStudioOfEngagement;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

/** @return array{0: Gallery, 1: Contact} */
function clientGallery(): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'Verlobungsshooting']);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg']);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/b.jpg', 'filename' => 'b.jpg']);
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/c.jpg', 'filename' => 'c.jpg']);
    $gallery->fresh()->publish();

    return [$gallery->fresh(), $contact];
}

// One screen, two audiences: the couple's own half rides under the pictures
// rather than on a second page.
it('gives the client their own half of the gallery screen', function () {
    [$gallery, $contact] = clientGallery();

    $props = test()->actingAs($contact, 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['assets'])->toHaveCount(3)
        ->and($props['gates']['viewPassword'])->toBeNull()
        ->and($props['guests'])->not->toBeNull()
        ->and($props['project'])->toBe(['id' => $gallery->case->public_id, 'name' => $gallery->case->name])
        ->and($props['portalNav'])->not->toBeNull();
});

it('sends a guest the pictures and none of the couple\'s half', function () {
    [$gallery] = clientGallery();

    $props = props("/galerien/{$gallery->public_id}");

    expect($props['assets'])->toHaveCount(3)
        ->and($props['lists'])->toBeNull()
        ->and($props['gates'])->toBeNull()
        ->and($props['guests'])->toBeNull()
        ->and($props['project'])->toBeNull();
});

// Signed in to your own portal is not the same as being the client of THIS
// gallery — somebody following a forwarded link is a guest on it.
it('refuses the couple\'s own actions to somebody on another booking', function () {
    [$gallery] = clientGallery();

    test()->actingAs(Contact::factory()->create(), 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen", ['name' => 'Album'])
        ->assertNotFound();
});

// Named lists belong to the signed-in client, not to a localStorage string.
it('makes, renames and deletes a named list', function () {
    [$gallery, $contact] = clientGallery();
    $base = "/galerien/{$gallery->public_id}/eure-auswahl";

    test()->actingAs($contact, 'portal')->post("{$base}/listen", ['name' => 'Für die Eltern']);

    $list = GalleryList::query()->whereNotNull('name')->sole();
    expect($list->name)->toBe('Für die Eltern');

    test()->patch("{$base}/listen/{$list->public_id}", ['name' => 'Album']);
    expect($list->fresh()->name)->toBe('Album');

    test()->delete("{$base}/listen/{$list->public_id}");
    expect(GalleryList::query()->whereNotNull('name')->count())->toBe(0);
});

// The heart is a list without a name, made on first use rather than at sign-in.
it('puts a picture on the unnamed list and takes it off again', function () {
    [$gallery, $contact] = clientGallery();
    $base = "/galerien/{$gallery->public_id}/eure-auswahl";

    test()->actingAs($contact, 'portal')->post("{$base}/listen/herz/bild", ['key' => 'galleries/g/a.jpg']);

    $heart = GalleryList::query()->whereNull('name')->sole();
    expect($heart->items)->toHaveCount(1);

    test()->post("{$base}/listen/herz/bild", ['key' => 'galleries/g/a.jpg']);
    expect($heart->fresh()->items)->toHaveCount(0);
});

it('refuses to delete the heart, which is a control rather than a list', function () {
    [$gallery, $contact] = clientGallery();
    $base = "/galerien/{$gallery->public_id}/eure-auswahl";

    test()->actingAs($contact, 'portal')->post("{$base}/listen/herz/bild", ['key' => 'galleries/g/a.jpg']);

    $heart = GalleryList::query()->whereNull('name')->sole();

    test()->delete("{$base}/listen/{$heart->public_id}")->assertNotFound();
});

it('refuses a key the published version does not have', function () {
    [$gallery, $contact] = clientGallery();

    test()->actingAs($contact, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/x.jpg'])
        ->assertNotFound();
});

// A list attached to a version would be orphaned by the next publish(); this
// is the whole reason it hangs off the gallery.
it('keeps a list across a re-publish', function () {
    [$gallery, $contact] = clientGallery();

    test()->actingAs($contact, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/a.jpg']);

    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/d.jpg', 'filename' => 'd.jpg']);
    $gallery->fresh()->publish();

    $props = test()->get("/galerien/{$gallery->public_id}")->assertOk()->viewData('page')['props'];

    expect($props['lists'][0]['keys'])->toBe(['galleries/g/a.jpg']);
});

it('leaves out a key the newest version dropped, without breaking the list', function () {
    [$gallery, $contact] = clientGallery();
    $base = "/galerien/{$gallery->public_id}/eure-auswahl";

    test()->actingAs($contact, 'portal')->post("{$base}/listen/herz/bild", ['key' => 'galleries/g/a.jpg']);
    test()->post("{$base}/listen/herz/bild", ['key' => 'galleries/g/b.jpg']);

    Asset::where('gallery_id', $gallery->id)->where('key', 'galleries/g/a.jpg')->first()->update(['removed_from_draft_at' => now()]);
    $gallery->fresh()->publish();

    $props = test()->get("/galerien/{$gallery->public_id}")->assertOk()->viewData('page')['props'];

    expect($props['lists'][0]['keys'])->toBe(['galleries/g/b.jpg']);
});

// AURIC-60: the studio alone sets the gates. The portal shows them.
it('shows the client both gate values, or null when unset', function () {
    [$gallery, $contact] = clientGallery();
    $gallery->rotateViewPassword('testwert-ansicht');

    $gates = test()->actingAs($contact, 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props']['gates'];

    expect($gates['viewPassword'])->toBe('testwert-ansicht')
        ->and($gates['downloadPin'])->toBeNull();
});

it('has no portal route that changes a gate', function (string $gate) {
    [$gallery, $contact] = clientGallery();
    $gallery->rotateViewPassword('testwert-ansicht');
    $gallery->rotateDownloadPin('testwert-code');
    $before = $gallery->fresh();

    foreach (['neu', null] as $secret) {
        test()->actingAs($contact, 'portal')
            ->post("/galerien/{$gallery->public_id}/eure-auswahl/tore/{$gate}", ['secret' => $secret])
            ->assertMethodNotAllowed();
    }

    $after = $gallery->fresh();

    expect($after->view_password)->toBe('testwert-ansicht')
        ->and($after->download_pin)->toBe('testwert-code')
        ->and($after->view_password_version)->toBe($before->view_password_version)
        ->and($after->download_pin_version)->toBe($before->download_pin_version);
})->with(['ansicht', 'download', 'email']);

it('refuses a gate change made while a contact is signed in', function (string $guard, string $method) {
    [$gallery, $contact] = clientGallery();
    $gallery->rotateViewPassword('testwert-ansicht');
    $gallery->rotateDownloadPin('testwert-code');

    test()->actingAs($contact, $guard);

    expect(fn () => $gallery->fresh()->{$method}($method === 'rotateEmailVerification' ? true : 'neu'))
        ->toThrow(HttpException::class);

    expect($gallery->fresh())
        ->view_password->toBe('testwert-ansicht')
        ->download_pin->toBe('testwert-code')
        ->requires_verified_email->toBeFalse();
})->with(['portal', 'api'])->with(['rotateViewPassword', 'rotateDownloadPin', 'rotateEmailVerification']);

// Nothing counted a visit before; DownloadEvent only ever counted downloads.
it('counts a visit once per visitor session', function () {
    [$gallery] = clientGallery();

    test()->get("/galerien/{$gallery->public_id}")->assertOk();
    test()->get("/galerien/{$gallery->public_id}")->assertOk();

    expect($gallery->fresh()->view_count)->toBe(1);
});

// The studio's counts, activity and notification read AssetFavorite; the
// client's heart is a list item, so it has to leave a mark there too.
it('leaves the heart as a favorite the studio can count, and takes it back', function () {
    [$gallery, $contact] = clientGallery();
    $base = "/galerien/{$gallery->public_id}/eure-auswahl";

    test()->actingAs($contact, 'portal')->post("{$base}/listen/herz/bild", ['key' => 'galleries/g/a.jpg']);

    $mark = AssetFavorite::query()->sole();
    expect($mark->contact_id)->toBe($contact->id)
        ->and($mark->gallery_version_id)->toBe($gallery->currentVersion->id);

    test()->post("{$base}/listen/herz/bild", ['key' => 'galleries/g/a.jpg']);
    expect(AssetFavorite::query()->count())->toBe(0);
});

it('keeps a named list out of the favorites', function () {
    [$gallery, $contact] = clientGallery();
    $base = "/galerien/{$gallery->public_id}/eure-auswahl";
    $list = GalleryList::create(['gallery_id' => $gallery->id, 'contact_id' => $contact->id, 'name' => 'Album']);

    test()->actingAs($contact, 'portal')->post("{$base}/listen/{$list->public_id}/bild", ['key' => 'galleries/g/a.jpg']);

    expect(AssetFavorite::query()->count())->toBe(0);
});

it('offers no download and no pictures for a published gallery that holds none', function () {
    $empty = Gallery::factory()->create();
    $empty->publish();
    [$full] = clientGallery();

    $props = props("/galerien/{$empty->public_id}");
    expect($props['assets'])->toBe([])
        ->and($props['offers']['downloads'])->toBeFalse()
        ->and(props("/galerien/{$full->public_id}")['offers']['downloads'])->toBeTrue();
});

// AURIC-443: a retry of a lost answer must not flip what the first attempt saved.
it('sets and clears a heart to the state asked for, once each, and tells the studio once', function () {
    [$gallery, $contact] = clientGallery();
    $notify = $this->mock(NotifyStudioOfEngagement::class);
    $notify->shouldReceive('__invoke')->once();
    $put = fn (bool $on) => test()->actingAs($contact, 'portal')
        ->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/a.jpg', 'on' => $on])
        ->assertOk()->assertJson(['on' => $on]);
    $state = fn () => [GalleryListItem::query()->where('asset_key', 'galleries/g/a.jpg')->count(), AssetFavorite::query()->where('asset_key', 'galleries/g/a.jpg')->count()];

    $put(true);
    expect($state())->toBe([1, 1]);
    $put(true);
    expect($state())->toBe([1, 1]);
    $put(false);
    expect($state())->toBe([0, 0]);
    $put(false);
    expect($state())->toBe([0, 0]);
});

it('adds a picture to a named list once however often it is asked', function () {
    [$gallery, $contact] = clientGallery();
    test()->actingAs($contact, 'portal')->post("/galerien/{$gallery->public_id}/eure-auswahl/listen", ['name' => 'Eltern']);
    $list = GalleryList::query()->whereNotNull('name')->sole();

    foreach ([1, 2] as $attempt) {
        test()->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$list->public_id}/bild", ['key' => 'galleries/g/b.jpg', 'on' => true])->assertOk();
    }

    expect($list->items()->pluck('asset_key')->all())->toBe(['galleries/g/b.jpg'])
        ->and(AssetFavorite::query()->count())->toBe(0);
});

it('keeps toggling without a state, the heart mark following the list', function () {
    [$gallery, $contact] = clientGallery();
    $path = "/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild";

    test()->actingAs($contact, 'portal')->post($path, ['key' => 'galleries/g/a.jpg'])->assertRedirect();
    expect(AssetFavorite::query()->count())->toBe(1);
    test()->post($path, ['key' => 'galleries/g/a.jpg'])->assertRedirect();
    expect(GalleryListItem::query()->count())->toBe(0)
        ->and(AssetFavorite::query()->count())->toBe(0);
});
