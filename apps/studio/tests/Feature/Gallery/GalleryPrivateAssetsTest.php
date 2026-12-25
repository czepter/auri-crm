<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Actions\BuildGalleryZip;
use App\Gallery\Actions\SetAssetsPrivate;
use App\Gallery\Actions\StartZipBuild;
use App\Gallery\Jobs\BuildZip;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\PrivateAsset;
use App\Media\Enums\AssetStatus;
use App\Media\Enums\ZipBuildScope;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Models\User;
use App\Support\Surface;
use Aws\MockHandler;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

const SHOWN_KEY = 'galleries/p/shown.jpg';
const HIDDEN_KEY = 'galleries/p/hidden.jpg';

function privateGallery(): Gallery
{
    Storage::fake('media');
    $gallery = Gallery::factory()->for(ClientCase::factory()->create(['portal_visible' => true]), 'case')->create();
    $set = $gallery->sets()->first();
    $set->update(['access' => GallerySet::GUESTS]);

    $image = imagecreatetruecolor(20, 10);
    ob_start();
    imagejpeg($image);
    $bytes = ob_get_clean();

    foreach ([SHOWN_KEY, HIDDEN_KEY] as $key) {
        Asset::factory()->create([
            'gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => $key,
            'filename' => basename($key), 'status' => AssetStatus::Ready, 'byte_size' => strlen($bytes),
        ]);
        Storage::disk('media')->put($key, $bytes);
    }

    return tap($gallery->fresh())->publish()->fresh();
}

function privateClient(Gallery $gallery): Contact
{
    $contact = Contact::factory()->create();
    $gallery->case->attachContact($contact, CaseContactRole::Primary);

    return $contact;
}

function makePrivate(Gallery $gallery, string $key = HIDDEN_KEY): void
{
    app(SetAssetsPrivate::class)($gallery, [$key], true, User::factory()->create());
}

describe('guests', function () {
    it('are not shown a private image by the read api, the image routes or the single download', function () {
        $gallery = privateGallery();
        $version = $gallery->currentVersion;
        makePrivate($gallery);

        useSurface(Surface::API);
        $this->getJson("/api/galleries/{$gallery->public_id}")
            ->assertJsonCount(1, 'gallery.version.assets')
            ->assertJsonPath('gallery.version.assets.0.key', SHOWN_KEY);
        $this->get("/api/gallery-versions/{$version->public_id}/images/".SHOWN_KEY.'?w=400&fmt=jpeg')->assertOk();
        $this->get("/api/gallery-versions/{$version->public_id}/images/".HIDDEN_KEY.'?w=400&fmt=jpeg')->assertNotFound();

        useSurface(Surface::PORTAL);
        $this->get("/galerie-bilder/{$version->public_id}/".HIDDEN_KEY.'?w=400&fmt=jpeg')->assertNotFound();
        $this->get("/galerien/{$gallery->public_id}/download/bild?key=".urlencode(SHOWN_KEY))->assertOk();
        $this->get("/galerien/{$gallery->public_id}/download/bild?key=".urlencode(HIDDEN_KEY))->assertNotFound();
    });

    // AURIC-56: no count of hearts; the client's own lists show those.
    it('count only the comments on pictures they can see, and no hearts', function () {
        $gallery = privateGallery();
        $version = $gallery->currentVersion;
        foreach ([SHOWN_KEY, HIDDEN_KEY] as $key) {
            AssetFavorite::create(['gallery_version_id' => $version->id, 'asset_key' => $key, 'guest_identifier' => 'g-1']);
            AssetComment::create(['gallery_version_id' => $version->id, 'asset_key' => $key, 'guest_identifier' => 'g-1', 'body' => 'schön']);
        }
        $contact = privateClient($gallery);
        makePrivate($gallery);
        useSurface(Surface::PORTAL);

        test()->actingAs($contact, 'portal')->get("/galerien/{$gallery->public_id}")
            ->assertInertia(fn ($page) => $page->where('guests.comments', 1)->missing('guests.marks')->where('guests.visible', 1)->where('guests.total', 2)->has('assets', 2));
    });

    it('get their first picture as cover when the chosen one is private', function () {
        $gallery = privateGallery();
        $version = $gallery->currentVersion;
        $version->forceFill(['cover_key' => HIDDEN_KEY])->save();
        makePrivate($gallery);
        useSurface(Surface::API);

        $this->getJson("/api/galleries/{$gallery->public_id}")->assertJsonPath('gallery.cover.key', SHOWN_KEY);
    });
});

