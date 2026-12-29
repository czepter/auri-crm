<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Gallery\Actions\ReplyToAssetComment;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\PrivateAsset;
use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Notifications\AssetFavorited;
use App\Gallery\Notifications\GalleryEmailVerificationLink;
use App\Gallery\Notifications\GalleryGuestCode;
use App\Gallery\Support\GalleryAccessSession;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Models\StudioSettings;
use App\Notifications\Enums\NotificationMode;
use App\Notifications\Models\InAppNotification;
use App\Notifications\Support\NotificationPreferences;
use App\Staff\Actions\SendStudioDigests;
use App\Staff\Notifications\StudioDigest;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function reviewGallery(bool $requiresVerifiedEmail = false, array $overrides = []): array
{
    $case = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create(['name' => 'Klara Kunde']);
    $case->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'requires_verified_email' => $requiresVerifiedEmail,
        'permissions' => [
            'client' => ['favorites' => true, 'comments' => true, 'hide' => true, 'share' => true],
            'guest' => ['favorites' => true, 'comments' => true, 'hide' => false, 'share' => true],
        ],
        ...$overrides,
    ]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'galleries/sec/a.jpg',
        'filename' => 'a.jpg',
        'width' => 200,
        'height' => 100,
    ]);
    $version = $gallery->fresh()->publish();

    return [$gallery->fresh(), $version, $contact];
}

function reviewGuestCode(): string
{
    $captured = null;

    Notification::assertSentOnDemand(GalleryGuestCode::class, function ($notification) use (&$captured) {
        $captured = (new ReflectionProperty($notification, 'code'))->getValue($notification);

        return true;
    });

    return (string) $captured;
}

// ---------- Finding 1 (Hoch): Namespace isolation & safe adopt (Fallmatrix) ----------

it('isolates client guest_id from confirmed guest and portal client identifiers when gate is off', function () {
    [$gallery, $version, $contact] = reviewGallery(requiresVerifiedEmail: false);
    [$victimGuest, $victimPass] = confirmedGuest($gallery, 'opfer@example.test', 'Opfer Gast');
    $clientIdentifier = 'client-'.$contact->id;
    $key = 'galleries/sec/a.jpg';

    // Confirmed guest & portal client already own marks + comments
    AssetFavorite::create([
        'gallery_version_id' => $version->id,
        'asset_key' => $key,
        'guest_identifier' => $victimGuest->identifier,
    ]);
    AssetComment::create([
        'gallery_version_id' => $version->id,
        'asset_key' => $key,
        'guest_identifier' => $victimGuest->identifier,
        'author_name' => 'Opfer Gast',
        'body' => 'Opfer Kommentar',
    ]);
    AssetFavorite::create([
        'gallery_version_id' => $version->id,
        'asset_key' => $key,
        'guest_identifier' => $clientIdentifier,
        'contact_id' => $contact->id,
    ]);
    AssetComment::create([
        'gallery_version_id' => $version->id,
        'asset_key' => $key,
        'guest_identifier' => $clientIdentifier,
        'contact_id' => $contact->id,
        'body' => 'Kunden Kommentar',
    ]);

    useSurface(Surface::API);

    // 1. Attacker passing confirmed guest's predictable HMAC identifier as guest_id
    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id={$victimGuest->identifier}")
        ->assertOk()
        ->assertJson(['favorited' => []]);

    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", [
        'guest_id' => $victimGuest->identifier,
        'favorited' => false,
    ])->assertOk()->assertJson(['favorited' => false]);

    // Victim's favorite MUST remain intact!
    expect(AssetFavorite::where('guest_identifier', $victimGuest->identifier)->count())->toBe(1);

    $comments = $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key={$key}&guest_id={$victimGuest->identifier}")
        ->assertOk()
        ->json('comments');
    expect(collect($comments)->firstWhere('body', 'Opfer Kommentar')['own'])->toBeFalse();

    // 2. Attacker passing portal client's 'client-<id>' identifier as guest_id
    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id={$clientIdentifier}")
        ->assertOk()
        ->assertJson(['favorited' => []]);

    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", [
        'guest_id' => $clientIdentifier,
        'favorited' => false,
    ])->assertOk()->assertJson(['favorited' => false]);

    expect(AssetFavorite::where('guest_identifier', $clientIdentifier)->where('contact_id', $contact->id)->count())->toBe(1);

    $clientComments = $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key={$key}&guest_id={$clientIdentifier}")
        ->assertOk()
        ->json('comments');
    expect(collect($clientComments)->firstWhere('body', 'Kunden Kommentar')['own'])->toBeFalse();

    // 3. Confirmed guest with real guest_pass STILL sees their own favorite and own=true
    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_pass={$victimPass}")
        ->assertOk()
        ->assertJson(['favorited' => [$key]]);

    $victimComments = $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key={$key}&guest_pass={$victimPass}")
        ->assertOk()
        ->json('comments');
    expect(collect($victimComments)->firstWhere('body', 'Opfer Kommentar')['own'])->toBeTrue();

    // 4. Legitimate anonymous guest writes into isolated server namespace and sees own mark
    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", [
        'guest_id' => 'browser-uuid-1',
    ])->assertOk()->assertJson(['favorited' => true]);

    expect(AssetFavorite::where('guest_identifier', 'browser-uuid-1')->count())->toBe(0)
        ->and(AssetFavorite::where('guest_identifier', GalleryGuest::anonymousIdentifierFor($gallery, 'browser-uuid-1'))->count())->toBe(1);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id=browser-uuid-1")
        ->assertOk()
        ->assertJson(['favorited' => [$key]]);
});

