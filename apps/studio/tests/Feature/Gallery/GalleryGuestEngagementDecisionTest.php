<?php

use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GallerySet;
use App\Gallery\Notifications\GalleryEmailVerificationLink;
use App\Gallery\Notifications\GalleryGuestCode;
use App\Gallery\Support\GalleryAccessSession;
use App\Gallery\Support\GalleryActivity;
use App\Media\Models\Asset;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function poGateGallery(bool $requiresVerifiedEmail, array $overrides = []): Gallery
{
    $gallery = Gallery::factory()->create([
        'requires_verified_email' => $requiresVerifiedEmail,
        ...$overrides,
    ]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'galleries/gate/a.jpg',
        'filename' => 'a.jpg',
        'width' => 200,
        'height' => 100,
    ]);
    $gallery->fresh()->publish();

    return $gallery->fresh();
}

function captureGuestCode(): string
{
    $captured = null;

    Notification::assertSentOnDemand(GalleryGuestCode::class, function ($notification) use (&$captured) {
        $captured = (new ReflectionProperty($notification, 'code'))->getValue($notification);

        return true;
    });

    return (string) $captured;
}

// (a) Gate AN: kein neues Ansichts-Gate; Merken ohne Bestätigung abgelehnt, mit Bestätigung ohne Name erlaubt.
it('(a) gate on: keeps view open, refuses unconfirmed favorites, allows confirmed favorites without name', function () {
    Notification::fake();
    $gallery = poGateGallery(true, [
        'permissions' => ['guest' => ['favorites' => true, 'comments' => true]],
    ]);
    $version = $gallery->currentVersion;

    // Kein neues Ansichts-Gate
    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$gallery->public_id}")->assertOk();

    // Merken ohne Bestätigung wird abgelehnt (403)
    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/galleries/gate/a.jpg", [
        'guest_id' => 'anon-browser-1',
    ])->assertForbidden();
    expect(AssetFavorite::count())->toBe(0);

    // E-Mail-Bestätigung OHNE Namensangabe
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => 'gast@example.test',
    ])->assertOk()->assertJson(['sent' => true]);

    $confirm = $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'email' => 'gast@example.test',
        'code' => captureGuestCode(),
    ])->assertOk()->assertJson(['confirmed' => true, 'name' => null]);

    $pass = $confirm->json('pass');
    expect(GalleryGuest::sole()->name)->toBeNull();

    // Merken mit Bestätigung ohne Name erlaubt
    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/galleries/gate/a.jpg", [
        'guest_pass' => $pass,
    ])->assertOk()->assertJson(['favorited' => true]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_pass={$pass}")
        ->assertOk()
        ->assertJson(['favorited' => ['galleries/gate/a.jpg']]);

    // Portal: Ansichts-Route offen, Download fragt E-Mail, Merken ohne Bestätigung abgelehnt, mit Bestätigung erlaubt
    useSurface(Surface::PORTAL);
    $this->get("/galerien/{$gallery->public_id}")->assertOk();
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => 'galleries/gate/a.jpg'])->assertForbidden();

    $this->get("/galerien/{$gallery->public_id}/download")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('step', 'email'));
    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'portal@example.test'])->assertRedirect();
    Notification::assertSentOnDemand(GalleryEmailVerificationLink::class);

    app(GalleryAccessSession::class)->grant($gallery, GalleryAccessSession::EMAIL, $gallery->email_verification_version, ['email' => 'portal@example.test']);
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => 'galleries/gate/a.jpg'])
        ->assertOk()
        ->assertJson(['favorited' => true]);
});

// (b) Gate AUS: Merken ohne Name und E-Mail erlaubt; Download-E-Mail ohne Code-Zwang.
it('(b) gate off: allows favorites without name or email on API and portal, keeps forged pass 403', function () {
    Notification::fake();
    $gallery = poGateGallery(false, [
        'permissions' => ['guest' => ['favorites' => true, 'comments' => true]],
    ]);
    $version = $gallery->currentVersion;

    useSurface(Surface::API);
    $path = "/api/gallery-versions/{$version->public_id}/favorites/galleries/gate/a.jpg";

    $this->postJson($path, ['guest_id' => 'anon-browser-1'])
        ->assertOk()
        ->assertJson(['favorited' => true]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id=anon-browser-1")
        ->assertOk()
        ->assertJson(['favorited' => ['galleries/gate/a.jpg']]);

    $this->postJson($path, ['guest_pass' => 'forged.pass.9999999999.sig'])->assertForbidden();

    useSurface(Surface::PORTAL);
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => 'galleries/gate/a.jpg'])
        ->assertOk()
        ->assertJson(['favorited' => true]);

    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'gast@example.test'])->assertRedirect();
    Notification::assertNothingSent();
    $this->get("/galerien/{$gallery->public_id}/download")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('step', 'ready'));
});