describe('the client', function () {
    beforeEach(fn () => useSurface(Surface::PORTAL));

    it('sees a private image, flagged, and previews what guests get', function () {
        $gallery = privateGallery();
        $contact = privateClient($gallery);
        test()->actingAs($contact, 'portal');
        makePrivate($gallery);

        $props = props("/galerien/{$gallery->public_id}");
        $assets = collect($props['assets'])->keyBy('key');
        expect($assets)->toHaveCount(2)
            ->and($assets[HIDDEN_KEY]['private'])->toBeTrue()
            ->and($assets[SHOWN_KEY]['private'])->toBeFalse()
            ->and($props['preview'])->toBeFalse();
        test()->get("/galerien/{$gallery->public_id}?vorschau=gaeste")->assertInertia(fn ($page) => $page
            ->has('assets', 1)
            ->where('assets.0.key', SHOWN_KEY)
            ->where('preview', true)
            ->where('guests', null)
            ->where('project', null));
        test()->get("/galerie-bilder/{$gallery->currentVersion->public_id}/".HIDDEN_KEY.'?w=400&fmt=jpeg')->assertOk();
    });

    it('marks, reports only what changed, stores who did it and undoes it', function () {
        $gallery = privateGallery();
        $contact = privateClient($gallery);
        test()->actingAs($contact, 'portal');
        $url = "/galerien/{$gallery->public_id}/privat";

        test()->postJson($url, ['keys' => [HIDDEN_KEY], 'private' => true])
            ->assertOk()->assertExactJson(['changed' => [HIDDEN_KEY], 'private' => [HIDDEN_KEY]]);
        $row = PrivateAsset::firstOrFail();
        expect($row->set_by)->toBe('client')->and($row->contact_id)->toBe($contact->id)->and($row->staff_id)->toBeNull();

        test()->postJson($url, ['keys' => [SHOWN_KEY, HIDDEN_KEY], 'private' => true])
            ->assertOk()->assertJsonPath('changed', [SHOWN_KEY])->assertJsonPath('private', [HIDDEN_KEY, SHOWN_KEY]);

        test()->postJson($url, ['keys' => [SHOWN_KEY], 'private' => false])
            ->assertOk()->assertExactJson(['changed' => [SHOWN_KEY], 'private' => [HIDDEN_KEY]]);
    });

    it('cannot mark a key the gallery does not have', function () {
        $gallery = privateGallery();
        test()->actingAs(privateClient($gallery), 'portal')
            ->postJson("/galerien/{$gallery->public_id}/privat", ['keys' => ['galleries/p/other.jpg'], 'private' => true])
            ->assertNotFound();
    });

    it('keeps the flag across a new version', function () {
        $gallery = privateGallery();
        makePrivate($gallery);
        $next = $gallery->fresh()->publish();

        expect($next->version)->toBe(2)->and($next->sees(HIDDEN_KEY, false))->toBeFalse()->and($next->sees(HIDDEN_KEY, true))->toBeTrue();
    });
});

it('refuses anyone but the client the endpoint', function () {
    $gallery = privateGallery();
    useSurface(Surface::PORTAL);

    test()->postJson("/galerien/{$gallery->public_id}/privat", ['keys' => [HIDDEN_KEY], 'private' => true])->assertNotFound();
    expect(PrivateAsset::count())->toBe(0);
});

it('takes a staff member as actor', function () {
    $gallery = privateGallery();
    $staff = User::factory()->create();

    $changed = app(SetAssetsPrivate::class)($gallery, [HIDDEN_KEY], true, $staff);

    $row = PrivateAsset::firstOrFail();
    expect($changed)->toBe([HIDDEN_KEY])->and($row->set_by)->toBe('studio')->and($row->staff_id)->toBe($staff->id);
});

it('shows the studio the flag', function () {
    $gallery = privateGallery();
    makePrivate($gallery);
    test()->actingAs(User::factory()->withMfa()->create(), 'staff');

    $assets = collect(props("/galerien/{$gallery->public_id}")['assets'])->keyBy('key');

    expect($assets[HIDDEN_KEY]['private'])->toBeTrue()->and($assets[SHOWN_KEY]['private'])->toBeFalse();
});