it('prevents guest confirmation adopt from taking over confirmed guest or portal client rows in both gate modes', function (bool $gateOn) {
    Notification::fake();
    [$gallery, $version, $contact] = reviewGallery(requiresVerifiedEmail: $gateOn);
    [$victimGuest] = confirmedGuest($gallery, 'opfer@example.test', 'Opfer Gast');
    $clientIdentifier = 'client-'.$contact->id;
    $portalSessionId = bin2hex(random_bytes(16));
    $key = 'galleries/sec/a.jpg';

    AssetFavorite::create(['gallery_version_id' => $version->id, 'asset_key' => $key, 'guest_identifier' => $victimGuest->identifier]);
    AssetComment::create(['gallery_version_id' => $version->id, 'asset_key' => $key, 'guest_identifier' => $victimGuest->identifier, 'author_name' => 'Opfer Gast', 'body' => 'Opfer Text']);
    AssetFavorite::create(['gallery_version_id' => $version->id, 'asset_key' => $key, 'guest_identifier' => $clientIdentifier, 'contact_id' => $contact->id]);
    AssetComment::create(['gallery_version_id' => $version->id, 'asset_key' => $key, 'guest_identifier' => $portalSessionId, 'contact_id' => $contact->id, 'body' => 'Portal Kunde Text']);

    useSurface(Surface::API);

    // Attacker tries to adopt confirmed guest's identifier
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", ['email' => 'angreifer1@example.test'])->assertOk();
    $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'email' => 'angreifer1@example.test',
        'code' => reviewGuestCode(),
        'anonymous_id' => $victimGuest->identifier,
    ])->assertOk();

    // Attacker tries to adopt portal client's 'client-<id>' and portal session identifier
    Notification::fake();
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", ['email' => 'angreifer2@example.test'])->assertOk();
    $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'email' => 'angreifer2@example.test',
        'code' => reviewGuestCode(),
        'anonymous_id' => $clientIdentifier,
    ])->assertOk();

    Notification::fake();
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", ['email' => 'angreifer3@example.test'])->assertOk();
    $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'email' => 'angreifer3@example.test',
        'code' => reviewGuestCode(),
        'anonymous_id' => $portalSessionId,
    ])->assertOk();

    // Victim guest & portal client rows MUST remain completely untouched
    expect(AssetFavorite::where('guest_identifier', $victimGuest->identifier)->count())->toBe(1)
        ->and(AssetComment::where('guest_identifier', $victimGuest->identifier)->count())->toBe(1)
        ->and(AssetFavorite::where('guest_identifier', $clientIdentifier)->where('contact_id', $contact->id)->count())->toBe(1)
        ->and(AssetComment::where('guest_identifier', $portalSessionId)->where('contact_id', $contact->id)->count())->toBe(1);
})->with([
    'gate on' => [true],
    'gate off' => [false],
]);

