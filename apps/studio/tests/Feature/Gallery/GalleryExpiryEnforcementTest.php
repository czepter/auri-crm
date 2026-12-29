<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Screens\CaseGalleryData;
use App\Gallery\Actions\CreateGallery;
use App\Gallery\Actions\IssueGalleryDownloadLink;
use App\Gallery\Actions\RecordGalleryView;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GallerySet;
use App\Gallery\Support\GalleryPreviewPass;
use App\Gallery\Support\GalleryViewPass;
use App\Media\Enums\AssetStatus;
use App\Media\Enums\ZipBuildScope;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Models\StudioSettings;
use App\Support\Surface;
use Aws\MockHandler;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

function publishedExpiringGallery(?string $expiresAt): array
{
    Storage::fake('media');
    $case = ClientCase::factory()->booked()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $case->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'title' => 'Sommerhochzeit',
        'expires_at' => $expiresAt,
        'listed_on_home' => true,
    ]);
    $set = $gallery->sets()->first();
    $set->update(['access' => GallerySet::GUESTS]);

    $image = imagecreatetruecolor(20, 10);
    ob_start();
    imagejpeg($image);
    $bytes = ob_get_clean();

    $key = 'galleries/exp/a.jpg';
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => $key,
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
        'byte_size' => strlen($bytes),
    ]);
    Storage::disk('media')->put($key, $bytes);

    $version = $gallery->fresh()->publish();

    return [$gallery->fresh(), $version, $contact, $key];
}

it('counts the full expires_at day in the studio timezone and expires right after local midnight', function () {
    StudioSettings::current()->update(['timezone' => 'Europe/Berlin']);

    // 2026-06-10 23:30 Europe/Berlin == 2026-06-10 21:30 UTC (still June 10 in Berlin).
    $this->travelTo(CarbonImmutable::parse('2026-06-10 21:30:00', 'UTC'));
    [$gallery] = publishedExpiringGallery('2026-06-10');

    expect($gallery->isExpired())->toBeFalse()
        ->and($gallery->lifecycle())->toBe('published')
        ->and($gallery->homeBlocker())->toBeNull()
        ->and(Gallery::query()->listedOnHome()->whereKey($gallery->id)->exists())->toBeTrue();

    // 2026-06-11 00:05 Europe/Berlin == 2026-06-10 22:05 UTC (already June 11 in Berlin, still June 10 in UTC).
    $this->travelTo(CarbonImmutable::parse('2026-06-10 22:05:00', 'UTC'));

    expect($gallery->isExpired())->toBeTrue()
        ->and($gallery->lifecycle())->toBe('expired')
        ->and($gallery->homeBlocker())->toBe('expired')
        ->and(Gallery::query()->listedOnHome()->whereKey($gallery->id)->exists())->toBeFalse();
});

it('stamps expires_at on CreateGallery and publish using studio local timezone date', function () {
    StudioSettings::current()->update([
        'timezone' => 'Europe/Berlin',
        'gallery_default_expiry_days' => 10,
    ]);

    // 2026-06-10 22:30 UTC is already 2026-06-11 00:30 in Europe/Berlin.
    $this->travelTo(CarbonImmutable::parse('2026-06-10 22:30:00', 'UTC'));

    $staff = staffMember();
    $created = app(CreateGallery::class)(['title' => 'Test'], null, null, $staff);
    expect($created->expires_at?->utc()->toDateString())->toBe('2026-06-21');

    $manual = Gallery::factory()->create(['expires_at' => null]);
    $manual->publish();
    expect($manual->fresh()->expires_at?->utc()->toDateString())->toBe('2026-06-21');
});