describe('archives', function () {
    function readyGuestBuild(Gallery $gallery): ZipBuild
    {
        $build = ZipBuild::factory()->for($gallery->currentVersion, 'galleryVersion')->create([
            'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Ready, 'guests' => true,
        ]);
        ZipBuildPart::factory()->for($build)->create(['part_number' => 1, 'byte_size' => 3]);

        return $build;
    }

    it('goes stale when an image turns private, and rebuilds on the next request', function () {
        Queue::fake();
        useSurface(Surface::PORTAL);
        $gallery = privateGallery();
        $build = readyGuestBuild($gallery);
        $url = URL::temporarySignedRoute('gallery.download.part', now()->addHour(), [
            'gallery' => $gallery->public_id, 'zipBuildPart' => $build->parts()->first()->public_id, 'guestId' => 'g-1',
        ]);
        app()->instance(S3Client::class, mockS3Client(new MockHandler([])));
        $clientBuild = ZipBuild::factory()->for($gallery->currentVersion, 'galleryVersion')->create(['status' => ZipBuildStatus::Ready, 'guests' => false, 'size' => ZipBuildSize::Web]);

        makePrivate($gallery);

        expect($build->fresh()->status)->toBe(ZipBuildStatus::Stale)->and($clientBuild->fresh()->status)->toBe(ZipBuildStatus::Ready);
        test()->get($url)->assertNotFound();

        app(StartZipBuild::class)($gallery->currentVersion, ZipBuildSize::Original, null, null, 24, true);

        $build->refresh();
        expect($build->status)->toBe(ZipBuildStatus::Building)->and($build->attempt)->not->toBeNull();
        Queue::assertPushed(BuildZip::class, fn (BuildZip $job) => $job->attempt === $build->attempt);
    });

    it('does not let a superseded attempt turn Ready', function () {
        $gallery = privateGallery();
        $build = ZipBuild::factory()->for($gallery->currentVersion, 'galleryVersion')->create([
            'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Building, 'guests' => true, 'attempt' => 'new',
        ]);
        app()->instance(S3Client::class, mockS3Client(new MockHandler([])));

        app(BuildGalleryZip::class)($build, attempt: 'old');

        expect($build->fresh()->status)->toBe(ZipBuildStatus::Building)->and($build->parts()->count())->toBe(0);
    });

    it('does not let a build running while the flag flips turn Ready', function () {
        $gallery = privateGallery();
        $build = ZipBuild::factory()->for($gallery->currentVersion, 'galleryVersion')->create([
            'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Building, 'guests' => true, 'attempt' => 'a1',
        ]);
        $captured = [];
        $aborted = [];
        app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));

        // Der Schalter fällt, während der Bau läuft.
        makePrivate($gallery);
        expect($build->fresh()->status)->toBe(ZipBuildStatus::Stale);

        app(BuildGalleryZip::class)($build, attempt: 'a1');

        expect($build->fresh()->status)->toBe(ZipBuildStatus::Stale)->and($build->parts()->count())->toBe(0);
    });

    it('packs a private image for the client and leaves it out for guests', function () {
        $gallery = privateGallery();
        makePrivate($gallery);
        $captured = [];
        $aborted = [];
        app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));

        $names = [];
        foreach ([false, true] as $guests) {
            $build = ZipBuild::factory()->for($gallery->currentVersion, 'galleryVersion')->create([
                'scope' => ZipBuildScope::All, 'size' => ZipBuildSize::Original, 'status' => ZipBuildStatus::Building, 'guests' => $guests, 'attempt' => 'x',
            ]);
            $captured = [];
            app(BuildGalleryZip::class)($build, attempt: 'x');
            $zip = assembledUpload($captured, array_key_first($captured));
            $names[$guests ? 'guest' : 'client'] = [str_contains($zip, 'shown.jpg'), str_contains($zip, 'hidden.jpg')];
            expect($build->fresh()->status)->toBe(ZipBuildStatus::Ready)
                ->and($build->parts()->first()->key)->toContain("/{$build->public_id}/x/part-1.zip");
        }

        expect($names['client'])->toBe([true, true])->and($names['guest'])->toBe([true, false]);
    });
});