it('adopts legitimate browser anonymous marks into confirmed guest without touching others', function () {
    Notification::fake();
    [$gallery, $version] = reviewGallery(requiresVerifiedEmail: false);
    $key = 'galleries/sec/a.jpg';

    useSurface(Surface::API);

    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", ['guest_id' => 'my-browser-1'])->assertOk();
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_id' => 'my-browser-1',
        'name' => 'Lisa',
        'asset_key' => $key,
        'body' => 'Vorher gemerkt',
    ])->assertCreated();

    $this->postJson("/api/galleries/{$gallery->public_id}/guest", ['email' => 'lisa@example.test'])->assertOk();
    $confirm = $this->postJson("/api/galleries/{$gallery->public_id}/guest/bestaetigung", [
        'email' => 'lisa@example.test',
        'code' => reviewGuestCode(),
        'anonymous_id' => 'my-browser-1',
    ])->assertOk();

    $pass = $confirm->json('pass');
    $guest = GalleryGuest::where('email', 'lisa@example.test')->sole();

    expect(AssetFavorite::where('guest_identifier', $guest->identifier)->count())->toBe(1)
        ->and(AssetComment::where('guest_identifier', $guest->identifier)->count())->toBe(1);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_pass={$pass}")
        ->assertOk()
        ->assertJson(['favorited' => [$key]]);
});

// ---------- Finding 2-backend: requiresVerifiedEmail exposed & portal guest own=true ----------

it('exposes requiresVerifiedEmail on gallery read api and marks portal guest comments as own', function () {
    [$gated] = reviewGallery(requiresVerifiedEmail: true);
    [$open] = reviewGallery(requiresVerifiedEmail: false);

    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$gated->public_id}")
        ->assertOk()
        ->assertJsonPath('gallery.requiresVerifiedEmail', true);
    $this->getJson("/api/galleries/{$open->public_id}")
        ->assertOk()
        ->assertJsonPath('gallery.requiresVerifiedEmail', false);

    useSurface(Surface::PORTAL);
    $created = $this->postJson("/galerien/{$open->public_id}/kommentar", [
        'key' => 'galleries/sec/a.jpg',
        'name' => 'Gast Clara',
        'body' => 'Eigener Portal-Kommentar',
    ])->assertCreated();

    expect($created->json('comment.own'))->toBeTrue();

    $listed = $this->getJson("/galerien/{$open->public_id}/beteiligung")->assertOk()->json('comments');
    expect($listed[0]['own'])->toBeTrue();
});

// ---------- Finding 3 (Mittel): Rate limits & StudioDigest ----------

it('rate limits favorite and comment endpoints on api and portal', function () {
    [$gallery, $version] = reviewGallery(requiresVerifiedEmail: false);
    $key = 'galleries/sec/a.jpg';
    RateLimiter::clear('gallery-favorite');
    RateLimiter::clear('gallery-comment');

    useSurface(Surface::API);
    $favStatuses = [];
    foreach (range(1, 35) as $i) {
        $favStatuses[] = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", ['guest_id' => 'spam-fav'])
            ->getStatusCode();
    }
    expect($favStatuses)->toContain(429);

    $cmtStatuses = [];
    foreach (range(1, 15) as $i) {
        $cmtStatuses[] = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
            ->postJson("/api/gallery-versions/{$version->public_id}/comments", [
                'guest_id' => 'spam-cmt',
                'name' => 'Spammer',
                'asset_key' => $key,
                'body' => "Kommentar {$i}",
            ])->getStatusCode();
    }
    expect($cmtStatuses)->toContain(429);

    useSurface(Surface::PORTAL);
    $portalFavStatuses = [];
    foreach (range(1, 35) as $i) {
        $portalFavStatuses[] = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.12'])
            ->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => $key])
            ->getStatusCode();
    }
    expect($portalFavStatuses)->toContain(429);

    $portalCmtStatuses = [];
    foreach (range(1, 15) as $i) {
        $portalCmtStatuses[] = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.13'])
            ->postJson("/galerien/{$gallery->public_id}/kommentar", [
                'key' => $key,
                'name' => 'Spammer',
                'body' => "Portal Kommentar {$i}",
            ])->getStatusCode();
    }
    expect($portalCmtStatuses)->toContain(429);
});

