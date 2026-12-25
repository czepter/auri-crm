<?php

use App\Crm\Models\Contact;
use App\Gallery\Actions\IssueGalleryDownloadLink;
use App\Gallery\Jobs\BuildZip;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryDownloadLink;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\GalleryZipReady;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Media\Models\ZipBuildWaiter;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::API));

function downloadableGallery(?string $pin = null): GalleryVersion
{
    $gallery = Gallery::factory()->create();
    $pin === null || $gallery->rotateDownloadPin($pin);

    return GalleryVersion::factory()->for($gallery->fresh())->create();
}

/** @return array{ZipBuild, string, string} Bau, Token, Adresse des Links */
function mailedLink(GalleryVersion $version, string $email = 'anna@example.test', ZipBuildStatus $status = ZipBuildStatus::Ready): array
{
    $gallery = $version->gallery;
    $build = ZipBuild::factory()->for($version, 'galleryVersion')->create(['status' => $status, 'guests' => true]);
    ZipBuildPart::factory()->for($build)->create(['part_number' => 1]);
    $guest = confirmedGuest($gallery, $email)[0];
    $url = app(IssueGalleryDownloadLink::class)($gallery, $build, $guest);

    return [$build, str($url)->afterLast('/')->toString(), $url];
}

it('starts one build and remembers who waits for it', function () {
    Queue::fake();
    $gallery = downloadableGallery()->gallery;

    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", ['email' => 'Anna@Example.test', 'size' => 'web'])
        ->assertStatus(202);

    Queue::assertPushed(BuildZip::class, 1);
    expect(ZipBuildWaiter::sole()->guest->email)->toBe('anna@example.test')
        ->and(ZipBuild::sole()->guests)->toBeTrue();
});

it('mails at once when the archive already stands', function () {
    Notification::fake();
    $version = downloadableGallery();
    $gallery = $version->gallery;
    $build = ZipBuild::factory()->for($version, 'galleryVersion')->create(['status' => ZipBuildStatus::Ready, 'size' => ZipBuildSize::Web, 'guests' => true]);
    ZipBuildPart::factory()->for($build)->create(['part_number' => 1]);

    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", ['email' => 'anna@example.test', 'size' => 'web'])
        ->assertStatus(202);

    Notification::assertSentOnDemand(GalleryZipReady::class, fn ($mail, $channels, $notifiable) => $notifiable->routes['mail'] === 'anna@example.test');
    expect(GalleryDownloadLink::sole()->zip_build_id)->toBe($build->id)
        ->and($build->fresh()->status)->toBe(ZipBuildStatus::Ready);
});

it('wants the pin when the gallery has one', function () {
    Queue::fake();
    $gallery = downloadableGallery('4711')->gallery;
    $url = "/api/galleries/{$gallery->public_id}/download/link";

    $this->postJson($url, ['email' => 'anna@example.test', 'size' => 'web'])->assertStatus(422);
    $this->postJson($url, ['email' => 'anna@example.test', 'size' => 'web', 'pin' => '0000'])->assertStatus(422);
    Queue::assertNothingPushed();

    $this->postJson($url, ['email' => 'anna@example.test', 'size' => 'web', 'pin' => '4711'])->assertStatus(202);
});

it('refuses a size the gallery does not offer', function () {
    Queue::fake();
    $gallery = downloadableGallery()->gallery;
    $gallery->forceFill(['download_sizes' => ['web']])->save();

    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", ['email' => 'anna@example.test', 'size' => 'original'])
        ->assertStatus(422);
});

it('stops a fourth request for the same address within the hour', function () {
    Queue::fake();
    $gallery = downloadableGallery()->gallery;
    $url = "/api/galleries/{$gallery->public_id}/download/link";

    foreach (range(1, 3) as $ignored) {
        $this->postJson($url, ['email' => 'anna@example.test', 'size' => 'web'])->assertStatus(202);
    }

    $this->postJson($url, ['email' => 'Anna@example.test', 'size' => 'web'])->assertStatus(429);
    $this->postJson($url, ['email' => 'ben@example.test', 'size' => 'web'])->assertStatus(202);
});

