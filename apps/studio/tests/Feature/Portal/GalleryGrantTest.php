<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Portal\Models\ClientAccess;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

/** @return array{0: Gallery, 1: Contact, 2: string} */
function grantGallery(): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => GallerySet::where('gallery_id', $gallery->id)->first()->id,
        'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg',
    ]);
    $gallery->fresh()->publish();

    $token = bin2hex(random_bytes(32));
    ClientAccess::create([
        'contact_id' => $contact->id,
        'gallery_id' => $gallery->id,
        'token_hash' => ClientAccess::hash($token),
        'expires_at' => now()->addDays(7),
    ]);

    return [$gallery->fresh(), $contact, $token];
}

it('lets the link in to its gallery as the client, without a portal session', function () {
    [$gallery, , $token] = grantGallery();

    $this->get("/zugang/{$token}?ziel=%2F")->assertRedirect("/galerien/{$gallery->public_id}");
    $this->assertGuest('portal');

    $props = $this->get("/galerien/{$gallery->public_id}")->assertOk()->viewData('page')['props'];

    expect($props['project']['id'])->toBe($gallery->case->public_id)
        ->and($props['guests'])->not->toBeNull();
});

it('keeps the rest of the portal closed to it', function () {
    [$gallery, , $token] = grantGallery();
    $this->get("/zugang/{$token}");

    $this->get('/')->assertRedirect('/anmelden');
    $this->get("/projekte/{$gallery->case->public_id}/zahlungen")->assertRedirect();
    $this->get('/anmelden')->assertOk();
});

it('lets the grant heart a picture and keep a list', function () {
    [$gallery, $contact, $token] = grantGallery();
    $this->get("/zugang/{$token}");

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/a.jpg'])->assertRedirect();
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen", ['name' => 'Album'])->assertRedirect();

    expect(GalleryList::query()->where('contact_id', $contact->id)->count())->toBe(2);
});

it('is no client of another gallery', function () {
    [$gallery, , $token] = grantGallery();
    $this->get("/zugang/{$token}");

    $other = Gallery::factory()->for(ClientCase::factory()->create(['portal_visible' => true]), 'case')->create();

    $this->post("/galerien/{$other->public_id}/eure-auswahl/listen", ['name' => 'Album'])->assertNotFound();
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen", ['name' => 'Album'])->assertRedirect();
});

it('drops the grant once access is revoked or all sessions are ended', function (string $column) {
    [$gallery, $contact, $token] = grantGallery();
    $this->get("/zugang/{$token}");

    $this->travel(1)->minute();
    $contact->forceFill([$column => now()])->save();

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen", ['name' => 'Album'])->assertNotFound();
})->with(['portal_access_revoked_at', 'sessions_valid_from']);

it('only redirects a browser already signed in as that contact', function () {
    [$gallery, $contact, $token] = grantGallery();

    $this->actingAs($contact, 'portal')->get("/zugang/{$token}")->assertRedirect("/galerien/{$gallery->public_id}");

    expect(session()->has("gallery_client.{$gallery->public_id}"))->toBeFalse();
});

it('sends a spent gallery link to the renewal like any other', function () {
    [, , $token] = grantGallery();
    $this->get("/zugang/{$token}");

    $this->get("/zugang/{$token}")->assertRedirect('/anmelden');
});