it('renders StudioDigest cleanly for AssetFavorited and AssetCommented including legacy rows without title', function () {
    Notification::fake();
    $staff = staffMember(StaffRole::Admin);
    $staff->forceFill(['digest_frequency' => 'daily', 'digest_sent_at' => now()->subDays(2)])->save();

    $prefs = app(NotificationPreferences::class);
    $prefs->setMode($staff, AssetFavorited::class, NotificationMode::Digest);
    $prefs->setMode($staff, AssetCommented::class, NotificationMode::Digest);

    [$gallery, $version] = reviewGallery(requiresVerifiedEmail: false, overrides: ['title' => 'Hochzeit Sommer']);
    $fav = AssetFavorite::create([
        'gallery_version_id' => $version->id,
        'asset_key' => 'galleries/sec/a.jpg',
        'guest_identifier' => 'g-1',
    ]);
    $cmt = AssetComment::create([
        'gallery_version_id' => $version->id,
        'asset_key' => 'galleries/sec/a.jpg',
        'guest_identifier' => 'g-1',
        'author_name' => 'Anna',
        'body' => 'Wunderschön',
    ]);

    // New notification payloads carry title and body
    $favPayload = (new AssetFavorited($gallery, $fav))->toArray($staff);
    $cmtPayload = (new AssetCommented($gallery, $cmt))->toArray($staff);
    expect($favPayload)->toHaveKeys(['title', 'body'])
        ->and($cmtPayload)->toHaveKeys(['title', 'body']);

    // Simulate both new AND legacy InAppNotification rows (legacy rows lack 'title')
    InAppNotification::create([
        'notifiable_type' => $staff->getMorphClass(),
        'notifiable_id' => $staff->getKey(),
        'type' => AssetFavorited::class,
        'data' => ['gallery_public_id' => $gallery->public_id, 'gallery_title' => 'Hochzeit Sommer', 'asset_key' => 'galleries/sec/a.jpg'],
    ]);
    InAppNotification::create([
        'notifiable_type' => $staff->getMorphClass(),
        'notifiable_id' => $staff->getKey(),
        'type' => AssetCommented::class,
        'data' => $cmtPayload,
    ]);

    $sentCount = app(SendStudioDigests::class)();
    expect($sentCount)->toBe(1);

    Notification::assertSentTo($staff, StudioDigest::class, function (StudioDigest $digest) use ($staff) {
        $mail = $digest->toMail($staff);
        $lines = implode("\n", $mail->introLines);

        return str_contains($lines, 'Hochzeit Sommer') && str_contains($lines, 'Wunderschön');
    });
});

// ---------- Finding 4 (Mittel): Expiry check in DownloadZipPartController ----------

it('returns 404 in DownloadZipPartController on api surface when gallery has expired', function () {
    useSurface(Surface::API);
    $tz = StudioSettings::current()->localTimezone();
    [$gallery, $version] = reviewGallery(overrides: ['expires_at' => now($tz)->subDay()->toDateString()]);
    $zipBuild = ZipBuild::factory()->for($version, 'galleryVersion')->create(['status' => ZipBuildStatus::Ready]);
    $part = ZipBuildPart::factory()->for($zipBuild)->create(['part_number' => 1, 'byte_size' => 10]);

    $url = URL::temporarySignedRoute('api.galleries.download.part', now()->addHours(24), [
        'gallery' => $gallery->public_id,
        'zipBuildPart' => $part->public_id,
        'guestId' => 'guest-1',
        'pv' => $gallery->download_pin_version,
        'vv' => $gallery->view_password_version,
    ], absolute: false);

    $this->get($url)->assertNotFound();
});

// ---------- Finding 5 (Mittel): Studio replies distinguishable from guests ----------