it('lists the parts for the token alone, even on a locked gallery', function () {
    $version = downloadableGallery('4711');
    $gallery = $version->gallery;
    $gallery->rotateViewPassword('geheim');
    [, $token] = mailedLink($version);

    $path = $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")
        ->assertOk()
        ->assertJsonPath('size', 'original')
        ->assertJsonCount(1, 'parts')
        ->json('parts.0.path');

    expect($path)->toStartWith('/api/galleries/');

    $this->get($path.'x')->assertForbidden();
});

it('knows no expired, foreign or unfinished token', function () {
    $version = downloadableGallery();
    $gallery = $version->gallery;
    [, $token] = mailedLink($version);
    [, $unfinished] = mailedLink($version, 'ben@example.test', ZipBuildStatus::Building);
    $other = downloadableGallery()->gallery;

    Queue::fake();

    $this->getJson("/api/galleries/{$other->public_id}/download-mail/{$token}")->assertNotFound();
    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$unfinished}")->assertStatus(202)->assertJsonPath('state', 'preparing');
    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/unbekannt")->assertNotFound();

    $this->travel(GalleryDownloadLink::VALID_FOR_DAYS + 1)->days();

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")
        ->assertStatus(410)
        ->assertJsonPath('state', 'expired')
        ->assertJsonPath('again', $gallery->publicUrl().'/download')
        ->assertJsonPath('gallery.cover', null)
        ->assertJsonMissingPath('parts');
});

it('stops a part link once the pin was rotated', function () {
    $version = downloadableGallery('4711');
    $gallery = $version->gallery;
    [, $token] = mailedLink($version);

    $path = $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")->json('parts.0.path');

    $gallery->fresh()->rotateDownloadPin('0815');

    $this->get($path)->assertNotFound();
});

it('stops a part link once the view password was rotated', function () {
    $version = downloadableGallery();
    $gallery = $version->gallery;
    [, $token] = mailedLink($version);

    $path = $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")->json('parts.0.path');

    $gallery->fresh()->rotateViewPassword('neu');

    $this->get($path)->assertNotFound();
});

it('carries the cover for the backdrop, except for a locked gallery', function () {
    $version = downloadableGallery();
    $version->forceFill(['cover_key' => 'aa/cover.jpg', 'assets' => [['key' => 'aa/first.jpg'], ['key' => 'aa/cover.jpg']]])->save();
    $gallery = $version->gallery;
    [, $token] = mailedLink($version);
    $url = "/api/galleries/{$gallery->public_id}/download-mail/{$token}";

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('gallery.cover.key', 'aa/cover.jpg')
        ->assertJsonPath('gallery.cover.version', $version->public_id);

    // AURIC-130: ein Titelbild aus einem Set nur für Projekt-Kontakte steht hier nicht.
    $private = GallerySet::factory()->create(['gallery_id' => $gallery->id, 'name' => 'Familie', 'access' => GallerySet::INTERNAL]);
    $version->forceFill(['assets' => [['key' => 'aa/first.jpg'], ['key' => 'aa/cover.jpg', 'set_id' => $private->public_id]]])->save();

    $this->getJson($url)->assertOk()->assertJsonPath('gallery.cover.key', 'aa/first.jpg');

    $gallery->forceFill(['view_mode' => 'locked'])->save();

    $this->getJson($url)->assertOk()->assertJsonPath('gallery.cover', null);
});

/**
 * AURIC-348: ein Portal-Bau, nur für Projekt-Kontakte sichtbar, mit dem Link,
 * den NotifyZipWaiters dem Kontakt schickt.
 *
 * @return array{ZipBuild, string, Gallery}
 */
function portalLink(?GalleryList $list = null, ZipBuildStatus $status = ZipBuildStatus::Ready): array
{
    $gallery = $list?->gallery ?? Gallery::factory()->create();
    $family = GallerySet::factory()->create(['gallery_id' => $gallery->id, 'name' => 'Familie', 'access' => GallerySet::INTERNAL]);
    $version = GalleryVersion::factory()->for($gallery)->create(['assets' => [
        ['key' => 'aa/one.jpg', 'set_id' => $family->public_id],
        ['key' => 'aa/two.jpg', 'set_id' => $family->public_id],
    ]]);
    $build = ZipBuild::factory()->for($version, 'galleryVersion')->create([
        'status' => $status, 'guests' => false, 'gallery_list_id' => $list?->id, 'scope' => $list === null ? 'all' : 'list',
    ]);
    ZipBuildPart::factory()->for($build)->create(['part_number' => 1]);
    $url = app(IssueGalleryDownloadLink::class)($gallery, $build, GalleryGuest::forGallery($gallery, 'anna@example.test'));

    expect($url)->toStartWith($gallery->publicUrl().'/download/');

    return [$build, str($url)->afterLast('/')->toString(), $gallery];
}

