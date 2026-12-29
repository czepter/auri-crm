<?php

use App\Catalog\Models\Package;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Task;
use App\Enums\StaffRole;
use App\Gallery\Actions\CreateProjectGallery;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

/** @return array{0: Gallery, 1: Contact} */
function albumGallery(?int $limit = 2): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create(['name' => 'TEST Kundin']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create(['album_limit' => $limit]);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    foreach (['a', 'b', 'c'] as $letter) {
        Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => "galleries/g/{$letter}.jpg", 'filename' => "{$letter}.jpg"]);
    }
    $gallery->fresh()->publish();

    return [$gallery->fresh(), $contact];
}

function pick(Gallery $gallery, string $letter): void
{
    test()->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => "galleries/g/{$letter}.jpg"]);
}

it('counts the album from the server on every view, over the limit included', function () {
    [$gallery, $contact] = albumGallery(2);
    test()->actingAs($contact, 'portal');

    expect(props("/galerien/{$gallery->public_id}")['album'])->toMatchArray(['count' => 0, 'limit' => 2, 'status' => 'draft'])
        ->and(GalleryList::count())->toBe(0);

    pick($gallery, 'a');
    pick($gallery, 'b');
    pick($gallery, 'c');

    $props = props("/galerien/{$gallery->public_id}");
    expect($props['album']['count'])->toBe(3)
        ->and(collect($props['lists'])->firstWhere('id', 'album'))->keys->toHaveCount(3)->limit->toBe(2);
});

it('shows only the count when the gallery has no package value', function () {
    [$gallery, $contact] = albumGallery(null);

    expect(test()->actingAs($contact, 'portal')->get("/galerien/{$gallery->public_id}")->viewData('page')['props']['album'])
        ->toMatchArray(['count' => 0, 'limit' => null]);
});

it('sends the album over the limit, records who and when, and gives the studio a task', function () {
    [$gallery, $contact] = albumGallery(2);
    test()->actingAs($contact, 'portal');
    pick($gallery, 'a');
    pick($gallery, 'b');
    pick($gallery, 'c');

    test()->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden")->assertRedirect();
    test()->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden")->assertStatus(409);

    $album = GalleryList::query()->where('is_album', true)->sole();
    $task = Task::query()->sole();

    expect($album->status())->toBe('sent')
        ->and($album->sent_at)->not->toBeNull()
        ->and($album->sent_by_contact_id)->toBe($contact->id)
        ->and($task->title)->toBe('Album-Auswahl gesendet: 3 Bilder')
        ->and($task->gallery_list_id)->toBe($album->id);

    // AURIC-821: once sent, the couple's album selection is locked immediately.
    test()->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => 'galleries/g/c.jpg'])->assertStatus(409);
    expect($album->fresh()->items()->count())->toBe(3);
});

it('locks the album once the studio accepts it, on the server', function () {
    [$gallery, $contact] = albumGallery(2);
    test()->actingAs($contact, 'portal');
    pick($gallery, 'a');
    test()->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden");
    $album = GalleryList::query()->where('is_album', true)->sole();

    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin, 'name' => 'TEST Studio']);
    test()->actingAs($staff, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/uebernehmen")
        ->assertRedirect();

    $album->refresh();
    expect($album->status())->toBe('accepted')
        ->and($album->accepted_by_user_id)->toBe($staff->id)
        ->and(Task::query()->sole()->completed_at)->not->toBeNull();

    $row = collect(props("/galerien/{$gallery->public_id}/aktivitaet")['lists'])->firstWhere('id', $album->public_id);
    expect($row)->toMatchArray(['status' => 'accepted', 'sentBy' => 'TEST Kundin', 'acceptedBy' => 'TEST Studio', 'albumCount' => 1]);

    useSurface(Surface::PORTAL);
    test()->actingAs($contact, 'portal');
    test()->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => 'galleries/g/b.jpg'])->assertStatus(409);
    test()->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => 'galleries/g/a.jpg'])->assertStatus(409);
    test()->delete("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}")->assertNotFound();

    expect($album->items()->pluck('asset_key')->all())->toBe(['galleries/g/a.jpg']);
});

it('copies the album limit from the booked package without keeping a link', function () {
    $package = Package::factory()->create(['album_limit' => 60]);
    $case = ClientCase::factory()->create();
    Lead::factory()->create(['case_id' => $case->id, 'package_id' => $package->id]);

    $gallery = app(CreateProjectGallery::class)($case, null, null);
    $package->update(['album_limit' => 80]);

    expect($gallery->fresh()->album_limit)->toBe(60);
});