it('distinguishes studio replies from guest comments using the studio display name on api and portal', function () {
    StudioSettings::query()->update(['display_name' => 'Atelier Nordlicht']);
    StudioSettings::forgetCurrent();

    [$gallery, $version] = reviewGallery(requiresVerifiedEmail: false);
    $key = 'galleries/sec/a.jpg';
    $staff = staffMember(StaffRole::Admin);

    // Guest impersonating the studio display_name
    useSurface(Surface::API);
    $guestPosted = $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_id' => 'impostor-1',
        'name' => 'Atelier Nordlicht',
        'asset_key' => $key,
        'body' => 'Fake Studio Antwort',
    ])->assertCreated();
    expect($guestPosted->json('comment.studio'))->toBeFalse();

    // Real studio reply
    $guestComment = AssetComment::sole();
    app(ReplyToAssetComment::class)($gallery, $guestComment, $staff, 'Echte Studio Antwort');

    $apiComments = $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key={$key}&guest_id=impostor-1")
        ->assertOk()
        ->json('comments');
    $fake = collect($apiComments)->firstWhere('body', 'Fake Studio Antwort');
    $real = collect($apiComments)->firstWhere('body', 'Echte Studio Antwort');
    expect($fake['studio'])->toBeFalse()
        ->and($real['studio'])->toBeTrue()
        ->and($real['own'])->toBeFalse();

    useSurface(Surface::PORTAL);
    $portalComments = $this->getJson("/galerien/{$gallery->public_id}/beteiligung")
        ->assertOk()
        ->json('comments');
    $portalFake = collect($portalComments)->firstWhere('body', 'Fake Studio Antwort');
    $portalReal = collect($portalComments)->firstWhere('body', 'Echte Studio Antwort');
    expect($portalFake['studio'])->toBeFalse()
        ->and($portalReal['studio'])->toBeTrue()
        ->and($portalReal['own'])->toBeFalse();
});

// ---------- Finding 6 (Niedrig): Array inputs rejected cleanly without HTTP 500 ----------

it('handles array inputs for guest_pass, asset_key and guest_id without HTTP 500', function () {
    [$gallery, $version] = reviewGallery(requiresVerifiedEmail: false);
    $key = 'galleries/sec/a.jpg';

    useSurface(Surface::API);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_pass[]=x")
        ->assertOk()
        ->assertJson(['favorited' => []]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_id[]=x")
        ->assertOk()
        ->assertJson(['favorited' => []]);

    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", [
        'guest_pass' => ['x'],
    ])->assertStatus(403);

    $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key[]=x")
        ->assertOk()
        ->assertJson(['comments' => []]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/comments?guest_pass[]=x&asset_key={$key}")
        ->assertOk();

    $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_pass' => ['x'],
        'asset_key' => $key,
        'body' => 'Hallo',
    ])->assertStatus(403);
});

// ---------- Finding 7 (Niedrig): view_mode = 'locked' blocks favorites and comments ----------

it('blocks favorites and comments server-side when view_mode is locked while keeping view unchanged', function () {
    [$gallery, $version, $contact] = reviewGallery(requiresVerifiedEmail: false, overrides: ['view_mode' => 'locked']);
    [, $pass] = confirmedGuest($gallery);
    $key = 'galleries/sec/a.jpg';

    // API: view still returns 200 with locked=true and empty assets
    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$gallery->public_id}")
        ->assertOk()
        ->assertJsonPath('gallery.locked', true)
        ->assertJsonCount(0, 'gallery.version.assets');

    $this->getJson("/api/gallery-versions/{$version->public_id}/favorites?guest_pass={$pass}")->assertForbidden();
    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", ['guest_pass' => $pass])->assertForbidden();
    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/{$key}", ['guest_id' => 'anon-1'])->assertForbidden();
    $this->getJson("/api/gallery-versions/{$version->public_id}/comments?asset_key={$key}")->assertForbidden();
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_id' => 'anon-1',
        'name' => 'Gast',
        'asset_key' => $key,
        'body' => 'Darf nicht',
    ])->assertForbidden();

    // Portal: view stays 200 locked, engagement endpoints refuse with 403
    useSurface(Surface::PORTAL);
    $this->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('locked', true)->where('assets', []));

    $this->getJson("/galerien/{$gallery->public_id}/beteiligung")->assertForbidden();
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => $key])->assertForbidden();
    $this->postJson("/galerien/{$gallery->public_id}/kommentar", [
        'key' => $key,
        'name' => 'Gast',
        'body' => 'Darf nicht',
    ])->assertForbidden();

    $this->actingAs($contact, 'portal');
    $this->getJson("/galerien/{$gallery->public_id}/beteiligung")->assertForbidden();
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => $key])->assertForbidden();
    $this->postJson("/galerien/{$gallery->public_id}/kommentar", ['key' => $key, 'body' => 'Darf nicht'])->assertForbidden();

    expect(AssetFavorite::count())->toBe(0)->and(AssetComment::count())->toBe(0);
});

// ---------- Finding 8 (Niedrig): Expired gallery title leak, address URL & OpenAPI ----------