it('blocks all public api and portal paths for an expired gallery while keeping studio preview working', function () {
    StudioSettings::current()->update(['timezone' => 'Europe/Berlin', 'gallery_home_mode' => 'overview']);
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));

    [$gallery, $version, $contact, $key] = publishedExpiringGallery('2026-06-14');

    $build = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Ready, 'guests' => true,
    ]);
    $part = ZipBuildPart::factory()->for($build)->create(['part_number' => 1, 'byte_size' => 10]);
    [$guest] = confirmedGuest($gallery, 'anna@example.test');
    $linkUrl = app(IssueGalleryDownloadLink::class)($gallery, $build, $guest);
    $token = str($linkUrl)->afterLast('/')->toString();

    $viewPass = app(GalleryViewPass::class)->issue($gallery);
    $imagePass = app(GalleryViewPass::class)->issueForImages($gallery);
    $linkPreviewPass = app(GalleryPreviewPass::class)->issue($gallery, GalleryPreviewPass::LINK_MINUTES);
    $studioHandoff = app(GalleryPreviewPass::class)->issueStudioHandoff($gallery);

    // RecordGalleryView ignores expired galleries.
    app(RecordGalleryView::class)($gallery, 'visitor-1');
    expect($gallery->fresh()->view_count)->toBe(0);

    // API surface checks.
    useSurface(Surface::API);

    // 30-day shareable ?preview= link is blocked on expired gallery (read & draft image).
    $this->getJson("/api/galleries/{$gallery->public_id}?preview={$linkPreviewPass}")->assertNotFound();
    $this->get("/api/galleries/{$gallery->public_id}/entwurf-bilder/{$key}?w=400&fmt=jpeg&preview={$linkPreviewPass}")->assertNotFound();

    // Handoff token cannot be used directly via ?preview= query string.
    $this->getJson("/api/galleries/{$gallery->public_id}?preview={$studioHandoff}")->assertNotFound();

    // Studio-only preview handoff redeems ONCE into a session pass carried in X-Studio-Preview header.
    $studioPass = $this->postJson("/api/galleries/{$gallery->public_id}/studio-preview", ['token' => $studioHandoff])
        ->assertOk()
        ->json('pass');

    // Forwarding/reusing the handoff token fails with 404.
    $this->postJson("/api/galleries/{$gallery->public_id}/studio-preview", ['token' => $studioHandoff])->assertNotFound();

    // Passing the studio pass via ?preview= query string also fails (header-only, never URL-shareable).
    $this->getJson("/api/galleries/{$gallery->public_id}?preview={$studioPass}")->assertNotFound();
    $this->get("/api/galleries/{$gallery->public_id}/entwurf-bilder/{$key}?w=400&fmt=jpeg&preview={$studioPass}")->assertNotFound();

    // Signed-in studio session pass via X-Studio-Preview still opens expired gallery (read & draft image).
    $this->withHeader('X-Studio-Preview', $studioPass)
        ->getJson("/api/galleries/{$gallery->public_id}")
        ->assertOk()
        ->assertJsonPath('gallery.draft', true);
    $this->withHeader('X-Studio-Preview', $studioPass)
        ->get("/api/galleries/{$gallery->public_id}/entwurf-bilder/{$key}?w=400&fmt=jpeg")
        ->assertOk();

    $this->flushHeaders();

    // Guest read, image, pass, address, home, download offer, image download, zip part are all closed.
    $this->getJson("/api/galleries/{$gallery->public_id}")->assertNotFound();
    $this->withToken($viewPass)->getJson("/api/galleries/{$gallery->public_id}")->assertNotFound();
    $this->get("/api/gallery-versions/{$version->public_id}/images/{$key}?w=400&fmt=jpeg&pass={$imagePass}")->assertNotFound();
    $this->postJson("/api/galleries/{$gallery->public_id}/passwort", ['password' => 'anything'])->assertStatus(422);
    $this->getJson("/api/gallery-address/{$gallery->reference()}")->assertNotFound();
    $this->getJson("/api/gallery-address/{$gallery->public_id}")->assertNotFound();
    $this->getJson('/api/gallery-home')->assertOk()->assertJsonCount(0, 'galleries');
    $this->getJson("/api/gallery-home?adresse={$gallery->prefix}/{$gallery->slug}")
        ->assertOk()
        ->assertJsonPath('title', null);
    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", ['email' => 'anna@example.test', 'size' => 'web'])
        ->assertNotFound();
    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")->assertNotFound();
    $this->postJson("/api/galleries/{$gallery->public_id}/download/bild", ['key' => $key])->assertNotFound();

    app()->instance(S3Client::class, mockS3Client(new MockHandler([])));
    $signedPart = URL::temporarySignedRoute(
        'api.galleries.download.part',
        now()->addHour(),
        ['gallery' => $gallery->public_id, 'zipBuildPart' => $part->public_id, 'guestId' => $guest->identifier],
        absolute: false,
    );
    $this->get($signedPart)->assertNotFound();

    // Portal surface checks.
    useSurface(Surface::PORTAL);

    $this->get("/galerien/{$gallery->public_id}")->assertNotFound();
    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'anything'])
        ->assertRedirect()
        ->assertSessionHasErrors(['password' => __('gallery.password_wrong')]);
    $this->get("/galerie-bilder/{$version->public_id}/{$key}?w=400&fmt=jpeg")->assertNotFound();
    $this->get("/galerien/{$gallery->public_id}/download")->assertNotFound();

    // Portal client views & list mutations exclude/block expired galleries.
    $this->actingAs($contact, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen", ['name' => 'Album'])
        ->assertNotFound();

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$gallery->case->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('project.gallery', null));

    // Create a second booking so HomeController renders instead of redirecting.
    $second = ClientCase::factory()->create(['portal_visible' => true]);
    $second->attachContact($contact, CaseContactRole::Primary);

    $this->actingAs($contact, 'portal')
        ->get('/')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('galleries', 0));

    // Studio admin data & record surface expired state.
    useSurface(Surface::ADMIN);
    $staff = staffMember();

    $caseGallery = CaseGalleryData::fromModel($gallery);
    expect($caseGallery->state)->toBe('expired')
        ->and($caseGallery->inPortal)->toBeFalse();

    $this->actingAs($staff, 'staff')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('gallery.expired', true));
});

it('blocks expired prerelease galleries from reading and signup', function () {
    $gallery = Gallery::factory()->create([
        'prerelease_at' => now()->subDays(5),
        'expires_at' => now()->subDays(2),
    ]);

    expect($gallery->isInPrerelease())->toBeFalse();

    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$gallery->public_id}")->assertNotFound();
    $this->postJson("/api/galleries/{$gallery->public_id}/benachrichtigung", ['email' => 'gast@example.test'])->assertAccepted();
    expect(GalleryPrereleaseSignup::query()->where('gallery_id', $gallery->id)->count())->toBe(0);
});

it('opens an expired gallery again once the date is extended and never closes one without a date', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));

    [$expired, , , $key] = publishedExpiringGallery('2026-06-14');
    [$open] = publishedExpiringGallery(null);

    useSurface(Surface::API);

    $this->getJson("/api/galleries/{$expired->public_id}")->assertNotFound();
    $this->getJson("/api/galleries/{$open->public_id}")->assertOk();

    $expired->update(['expires_at' => '2026-06-20']);

    $linkPass = app(GalleryPreviewPass::class)->issue($expired->fresh(), GalleryPreviewPass::LINK_MINUTES);
    $this->getJson("/api/galleries/{$expired->public_id}")->assertOk();
    $this->getJson("/api/galleries/{$expired->public_id}?preview={$linkPass}")->assertOk();
    $this->getJson("/api/galleries/{$open->public_id}")->assertOk();
});