it('opens a portal build from the mail without a sign-in, counting what the contact sees', function () {
    [, $token, $gallery] = portalLink();

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")
        ->assertOk()
        ->assertJsonPath('state', 'ready')
        ->assertJsonPath('gallery.count', 2)
        ->assertJsonCount(1, 'parts')
        ->assertJsonPath('expiresAt', GalleryDownloadLink::sole()->expires_at->toIso8601String());

    expect(auth('portal')->check())->toBeFalse();
});

it('binds the token to its own selection and gallery', function () {
    $gallery = Gallery::factory()->create();
    $contact = Contact::factory()->create();
    $parents = GalleryList::create(['gallery_id' => $gallery->id, 'contact_id' => $contact->id, 'name' => 'Für die Eltern']);
    GalleryListItem::create(['gallery_list_id' => $parents->id, 'asset_key' => 'aa/one.jpg']);
    [$build, $token] = portalLink($parents);
    $other = downloadableGallery()->gallery;

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")
        ->assertOk()
        ->assertJsonPath('list', 'Für die Eltern')
        ->assertJsonPath('gallery.count', 1)
        ->assertJsonPath('parts.0.path', fn (string $path) => str_contains($path, $build->parts()->sole()->public_id));

    $this->getJson("/api/galleries/{$other->public_id}/download-mail/{$token}")->assertNotFound();
    $this->getJson("/api/galleries/{$other->slug}/download-mail/{$token}")->assertNotFound();
});

it('sends an expired portal link back to the portal to ask again', function () {
    [, $token, $gallery] = portalLink();

    $this->travel(GalleryDownloadLink::VALID_FOR_DAYS)->days();

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")
        ->assertStatus(410)
        ->assertJsonPath('again', rtrim((string) config('portal.url'), '/')."/galerien/{$gallery->public_id}/download");
});

it('works until the last day and rebuilds the same selection when the archive is gone', function () {
    Queue::fake();
    [$build, $token, $gallery] = portalLink();

    $this->travelTo(now()->addDays(GalleryDownloadLink::VALID_FOR_DAYS)->subMinute());
    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")->assertOk();

    $build->forceFill(['status' => ZipBuildStatus::Stale])->save();

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")
        ->assertStatus(202)
        ->assertJsonPath('state', 'preparing');

    Queue::assertPushed(BuildZip::class, 1);
    expect(ZipBuild::sole()->status)->toBe(ZipBuildStatus::Building)
        ->and(ZipBuildWaiter::sole()->guest->email)->toBe('anna@example.test');
});

it('opens nothing once the gallery is withdrawn, expired, unpaid or re-locked', function (Closure $close, int $status) {
    [, $token, $gallery] = portalLink();

    $close($gallery->fresh());

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")->assertStatus($status);
})->with([
    'withdrawn' => [fn (Gallery $g) => $g->forceFill(['unpublished_at' => now()])->save(), 404],
    'expired' => [fn (Gallery $g) => $g->forceFill(['expires_at' => now()->subDay()])->save(), 404],
    'downloads off' => [fn (Gallery $g) => $g->forceFill(['download_rule' => 'off'])->save(), 403],
    'unpaid' => [fn (Gallery $g) => $g->forceFill(['download_rule' => 'after_payment'])->save(), 403],
    'pin rotated' => [fn (Gallery $g) => $g->rotateDownloadPin('4711'), 404],
    'password rotated' => [fn (Gallery $g) => $g->rotateViewPassword('neu'), 404],
    'size withdrawn' => [fn (Gallery $g) => $g->forceFill(['download_sizes' => ['web']])->save(), 404],
]);

it('forgets the link of an erased contact', function () {
    [, $token, $gallery] = portalLink();
    $contact = Contact::factory()->create(['email' => 'Anna@example.test']);

    app(EraseContactDsgvo::class)($contact);

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$token}")->assertNotFound();
    expect(GalleryDownloadLink::count())->toBe(0);
});