it('does not leak title of an expired gallery via gallery-home and returns 404 on gallery-address', function () {
    useSurface(Surface::API);
    $tz = StudioSettings::current()->localTimezone();
    [$expired] = reviewGallery(overrides: [
        'title' => 'Geheimer Titel Abgelaufen',
        'expires_at' => now($tz)->subDay()->toDateString(),
    ]);

    $this->getJson('/api/gallery-home?adresse='.urlencode("{$expired->prefix}/{$expired->slug}"))
        ->assertOk()
        ->assertJsonPath('title', null);

    $this->getJson("/api/gallery-address/{$expired->public_id}")->assertNotFound();
    $this->getJson("/api/gallery-address/{$expired->reference()}")->assertNotFound();
});

it('documents guest_pass, guest_id and name accurately in openapi.json for gallery favorites and comments', function () {
    $spec = json_decode(file_get_contents(base_path('../../packages/contracts/openapi.json')), true, 512, JSON_THROW_ON_ERROR);

    $commentSchema = $spec['paths']['/gallery-versions/{galleryVersion}/comments']['post']['requestBody']['content']['application/json']['schema'];
    expect($commentSchema['properties'])->toHaveKeys(['asset_key', 'body', 'guest_pass', 'guest_id', 'name'])
        ->and($commentSchema['required'] ?? [])->toContain('asset_key', 'body')
        ->and($commentSchema['required'] ?? [])->not->toContain('guest_id');

    $favoriteSchema = $spec['paths']['/gallery-versions/{galleryVersion}/favorites/{key}']['post']['requestBody']['content']['application/json']['schema'];
    expect($favoriteSchema['properties'])->toHaveKeys(['guest_pass', 'guest_id'])
        ->and($favoriteSchema['required'] ?? [])->not->toContain('guest_id');
});

// ---------- Follow-up Finding 1 (Mittel): Confirmed guest name never overwritten without code ----------

it('never overwrites or injects a confirmed gallery guest name via unconfirmed code request', function () {
    Notification::fake();
    [$gallery, $version] = reviewGallery(requiresVerifiedEmail: true);
    $key = 'galleries/sec/a.jpg';
    [$namedGuest, $namedPass] = confirmedGuest($gallery, 'anna@example.test', 'Anna');
    [$namelessGuest, $namelessPass] = confirmedGuest($gallery, 'ohne-name@example.test', '');
    $namelessGuest->forceFill(['name' => null])->save();

    useSurface(Surface::API);

    // Unauthenticated attacker requests codes with spoofed names, never redeems them
    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => 'anna@example.test',
        'name' => 'Gefälschter Name',
    ])->assertOk();

    $this->postJson("/api/galleries/{$gallery->public_id}/guest", [
        'email' => 'ohne-name@example.test',
        'name' => 'Eingeschleuster Name',
    ])->assertOk();

    expect($namedGuest->fresh()->name)->toBe('Anna')
        ->and($namelessGuest->fresh()->name)->toBeNull();

    // Subsequent comment by confirmed guest without explicit name keeps original name
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_pass' => $namedPass,
        'asset_key' => $key,
        'body' => 'Echter Kommentar',
    ])->assertCreated()->assertJsonPath('comment.author', 'Anna');

    // Nameless confirmed guest still has to supply their own name when commenting
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments", [
        'guest_pass' => $namelessPass,
        'asset_key' => $key,
        'body' => 'Noch ohne Name',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');
});

// ---------- Follow-up Finding 2 (Mittel): Portal guest email confirmation independent of download_rule / PIN ----------