// (c) Kommentare verlangen weiterhin den Namen (bei Gate an zusätzlich E-Mail-Bestätigung, bei Gate aus nur Name).
it('(c) comments require a name when gate is on (plus email confirmation) and when gate is off', function () {
    Notification::fake();

    // --- Gate AN ---
    $gated = poGateGallery(true, [
        'permissions' => ['guest' => ['favorites' => true, 'comments' => true]],
    ]);
    $gatedVersion = $gated->currentVersion;

    useSurface(Surface::API);
    // Ohne Bestätigung -> 403
    $this->postJson("/api/gallery-versions/{$gatedVersion->public_id}/comments", [
        'guest_id' => 'anon-1',
        'name' => 'Tante Erna',
        'asset_key' => 'galleries/gate/a.jpg',
        'body' => 'Hallo',
    ])->assertForbidden();

    // Bestätigt ohne Namen -> Kommentar ohne Namen wird abgelehnt (422), mit Namen erlaubt (201)
    $this->postJson("/api/galleries/{$gated->public_id}/guest", ['email' => 'erna@example.test'])->assertOk();
    $pass = $this->postJson("/api/galleries/{$gated->public_id}/guest/bestaetigung", [
        'email' => 'erna@example.test',
        'code' => captureGuestCode(),
    ])->assertOk()->json('pass');

    $this->postJson("/api/gallery-versions/{$gatedVersion->public_id}/comments", [
        'guest_pass' => $pass,
        'asset_key' => 'galleries/gate/a.jpg',
        'body' => 'Ohne Name',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->postJson("/api/gallery-versions/{$gatedVersion->public_id}/comments", [
        'guest_pass' => $pass,
        'name' => 'Tante Erna',
        'asset_key' => 'galleries/gate/a.jpg',
        'body' => 'Mit Name',
    ])->assertCreated()->assertJsonPath('comment.author', 'Tante Erna');

    // --- Gate AUS ---
    $open = poGateGallery(false, [
        'permissions' => ['guest' => ['favorites' => true, 'comments' => true]],
    ]);
    $openVersion = $open->currentVersion;

    // Ohne Name -> 422
    $this->postJson("/api/gallery-versions/{$openVersion->public_id}/comments", [
        'guest_id' => 'anon-open-1',
        'asset_key' => 'galleries/gate/a.jpg',
        'body' => 'Ohne Name',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    // Mit Name ohne E-Mail -> 201 und sichtbar in Studio-Aktivität
    $this->postJson("/api/gallery-versions/{$openVersion->public_id}/comments", [
        'guest_id' => 'anon-open-1',
        'name' => 'Onkel Bernd',
        'asset_key' => 'galleries/gate/a.jpg',
        'body' => 'Tolles Licht',
    ])->assertCreated()->assertJsonPath('comment.author', 'Onkel Bernd')->assertJsonPath('comment.own', true);

    $activity = app(GalleryActivity::class)($open, $openVersion);
    $commentEvent = collect($activity['events'])->firstWhere('type', 'comment');
    expect($commentEvent['who'])->toBe('Onkel Bernd');

    // Portal: Gast-Kommentar verlangt Name (422 ohne, 201 mit Name)
    useSurface(Surface::PORTAL);
    $this->postJson("/galerien/{$open->public_id}/kommentar", [
        'key' => 'galleries/gate/a.jpg',
        'body' => 'Ohne Name',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->postJson("/galerien/{$open->public_id}/kommentar", [
        'key' => 'galleries/gate/a.jpg',
        'name' => 'Oma Hilde',
        'body' => 'Sehr schön',
    ])->assertCreated()->assertJsonPath('comment.author', 'Oma Hilde');

    expect(AssetComment::query()->where('author_name', 'Oma Hilde')->exists())->toBeTrue();
});

it('F-07: rolls back 2026_12_28_230000_update_gallery_guest_engagement_columns cleanly when gallery_guests.name is NULL', function () {
    $gallery = poGateGallery(true);
    $guest = GalleryGuest::create([
        'gallery_id' => $gallery->id,
        'email' => 'ohne-name@example.test',
        'name' => null,
        'identifier' => 'f07-guest-1',
        'confirmed_at' => now(),
    ]);

    $migration = require database_path('migrations/2026_12_28_230000_update_gallery_guest_engagement_columns.php');
    $migration->down();
    $migration->up();

    expect($guest->fresh()->name)->toBe('');
});
