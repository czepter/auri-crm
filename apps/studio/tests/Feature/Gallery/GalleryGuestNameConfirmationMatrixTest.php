<?php

use App\Gallery\Actions\ConfirmGalleryGuest;
use App\Gallery\Actions\ConsumeGalleryEmailVerification;
use App\Gallery\Actions\StartZipBuild;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GallerySet;
use App\Gallery\Notifications\GalleryEmailVerificationLink;
use App\Gallery\Notifications\GalleryGuestCode;
use App\Media\Enums\ZipBuildSize;
use App\Media\Models\Asset;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

function makeMatrixGallery(bool $gateOn): Gallery
{
    $gallery = Gallery::factory()->create([
        'requires_verified_email' => $gateOn,
        'permissions' => [
            'client' => ['favorites' => true, 'comments' => true, 'hide' => true, 'share' => true],
            'guest' => ['favorites' => true, 'comments' => true, 'hide' => false, 'share' => true],
        ],
    ]);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'galleries/matrix/a.jpg',
        'filename' => 'a.jpg',
        'width' => 200,
        'height' => 100,
    ]);
    $gallery->fresh()->publish();

    return $gallery->fresh();
}

function captureGuestCodeAndToken(string $email): array
{
    $code = null;
    $token = null;

    Notification::assertSentOnDemand(GalleryGuestCode::class, function (GalleryGuestCode $notification, array $channels, object $notifiable) use ($email, &$code, &$token) {
        if (($notifiable->routes['mail'] ?? null) !== $email) {
            return false;
        }
        $code = (new ReflectionProperty($notification, 'code'))->getValue($notification);
        $url = (string) (new ReflectionProperty($notification, 'confirmUrl'))->getValue($notification);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $token = $query['bestaetigung'] ?? null;

        return true;
    });

    return ['code' => (string) $code, 'token' => (string) $token];
}

function capturePortalEmailToken(string $email): string
{
    $token = null;

    Notification::assertSentOnDemand(GalleryEmailVerificationLink::class, function (GalleryEmailVerificationLink $notification, array $channels, object $notifiable) use ($email, &$token) {
        if (($notifiable->routes['mail'] ?? null) !== $email) {
            return false;
        }
        $url = (string) (new ReflectionProperty($notification, 'url'))->getValue($notification);
        $token = basename((string) parse_url($url, PHP_URL_PATH));

        return true;
    });

    return (string) $token;
}

// 1. API POST /guest (Gate an & Gate aus) — neuer Gast: Name darf NICHT vor Bestätigung gespeichert werden
it('does not store GalleryGuest name before code or link confirmation on API across gate states', function (bool $gateOn) {
    useSurface(Surface::API);
    Notification::fake();
    $gallery = makeMatrixGallery($gateOn);
    $email = "neu-{$gateOn}@example.test";
    RateLimiter::clear("gallery-guest:{$gallery->public_id}:{$email}");

    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Angreifer Name',
    ])->assertOk()->assertJson(['sent' => true]);

    $guest = GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->first();
    expect($guest?->name)->toBeNull()
        ->and($guest?->confirmed_at)->toBeNull();
})->with([
    'gate on' => [true],
    'gate off' => [false],
]);

// 2. Pre-Squatting: Angreifer fordert Code mit fremdem Namen an; echter Inhaber bestätigt ohne Name via API (Code & Link)
it('prevents pre-squatting when owner later confirms via API code without name', function (bool $gateOn) {
    useSurface(Surface::API);
    Notification::fake();
    $gallery = makeMatrixGallery($gateOn);
    $email = 'anna@example.test';
    RateLimiter::clear("gallery-guest:{$gallery->public_id}:{$email}");

    // Angreifer schickt Code-Anfrage mit gefälschtem Namen
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Falscher Name',
    ])->assertOk();

    // Echte Inhaberin fordert eigenen Code ohne Namen an (Astro-Merken-Pfad)
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
    ])->assertOk();

    $latest = captureGuestCodeAndToken($email);

    $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'email' => $email,
        'code' => $latest['code'],
    ])->assertOk()->assertJson([
        'confirmed' => true,
        'name' => null,
        'email' => $email,
    ]);

    $guest = GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->sole();
    expect($guest->confirmed_at)->not->toBeNull()
        ->and($guest->name)->toBeNull();
})->with([
    'gate on' => [true],
    'gate off' => [false],
]);

// 3. Pre-Squatting: Echter Inhaber bestätigt über Portal (/gast/email) — fremder Name darf nie übernommen werden
it('prevents pre-squatting when owner confirms via portal guest email link', function () {
    Notification::fake();
    $gallery = makeMatrixGallery(true);
    $email = 'portal-anna@example.test';
    RateLimiter::clear("gallery-guest:{$gallery->public_id}:{$email}");

    useSurface(Surface::API);
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Angreifer',
    ])->assertOk();

    useSurface(Surface::PORTAL);
    $this->postJson("/galerien/{$gallery->public_id}/gast/email", [
        'email' => $email,
    ])->assertOk();

    $token = capturePortalEmailToken($email);
    $this->get("/galerien/{$gallery->public_id}/gast/email/{$token}")->assertRedirect("/galerien/{$gallery->public_id}");

    $guest = GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->sole();
    expect($guest->confirmed_at)->not->toBeNull()
        ->and($guest->name)->toBeNull();
});