it('gives portal guests an email confirmation path independent of download_rule and download PIN without loosening gates', function () {
    Notification::fake();
    [$gallery] = reviewGallery(requiresVerifiedEmail: true, overrides: [
        'download_rule' => 'off',
    ]);
    $gallery->rotateViewPassword('geheim');
    $key = 'galleries/sec/a.jpg';

    useSurface(Surface::PORTAL);

    // View gate is still enforced on the guest email route
    $this->postJson("/galerien/{$gallery->public_id}/gast/email", ['email' => 'gast@example.test'])
        ->assertRedirect("/galerien/{$gallery->public_id}");

    // Unlock view gate; gallery opens with needsEmailVerification = true
    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'geheim'])
        ->assertRedirect("/galerien/{$gallery->public_id}");

    $this->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('unlocked', true)
            ->where('needsEmailVerification', true));

    // Before confirmation, favorite & comment remain blocked (403)
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => $key])->assertForbidden();
    $this->postJson("/galerien/{$gallery->public_id}/kommentar", ['key' => $key, 'name' => 'Erna', 'body' => 'Hi'])->assertForbidden();

    // Request confirmation link even though download_rule is off
    $this->postJson("/galerien/{$gallery->public_id}/gast/email", ['email' => 'gast@example.test'])
        ->assertOk()
        ->assertJson(['sent' => true]);

    $verifyUrl = null;
    Notification::assertSentOnDemand(GalleryEmailVerificationLink::class, function ($notification, $channels, $notifiable) use (&$verifyUrl) {
        $verifyUrl = $notification->toMail($notifiable)->actionUrl;

        return true;
    });
    expect($verifyUrl)->toContain("/galerien/{$gallery->public_id}/gast/email/");

    $token = (string) str($verifyUrl)->afterLast('/');
    $this->get("/galerien/{$gallery->public_id}/gast/email/{$token}")
        ->assertRedirect("/galerien/{$gallery->public_id}");

    expect(GalleryGuest::where('email', 'gast@example.test')->sole()->name)->toBeNull();

    $this->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('needsEmailVerification', false));

    // Favorite works without name; comment still requires name
    $this->postJson("/galerien/{$gallery->public_id}/favorit", ['key' => $key])
        ->assertOk()
        ->assertJson(['favorited' => true]);
    $this->postJson("/galerien/{$gallery->public_id}/kommentar", ['key' => $key, 'body' => 'Ohne Name'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
    $this->postJson("/galerien/{$gallery->public_id}/kommentar", ['key' => $key, 'name' => 'Tante Erna', 'body' => 'Mit Name'])
        ->assertCreated();

    // Download rule 'off' is NOT loosened
    $this->get("/galerien/{$gallery->public_id}/download")->assertForbidden();

    // Also works when download PIN is set, without bypassing the PIN gate
    Notification::fake();
    [$pinGallery] = reviewGallery(requiresVerifiedEmail: true, overrides: ['download_rule' => 'open']);
    $pinGallery->rotateDownloadPin('4821');

    $this->postJson("/galerien/{$pinGallery->public_id}/gast/email", ['email' => 'pin@example.test'])
        ->assertOk()
        ->assertJson(['sent' => true]);

    $pinUrl = null;
    Notification::assertSentOnDemand(GalleryEmailVerificationLink::class, function ($notification, $channels, $notifiable) use (&$pinUrl) {
        $pinUrl = $notification->toMail($notifiable)->actionUrl;

        return true;
    });
    $pinToken = (string) str($pinUrl)->afterLast('/');
    $this->get("/galerien/{$pinGallery->public_id}/gast/email/{$pinToken}")
        ->assertRedirect("/galerien/{$pinGallery->public_id}");

    $this->postJson("/galerien/{$pinGallery->public_id}/favorit", ['key' => $key])->assertOk();
    $this->get("/galerien/{$pinGallery->public_id}/download")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('step', 'pin'));
});

// ---------- Follow-up Finding 3 (Mittel): Client writes blocked on expired, withdrawn and locked galleries ----------

it('blocks client writes on eure-auswahl, ausblenden and privat when gallery is expired, withdrawn or locked', function (string $state, int $expectedStatus) {
    $tz = StudioSettings::current()->localTimezone();
    $overrides = match ($state) {
        'expired' => ['expires_at' => now($tz)->subDay()->toDateString()],
        'withdrawn' => ['unpublished_at' => now()],
        'locked' => ['view_mode' => 'locked'],
    };

    [$gallery, , $contact] = reviewGallery(overrides: $overrides);
    $list = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $contact->id,
        'name' => 'Bestehend',
    ]);
    $key = 'galleries/sec/a.jpg';

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal');

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen", ['name' => 'Neu'])
        ->assertStatus($expectedStatus);
    $this->patch("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$list->public_id}", ['name' => 'Anders'])
        ->assertStatus($expectedStatus);
    $this->delete("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$list->public_id}")
        ->assertStatus($expectedStatus);
    $this->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild", ['key' => $key])
        ->assertStatus($expectedStatus);
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden")
        ->assertStatus($expectedStatus);
    $this->postJson("/galerien/{$gallery->public_id}/ausblenden", ['key' => $key])
        ->assertStatus($expectedStatus);
    $this->postJson("/galerien/{$gallery->public_id}/privat", ['keys' => [$key], 'private' => true])
        ->assertStatus($expectedStatus);

    expect(AssetFavorite::count())->toBe(0)
        ->and(AssetHide::count())->toBe(0)
        ->and(PrivateAsset::count())->toBe(0)
        ->and($list->fresh()->name)->toBe('Bestehend');
})->with([
    'expired' => ['expired', 404],
    'withdrawn' => ['withdrawn', 404],
    'locked' => ['locked', 403],
]);

// ---------- Follow-up Finding 4 (Mittel): StudioDigest loses no events past 200 ----------

it('does not drop digest events beyond 200 and renders legacy favorites without duplicate gallery title', function () {
    Notification::fake();
    $staff = staffMember(StaffRole::Admin);
    $staff->forceFill(['digest_frequency' => 'daily', 'digest_sent_at' => now()->subDays(2)])->save();

    $prefs = app(NotificationPreferences::class);
    $prefs->setMode($staff, AssetFavorited::class, NotificationMode::Digest);
    $prefs->setMode($staff, AssetCommented::class, NotificationMode::Digest);

    $earlier = now()->subMinutes(10);
    $rows = [];
    for ($i = 1; $i <= 200; $i++) {
        $rows[] = [
            'tenant_id' => $staff->tenant_id,
            'public_id' => Str::lower(Str::random(24)),
            'notifiable_type' => $staff->getMorphClass(),
            'notifiable_id' => $staff->getKey(),
            'type' => AssetFavorited::class,
            'data' => json_encode([
                'gallery_public_id' => 'gal-200',
                'gallery_title' => 'Hochzeit Sommer',
                'asset_key' => "galleries/g/{$i}.jpg",
            ], JSON_THROW_ON_ERROR),
            'created_at' => $earlier,
            'updated_at' => $earlier,
        ];
    }
    InAppNotification::insert($rows);

    $later = now()->subMinute();
    InAppNotification::create([
        'notifiable_type' => $staff->getMorphClass(),
        'notifiable_id' => $staff->getKey(),
        'type' => AssetCommented::class,
        'data' => [
            'title' => 'Neuer Kommentar',
            'body' => '201. Ereignis darf nicht verloren gehen',
            'gallery_public_id' => 'gal-200',
            'gallery_title' => 'Hochzeit Sommer',
        ],
    ])->forceFill(['created_at' => $later, 'updated_at' => $later])->save();

    expect(app(SendStudioDigests::class)())->toBe(1);

    Notification::assertSentTo($staff, StudioDigest::class, function (StudioDigest $digest) use ($staff) {
        $mail = $digest->toMail($staff);
        $lines = implode("\n", $mail->introLines);

        return str_contains($mail->subject, '201 Ereignisse')
            && str_contains($lines, '201. Ereignis darf nicht verloren gehen')
            && ! str_contains($lines, 'Hochzeit Sommer: Hochzeit Sommer');
    });
});

// ---------- Follow-up Finding 6 (PO freigegeben): gallery-home hides unpublished gallery titles ----------

it('does not leak the title of unpublished draft galleries via gallery-home', function () {
    useSurface(Surface::API);

    $draft = Gallery::factory()->create(['title' => 'Geheimer Entwurf']);
    $draftWithPassword = Gallery::factory()->create(['title' => 'Geheimer Entwurf Mit Passwort']);
    $draftWithPassword->rotateViewPassword('geheim');
    [$published] = reviewGallery(overrides: ['title' => 'Veröffentlichte Galerie']);

    $this->getJson('/api/gallery-home?adresse='.urlencode("{$draft->prefix}/{$draft->slug}"))
        ->assertOk()
        ->assertJsonPath('title', null);

    $this->getJson('/api/gallery-home?adresse='.urlencode("{$draftWithPassword->prefix}/{$draftWithPassword->slug}"))
        ->assertOk()
        ->assertJsonPath('title', null);

    $this->getJson('/api/gallery-home?adresse='.urlencode("{$published->prefix}/{$published->slug}"))
        ->assertOk()
        ->assertJsonPath('title', 'Veröffentlichte Galerie');
});