// 4. Pre-Squatting: Echter Inhaber bestätigt über Portal Download-E-Mail-Link — fremder Name darf nie übernommen werden
it('prevents pre-squatting when owner confirms via portal download email link', function () {
    Notification::fake();
    $gallery = makeMatrixGallery(true);
    $email = 'download-anna@example.test';
    RateLimiter::clear("gallery-guest:{$gallery->public_id}:{$email}");

    useSurface(Surface::API);
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Angreifer',
    ])->assertOk();

    useSurface(Surface::PORTAL);
    $this->post("/galerien/{$gallery->public_id}/download/email", [
        'email' => $email,
    ])->assertRedirect();

    $token = capturePortalEmailToken($email);
    $this->get("/galerien/{$gallery->public_id}/download/email/{$token}")->assertRedirect("/galerien/{$gallery->public_id}/download");

    $guest = GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->sole();
    expect($guest->confirmed_at)->not->toBeNull()
        ->and($guest->name)->not->toBe('Angreifer');
});

// 5. Download-E-Mail (Gate aus): legt keinen Namen auf unbestätigtem Gast ab und lässt sich nicht per API überschreiben
it('stores no name for unconfirmed guest created by gate-off download email and ignores unconfirmed API spoof', function () {
    Notification::fake();
    $gallery = makeMatrixGallery(false);
    $email = 'download-off@example.test';
    RateLimiter::clear("gallery-guest:{$gallery->public_id}:{$email}");

    useSurface(Surface::PORTAL);
    $this->post("/galerien/{$gallery->public_id}/download/email", [
        'email' => $email,
    ])->assertRedirect();

    $guest = GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->sole();
    expect($guest->confirmed_at)->toBeNull()
        ->and($guest->name)->toBeNull();

    useSurface(Surface::API);
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Angreifer',
    ])->assertOk();

    expect($guest->fresh()->name)->toBeNull()
        ->and($guest->fresh()->confirmed_at)->toBeNull();
});

// 6. ZIP-Warteliste (API & StartZipBuild, Gate an & aus): speichert keinen Namen vor Bestätigung
it('stores no name for unconfirmed guest queued on ZIP waitlist across gate states', function (bool $gateOn) {
    Queue::fake();
    Notification::fake();
    $gallery = makeMatrixGallery($gateOn);
    $email = "zip-{$gateOn}@example.test";
    RateLimiter::clear("gallery-download:{$gallery->public_id}:{$email}");
    RateLimiter::clear("gallery-guest:{$gallery->public_id}:{$email}");

    useSurface(Surface::API);
    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", [
        'email' => $email,
        'size' => ZipBuildSize::Web->value,
    ])->assertStatus(202);

    $guest = GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->sole();
    expect($guest->confirmed_at)->toBeNull()
        ->and($guest->name)->toBeNull();

    // Unbestätigter POST /guest darf den unbestätigten ZIP-Gast nicht umbenennen
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Spoofed Waiter',
    ])->assertOk();

    expect($guest->fresh()->name)->toBeNull()
        ->and($guest->fresh()->confirmed_at)->toBeNull();
})->with([
    'gate on' => [true],
    'gate off' => [false],
]);

// 7. Bestätigter Gast (mit Name & ohne Name): unbestätigte Anfrage ändert nie; eingelöster Code/Link darf setzen/ändern; Code ohne Name bewahrt Name
it('updates confirmed guest name only when the owner redeems the code or link carrying that name', function () {
    useSurface(Surface::API);
    Notification::fake();
    $gallery = makeMatrixGallery(true);
    $email = 'bestaetigt@example.test';
    RateLimiter::clear("gallery-guest:{$gallery->public_id}:{$email}");

    // Initiale Bestätigung per Link mit eigenem Namen
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Anna Alt',
    ])->assertOk();

    expect(GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->first()?->name)->toBeNull();

    $first = captureGuestCodeAndToken($email);
    $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'token' => $first['token'],
    ])->assertOk()->assertJson(['confirmed' => true, 'name' => 'Anna Alt']);

    $guest = GalleryGuest::where('gallery_id', $gallery->id)->where('email', $email)->sole();
    expect($guest->name)->toBe('Anna Alt')->and($guest->confirmed_at)->not->toBeNull();

    // Unbestätigte Anfrage mit neuem Namen ändert noch nichts
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
        'name' => 'Anna Neu',
    ])->assertOk();
    expect($guest->fresh()->name)->toBe('Anna Alt');

    // Nach Einlösen dieses Codes durch den Inhaber wird der neue Name übernommen
    $second = captureGuestCodeAndToken($email);
    $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'email' => $email,
        'code' => $second['code'],
    ])->assertOk()->assertJson(['confirmed' => true, 'name' => 'Anna Neu']);
    expect($guest->fresh()->name)->toBe('Anna Neu');

    // Erneute Bestätigung ohne Namen bewahrt den bestätigten Namen
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => $email,
    ])->assertOk();
    $third = captureGuestCodeAndToken($email);
    $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'token' => $third['token'],
    ])->assertOk()->assertJson(['confirmed' => true, 'name' => 'Anna Neu']);
    expect($guest->fresh()->name)->toBe('Anna Neu');
});

// 8. ZIP-Warteliste & Download-E-Mail (Gate aus) tasten bestehenden bestätigten Gast-Namen nie an
it('preserves confirmed guest name when queued on ZIP waitlist or gate-off download email', function () {
    Queue::fake();
    Notification::fake();
    $gallery = makeMatrixGallery(false);
    $email = 'anna-zip@example.test';
    $guest = GalleryGuest::create([
        'gallery_id' => $gallery->id,
        'email' => $email,
        'name' => 'Echte Anna',
        'identifier' => GalleryGuest::identifierFor($gallery, $email),
        'confirmed_at' => now(),
    ]);

    app(StartZipBuild::class)($gallery->currentVersion, ZipBuildSize::Web, null, $email, 24, guests: true);

    useSurface(Surface::PORTAL);
    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => $email])->assertRedirect();

    expect($guest->fresh()->name)->toBe('Echte Anna')
        ->and($guest->fresh()->confirmed_at)->not->toBeNull();
});
