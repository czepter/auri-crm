<?php

use App\Automation\Actions\DraftAlbumSelectionReminders;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Crm\Actions\MergeContacts;
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Task;
use App\Crm\Models\Voucher;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Gallery\Actions\BuildGalleryZip;
use App\Gallery\Actions\DeleteGallery;
use App\Gallery\Actions\ReopenGalleryList;
use App\Gallery\Actions\SendGalleryList;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryVersion;
use App\Media\Enums\AssetStatus;
use App\Media\Enums\ZipBuildSize;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Models\StudioSettings;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use App\Support\Surface;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

/**
 * @param  list<string>  $filenames
 * @return array{0: Gallery, 1: Contact, 2: Contact, 3: ClientCase, 4: list<Asset>}
 */
function coupleGallery821(array $attributes = [], array $filenames = ['IMG_0001.jpg', 'IMG_0002.jpg', 'IMG_0003.jpg']): array
{
    static $seq = 0;
    $seq++;

    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Lena & Jonas']);
    $primary = Contact::factory()->create(['name' => 'Lena Beispiel', 'email' => "lena-rev-{$seq}@example.test"]);
    $partner = Contact::factory()->create(['name' => 'Jonas Beispiel', 'email' => "jonas-rev-{$seq}@example.test"]);
    $case->attachContact($primary, CaseContactRole::Primary);
    $case->attachContact($partner, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'title' => 'Lena & Jonas',
        'album_limit' => 20,
        ...$attributes,
    ]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();

    $assets = [];
    foreach ($filenames as $index => $filename) {
        $key = "originals/rev821-{$gallery->public_id}-{$index}/{$filename}";
        $assets[] = Asset::factory()->create([
            'gallery_id' => $gallery->id,
            'gallery_set_id' => $set->id,
            'key' => $key,
            'filename' => $filename,
            'status' => AssetStatus::Ready,
            'byte_size' => 1024,
        ]);
    }

    $gallery->fresh()->publish();

    return [$gallery->fresh(), $primary, $partner, $case, $assets];
}

it('K1 locks the album selection for both partners once either sends and shares one album list per gallery', function () {
    [$gallery, $primary, $partner, , $assets] = coupleGallery821();

    useSurface(Surface::PORTAL);

    // Contact 1 starts picking on the album list.
    $this->actingAs($primary, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[0]->key])
        ->assertRedirect();

    // Partner 2 sees the shared album list and adds a second photo without creating a second is_album row.
    $partnerProps = $this->actingAs($partner, 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($partnerProps['album']['count'])->toBe(1)
        ->and($partnerProps['album']['locked'])->toBeFalse();

    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[1]->key])
        ->assertRedirect();

    expect(GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->count())->toBe(1);

    $album = GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->sole();
    expect($album->items()->pluck('asset_key')->all())->toEqualCanonicalizing([$assets[0]->key, $assets[1]->key]);

    // Contact 1 sends the album selection.
    $this->actingAs($primary, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Leinen Sand'])
        ->assertRedirect();

    // Partner 2 immediately sees locked=true and is blocked on every album write path.
    $partnerLockedProps = $this->actingAs($partner, 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($partnerLockedProps['album']['status'])->toBe('sent')
        ->and($partnerLockedProps['album']['locked'])->toBeTrue();

    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[2]->key])
        ->assertStatus(409);
    $this->actingAs($partner, 'portal')
        ->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}/bild", ['key' => $assets[0]->key, 'on' => false])
        ->assertStatus(409);
    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Zweiter Versuch'])
        ->assertStatus(409);

    expect(GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->count())->toBe(1)
        ->and(Task::query()->where('gallery_list_id', $album->id)->count())->toBe(1)
        ->and(WorkflowEvent::query()->where('type', WorkflowEventType::AlbumOrdered)->count())->toBe(1)
        ->and($album->fresh()->submitted_note)->toBe('Leinen Sand');

    // Studio accepts -> still locked for Partner 2.
    useSurface(Surface::ADMIN);
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/uebernehmen")
        ->assertRedirect();

    useSurface(Surface::PORTAL);
    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[2]->key])
        ->assertStatus(409);

    // Only studio can reopen -> afterwards both partners can edit again.
    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/freigeben")
        ->assertRedirect();

    useSurface(Surface::PORTAL);
    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[2]->key])
        ->assertRedirect();

    expect($album->fresh()->items()->pluck('asset_key')->all())
        ->toEqualCanonicalizing([$assets[0]->key, $assets[1]->key, $assets[2]->key]);
});

it('K1-legacy preserves two existing legacy is_album lists without deleting or merging them and enforces couple lock', function () {
    [$gallery, $primary, $partner, , $assets] = coupleGallery821();

    $listA = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $primary->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listA->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    $listB = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $partner->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listB->id, 'asset_key' => $assets[1]->key, 'position' => 1]);

    useSurface(Surface::PORTAL);

    // Contact 1 sends legacy list A.
    $this->actingAs($primary, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Liste A'])
        ->assertRedirect();

    // Neither legacy list was deleted or merged.
    expect(GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->count())->toBe(2)
        ->and($listA->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[0]->key])
        ->and($listB->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[1]->key]);

    // Partner 2 sees the gallery's locked album and cannot edit either list or re-send.
    $partnerProps = $this->actingAs($partner, 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($partnerProps['album']['status'])->toBe('sent')
        ->and($partnerProps['album']['locked'])->toBeTrue();

    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[2]->key])
        ->assertStatus(409);
    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$listB->public_id}/bild", ['key' => $assets[2]->key])
        ->assertStatus(409);
    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$listA->public_id}/bild", ['key' => $assets[2]->key])
        ->assertStatus(409);
    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Liste B'])
        ->assertStatus(409);

    // Even if both legacy lists were already marked sent before deploy, studio reopening unlocks both without deleting/merging.
    $listB->update(['sent_at' => now(), 'sent_by_contact_id' => $partner->id]);

    useSurface(Surface::ADMIN);
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$listA->public_id}/freigeben")
        ->assertRedirect();

    expect($listA->fresh()->isLocked())->toBeFalse()
        ->and($listB->fresh()->isLocked())->toBeFalse()
        ->and(GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->count())->toBe(2);
});

it('H1 rejects concurrent SendGalleryList on stale loaded instances without duplicating tasks or overwriting note', function () {
    [$gallery, $primary, , , $assets] = coupleGallery821();

    $album = GalleryList::albumFor($gallery, $primary);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    // Simulate two concurrent requests loading the same draft instance before either commits.
    $first = GalleryList::query()->with(['gallery', 'items'])->findOrFail($album->id);
    $second = GalleryList::query()->with(['gallery', 'items'])->findOrFail($album->id);

    $send = app(SendGalleryList::class);
    $send($first, $primary, 'Erste Notiz');

    expect(fn () => $send($second, $primary, 'Zweite Notiz'))
        ->toThrow(HttpException::class);

    expect($album->fresh()->submitted_note)->toBe('Erste Notiz')
        ->and(Task::query()->where('gallery_list_id', $album->id)->count())->toBe(1)
        ->and(WorkflowEvent::query()->where('type', WorkflowEventType::AlbumOrdered)->count())->toBe(1);
});

it('H2 removes only gallery-anchored reminder drafts on DeleteGallery and EraseContactDsgvo', function () {
    // 1) DeleteGallery removes AwaitingApproval gallery draft, preserves Sent historical run.
    [$gallery1, $primary1] = coupleGallery821(['album_reminder_after_days' => 7]);
    GalleryVersion::query()->where('gallery_id', $gallery1->id)->update(['published_at' => now()->subDays(10)]);

    expect(app(DraftAlbumSelectionReminders::class)())->toBe(1);
    $draftRun = AutomationRun::query()->where('anchorable_id', $gallery1->id)->sole();

    $sentRun = AutomationRun::query()->create([
        'anchorable_type' => Gallery::class,
        'anchorable_id' => $gallery1->id,
        'idempotency_key' => hash('sha256', "historical-sent-{$gallery1->id}"),
        'fired_at' => now()->subDays(2),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Historisch gesendet',
        'body' => 'Bereits versendet',
        'contact_ids' => [$primary1->id],
    ]);

    Storage::fake('documents');
    Storage::fake('media');
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    app(DeleteGallery::class)($gallery1, $admin);

    expect(AutomationRun::query()->whereKey($draftRun->id)->exists())->toBeFalse()
        ->and(AutomationRun::query()->whereKey($sentRun->id)->exists())->toBeTrue();

    // 2) Sole-contact DSGVO erasure removes gallery reminder draft.
    $soleCase = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Klara Allein']);
    $soleContact = Contact::factory()->create(['name' => 'Klara Allein', 'email' => 'klara.allein@example.test']);
    $soleCase->attachContact($soleContact, CaseContactRole::Primary);
    $soleGallery = Gallery::factory()->for($soleCase, 'case')->create([
        'title' => 'Klara Allein',
        'album_limit' => 20,
        'album_reminder_after_days' => 7,
    ]);
    $set = GallerySet::query()->where('gallery_id', $soleGallery->id)->firstOrFail();
    Asset::factory()->create([
        'gallery_id' => $soleGallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/sole/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $soleGallery->fresh()->publish();
    GalleryVersion::query()->where('gallery_id', $soleGallery->id)->update(['published_at' => now()->subDays(10)]);

    expect(app(DraftAlbumSelectionReminders::class)())->toBe(1);
    $soleDraft = AutomationRun::query()->where('anchorable_id', $soleGallery->id)->sole();

    app(EraseContactDsgvo::class)($soleContact, $admin);

    expect(AutomationRun::query()->whereKey($soleDraft->id)->exists())->toBeFalse()
        ->and(AutomationRun::awaitingFor($admin)->contains('id', $soleDraft->id))->toBeFalse();

    // 3) Shared-project DSGVO erasure removes gallery draft naming/addressed to the erased primary contact.
    [$sharedGallery, $sharedPrimary] = coupleGallery821(['album_reminder_after_days' => 7]);
    GalleryVersion::query()->where('gallery_id', $sharedGallery->id)->update(['published_at' => now()->subDays(10)]);

    expect(app(DraftAlbumSelectionReminders::class)())->toBe(1);
    $sharedDraft = AutomationRun::query()->where('anchorable_id', $sharedGallery->id)->sole();

    app(EraseContactDsgvo::class)($sharedPrimary, $admin);

    expect(AutomationRun::query()->whereKey($sharedDraft->id)->exists())->toBeFalse()
        ->and(AutomationRun::awaitingFor($admin)->contains('id', $sharedDraft->id))->toBeFalse();
});

it('M1 rejects sending an empty album selection with 422 and keeps it unlocked', function () {
    [$gallery, $primary] = coupleGallery821();

    useSurface(Surface::PORTAL);
    $this->actingAs($primary, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Leer'])
        ->assertStatus(422);

    $album = GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->first();
    expect($album?->isLocked() ?? false)->toBeFalse()
        ->and(Task::query()->count())->toBe(0);
});

it('M2 hides studio-built original album ZIP from portal download page when download_sizes excludes original', function () {
    [$gallery, $primary, , , $assets] = coupleGallery821(['download_sizes' => ['web']]);

    $album = GalleryList::albumFor($gallery, $primary);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    Storage::fake('media');
    Storage::disk('media')->put($assets[0]->key, str_repeat('a', 1024));
    $captured = [];
    $aborted = [];
    app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));

    useSurface(Surface::ADMIN);
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/download")
        ->assertRedirect();

    $build = ZipBuild::query()->where('gallery_list_id', $album->id)->sole();
    app(BuildGalleryZip::class)($build, attempt: $build->attempt);

    useSurface(Surface::PORTAL);
    $props = $this->actingAs($primary, 'portal')
        ->get("/galerien/{$gallery->public_id}/download")
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($props['builds'])->where('size', ZipBuildSize::Original->value)->count())->toBe(0);
});

it('M3 enforces reminder preconditions and hides/blocks stale album reminder drafts once sent or closed', function () {
    // 1) portal_visible = false -> no draft.
    [$hiddenGallery, , , $hiddenCase] = coupleGallery821(['album_reminder_after_days' => 7]);
    $hiddenCase->update(['portal_visible' => false]);
    GalleryVersion::query()->where('gallery_id', $hiddenGallery->id)->update(['published_at' => now()->subDays(10)]);

    // 2) client favorites disabled -> no draft.
    [$noFavGallery] = coupleGallery821([
        'album_reminder_after_days' => 7,
        'permissions' => [
            'client' => ['downloads' => true, 'favorites' => false, 'comments' => true, 'hide' => true, 'share' => true],
            'guest' => ['downloads' => false, 'favorites' => false, 'comments' => false, 'share' => false],
        ],
    ]);
    GalleryVersion::query()->where('gallery_id', $noFavGallery->id)->update(['published_at' => now()->subDays(10)]);

    // 3) primary contact portal_access_revoked_at set -> no draft.
    [$revokedGallery, $revokedPrimary] = coupleGallery821(['album_reminder_after_days' => 7]);
    $revokedPrimary->forceFill(['portal_access_revoked_at' => now()])->save();
    GalleryVersion::query()->where('gallery_id', $revokedGallery->id)->update(['published_at' => now()->subDays(10)]);

    expect(app(DraftAlbumSelectionReminders::class)())->toBe(0);

    // 4) portal_maintenance_enabled -> no draft even for eligible gallery.
    [$eligibleGallery, $eligiblePrimary, , , $assets] = coupleGallery821(['album_reminder_after_days' => 7]);
    GalleryVersion::query()->where('gallery_id', $eligibleGallery->id)->update(['published_at' => now()->subDays(10)]);

    $settings = StudioSettings::current();
    $settings->forceFill(['portal_maintenance_enabled' => true])->save();
    StudioSettings::forgetCurrent();
    expect(app(DraftAlbumSelectionReminders::class)())->toBe(0);

    $settings->forceFill(['portal_maintenance_enabled' => false])->save();
    StudioSettings::forgetCurrent();
    expect(app(DraftAlbumSelectionReminders::class)())->toBe(1);

    $run = AutomationRun::query()->where('anchorable_id', $eligibleGallery->id)->sole();
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    expect(AutomationRun::awaitingFor($admin)->contains('id', $run->id))->toBeTrue();

    // 5) Once the couple sends their album, the open reminder draft disappears and cannot be sent.
    $album = GalleryList::albumFor($eligibleGallery, $eligiblePrimary);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[0]->key, 'position' => 1]);
    app(SendGalleryList::class)($album, $eligiblePrimary);

    expect(AutomationRun::awaitingFor($admin)->contains('id', $run->id))->toBeFalse();

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$run->public_id}/versenden", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte wählen',
        ])
        ->assertForbidden();
});

it('M4 enforces studio role, assignment, cross-gallery and cross-tenant boundaries on all new admin routes', function () {
    [$gallery, $primary, , $case, $assets] = coupleGallery821();
    $album = GalleryList::albumFor($gallery, $primary);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[0]->key, 'position' => 1]);
    app(SendGalleryList::class)($album, $primary);

    Storage::fake('media');
    Storage::disk('media')->put($assets[0]->key, str_repeat('a', 1024));
    $captured = [];
    $aborted = [];
    app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));

    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $manager = User::factory()->withMfa()->create(['role' => StaffRole::Manager]);
    $reader = User::factory()->withMfa()->create(['role' => StaffRole::Reader]);
    $unassignedContributor = User::factory()->withMfa()->create(['role' => StaffRole::Contributor]);

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/download")
        ->assertRedirect();
    $build = ZipBuild::query()->where('gallery_list_id', $album->id)->sole();
    app(BuildGalleryZip::class)($build, attempt: $build->attempt);
    $part = $build->parts()->sole();
    Storage::disk('media')->put($part->key, 'zip-bytes');

    // Manager is allowed on auswahl, dateinamen.txt, download, download/{part}.
    $this->actingAs($manager, 'staff')->get("/galerien/{$gallery->public_id}/auswahl")->assertOk();
    $this->actingAs($manager, 'staff')->get("/galerien/{$gallery->public_id}/listen/{$album->public_id}/dateinamen.txt")->assertOk();

    // Reader and unassigned Contributor are forbidden on all 5 routes.
    foreach ([$reader, $unassignedContributor] as $denied) {
        $this->actingAs($denied, 'staff')->get("/galerien/{$gallery->public_id}/auswahl")->assertForbidden();
        $this->actingAs($denied, 'staff')->get("/galerien/{$gallery->public_id}/listen/{$album->public_id}/dateinamen.txt")->assertForbidden();
        $this->actingAs($denied, 'staff')->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/download")->assertForbidden();
        $this->actingAs($denied, 'staff')->get("/galerien/{$gallery->public_id}/listen/{$album->public_id}/download/{$part->public_id}")->assertForbidden();
        $this->actingAs($denied, 'staff')->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/freigeben")->assertForbidden();
    }

    // Foreign gallery/list/part mismatch returns 404.
    [$otherGallery, $otherPrimary, , , $otherAssets] = coupleGallery821();
    $otherAlbum = GalleryList::albumFor($otherGallery, $otherPrimary);
    GalleryListItem::create(['gallery_list_id' => $otherAlbum->id, 'asset_key' => $otherAssets[0]->key, 'position' => 1]);

    $this->actingAs($admin, 'staff')
        ->get("/galerien/{$otherGallery->public_id}/listen/{$album->public_id}/dateinamen.txt")
        ->assertNotFound();
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$otherGallery->public_id}/listen/{$album->public_id}/download")
        ->assertNotFound();
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$otherGallery->public_id}/listen/{$album->public_id}/freigeben")
        ->assertNotFound();
    $this->actingAs($admin, 'staff')
        ->get("/galerien/{$otherGallery->public_id}/listen/{$otherAlbum->public_id}/download/{$part->public_id}")
        ->assertNotFound();

    // Cross-tenant gallery & album list return 404 on every new admin route.
    $foreignTenant = '00000000-0000-4000-8000-00000000dead';
    $foreignGalleryPublicId = Str::lower(Str::random(24));
    $foreignGalleryId = DB::table('galleries')->insertGetId([
        'tenant_id' => $foreignTenant,
        'public_id' => $foreignGalleryPublicId,
        'title' => 'Fremder Mandant',
        'prefix' => 'fremd-821',
        'slug' => 'fremd-821',
        'is_external' => false,
        'listed_on_home' => false,
        'home_pinned' => false,
        'downloads_enabled' => true,
        'lists_enabled' => true,
        'comments_enabled' => true,
        'requires_verified_email' => false,
        'intro_enabled' => false,
        'view_mode' => 'none',
        'download_rule' => 'open',
        'download_sizes' => json_encode(['original', 'web']),
        'expiry_reminder' => false,
        'view_password_version' => 1,
        'download_pin_version' => 1,
        'email_verification_version' => 1,
        'preview_pass_version' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $foreignListPublicId = Str::lower(Str::random(24));
    DB::table('gallery_lists')->insert([
        'tenant_id' => $foreignTenant,
        'public_id' => $foreignListPublicId,
        'gallery_id' => $foreignGalleryId,
        'contact_id' => $primary->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
        'sent_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($admin, 'staff')->get("/galerien/{$foreignGalleryPublicId}/auswahl")->assertNotFound();
    $this->actingAs($admin, 'staff')->get("/galerien/{$foreignGalleryPublicId}/listen/{$foreignListPublicId}/dateinamen.txt")->assertNotFound();
    $this->actingAs($admin, 'staff')->post("/galerien/{$foreignGalleryPublicId}/listen/{$foreignListPublicId}/download")->assertNotFound();
    $this->actingAs($admin, 'staff')->post("/galerien/{$foreignGalleryPublicId}/listen/{$foreignListPublicId}/freigeben")->assertNotFound();
});

it('N2 closes open album-sent tasks when reopening so re-sending creates only one open task', function () {
    [$gallery, $primary, , , $assets] = coupleGallery821();

    $album = GalleryList::albumFor($gallery, $primary);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    app(SendGalleryList::class)($album, $primary, 'Bitte Leineneinband');
    expect(Task::query()->where('gallery_list_id', $album->id)->whereNull('completed_at')->count())->toBe(1);

    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    app(ReopenGalleryList::class)($album->fresh(), $admin);

    expect(Task::query()->where('gallery_list_id', $album->id)->whereNull('completed_at')->count())->toBe(0);

    app(SendGalleryList::class)($album->fresh(), $primary, 'Bitte Leineneinband');
    expect(Task::query()->where('gallery_list_id', $album->id)->whereNull('completed_at')->count())->toBe(1);
});

it('H-Neu-1 preserves shared album list, items and lock on DSGVO erasure of either partner while scrubbing erased PII', function (string $erasedRole, string $state, bool $fullDsgvo) {
    [$gallery, $primary, $partner, $case, $assets] = coupleGallery821();
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    // Primary creates the shared album list; Partner also adds an image.
    $album = GalleryList::albumFor($gallery, $primary);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[0]->key, 'position' => 1]);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[1]->key, 'position' => 2]);

    $sender = $erasedRole === 'primary' ? $partner : $primary;
    $senderNote = $erasedRole === 'primary' ? 'Notiz von Partner' : 'Notiz von Primary';

    if (in_array($state, ['sent_by_erased', 'accepted_by_erased', 'reopened'], true)) {
        $erasedContact = $erasedRole === 'primary' ? $primary : $partner;
        $erasedNote = $erasedRole === 'primary' ? 'Notiz von Lena Beispiel' : 'Notiz von Jonas Beispiel';
        app(SendGalleryList::class)($album->fresh(), $erasedContact, $erasedNote);
        if ($state === 'accepted_by_erased') {
            $album->fresh()->update(['accepted_at' => now(), 'accepted_by_user_id' => $admin->id]);
        }
        if ($state === 'reopened') {
            app(ReopenGalleryList::class)($album->fresh(), $admin);
        }
    } elseif ($state === 'sent_by_remaining') {
        app(SendGalleryList::class)($album->fresh(), $sender, $senderNote);
    } elseif ($state === 'accepted_by_remaining') {
        app(SendGalleryList::class)($album->fresh(), $sender, $senderNote);
        $album->fresh()->update(['accepted_at' => now(), 'accepted_by_user_id' => $admin->id]);
    }

    $erased = $erasedRole === 'primary' ? $primary : $partner;
    $remaining = $erasedRole === 'primary' ? $partner : $primary;
    $policy = $fullDsgvo ? RetentionPolicyData::everything() : RetentionPolicyData::fromStored(['name']);

    app(EraseContactDsgvo::class)($erased, $admin, $policy);

    $surviving = GalleryList::query()->whereKey($album->id)->first();
    expect($surviving)->not->toBeNull()
        ->and($surviving->is_album)->toBeTrue()
        ->and($surviving->contact_id)->toBe($remaining->id)
        ->and($surviving->items()->pluck('asset_key')->all())->toEqualCanonicalizing([$assets[0]->key, $assets[1]->key]);

    $expectLocked = in_array($state, ['sent_by_erased', 'accepted_by_erased', 'sent_by_remaining', 'accepted_by_remaining'], true);
    expect($gallery->fresh()->hasLockedAlbum())->toBe($expectLocked)
        ->and($surviving->isLocked())->toBe($expectLocked);

    if (in_array($state, ['sent_by_erased', 'accepted_by_erased', 'reopened'], true)) {
        expect($surviving->sent_by_contact_id)->toBeNull()
            ->and($surviving->submitted_note)->toBeNull();
    } elseif (in_array($state, ['sent_by_remaining', 'accepted_by_remaining'], true)) {
        expect($surviving->sent_by_contact_id)->toBe($remaining->id)
            ->and($surviving->submitted_note)->toBe($senderNote);
    }

    // Remaining partner still sees the surviving list in the portal (and lock if locked).
    useSurface(Surface::PORTAL);
    $props = $this->actingAs($remaining->fresh(), 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['album']['count'])->toBe(2)
        ->and($props['album']['locked'])->toBe($expectLocked);
})->with([
    'primary erased, draft, full DSGVO' => ['primary', 'draft', true],
    'primary erased, sent by remaining, full DSGVO' => ['primary', 'sent_by_remaining', true],
    'primary erased, accepted by remaining, full DSGVO' => ['primary', 'accepted_by_remaining', true],
    'primary erased, sent by erased, full DSGVO' => ['primary', 'sent_by_erased', true],
    'primary erased, accepted by erased, full DSGVO' => ['primary', 'accepted_by_erased', true],
    'primary erased, reopened, full DSGVO' => ['primary', 'reopened', true],
    'primary erased, sent by remaining, name-only retention' => ['primary', 'sent_by_remaining', false],
    'partner erased, sent by erased, full DSGVO' => ['partner', 'sent_by_erased', true],
    'partner erased, accepted by remaining, full DSGVO' => ['partner', 'accepted_by_remaining', true],
    'partner erased, reopened with erased name in note, full DSGVO' => ['partner', 'reopened', true],
    'partner erased, draft, name-only retention' => ['partner', 'draft', false],
]);

it('H-Neu-1-legacy preserves locked legacy album list when erasing its owner on a shared project with two legacy album lists', function () {
    [$gallery, $primary, $partner, , $assets] = coupleGallery821();
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $listA = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $primary->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listA->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    $listB = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $partner->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listB->id, 'asset_key' => $assets[1]->key, 'position' => 1]);

    app(SendGalleryList::class)($listA, $primary, 'Notiz von Primary');

    app(EraseContactDsgvo::class)($primary, $admin, RetentionPolicyData::everything());

    expect(GalleryList::query()->whereKey($listA->id)->exists())->toBeTrue()
        ->and($listA->fresh()->contact_id)->toBe($partner->id)
        ->and($listA->fresh()->sent_by_contact_id)->toBeNull()
        ->and($listA->fresh()->submitted_note)->toBeNull()
        ->and($listA->fresh()->isLocked())->toBeTrue()
        ->and($listA->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[0]->key])
        ->and($gallery->fresh()->hasLockedAlbum())->toBeTrue()
        ->and($listB->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[1]->key]);
});

it('M-Neu-1 removes orphaned album reminder drafts during partial retention bulk gallery deletion without touching sent runs', function () {
    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Solo Aufbewahrung']);
    $contact = Contact::factory()->create(['name' => 'Solo Person', 'email' => 'solo-ret@example.test']);
    $case->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'title' => 'Solo Aufbewahrung',
        'album_limit' => 20,
        'album_reminder_after_days' => 7,
    ]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/ret/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $gallery->fresh()->publish();
    GalleryVersion::query()->where('gallery_id', $gallery->id)->update(['published_at' => now()->subDays(10)]);

    expect(app(DraftAlbumSelectionReminders::class)())->toBe(1);
    $draftRun = AutomationRun::query()->where('anchorable_id', $gallery->id)->sole();

    $sentRun = AutomationRun::query()->create([
        'anchorable_type' => Gallery::class,
        'anchorable_id' => $gallery->id,
        'idempotency_key' => hash('sha256', "ret-sent-{$gallery->id}"),
        'fired_at' => now()->subDays(3),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Bereits gesendet',
        'body' => 'Historie',
        'contact_ids' => [$contact->id],
    ]);

    Storage::fake('media');
    Storage::fake('documents');
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    app(EraseContactDsgvo::class)($contact, $admin, RetentionPolicyData::fromStored(['galleries']));

    expect(Gallery::query()->whereKey($gallery->id)->exists())->toBeFalse()
        ->and(AutomationRun::query()->whereKey($draftRun->id)->exists())->toBeFalse()
        ->and(AutomationRun::awaitingFor($admin)->contains('id', $draftRun->id))->toBeFalse()
        ->and(AutomationRun::query()->whereKey($sentRun->id)->exists())->toBeTrue();
});

it('N-Neu-1 keeps studio and both partners on the reopened second legacy album list without deleting or merging the first', function () {
    [$gallery, $primary, $partner, , $assets] = coupleGallery821();
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $listA = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $primary->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listA->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    $listB = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $partner->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listB->id, 'asset_key' => $assets[1]->key, 'position' => 1]);
    GalleryListItem::create(['gallery_list_id' => $listB->id, 'asset_key' => $assets[2]->key, 'position' => 2]);

    // Partner sends legacy list B (higher id than list A).
    useSurface(Surface::PORTAL);
    $this->actingAs($partner, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Von Liste B'])
        ->assertRedirect();

    expect(GalleryList::activeAlbumFor($gallery)->id)->toBe($listB->id);

    // Studio reopens list B.
    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$listB->public_id}/freigeben")
        ->assertRedirect();

    // Studio and BOTH partners continue to see list B; list A stays untouched (neither deleted nor merged).
    expect(GalleryList::activeAlbumFor($gallery)->id)->toBe($listB->id)
        ->and(GalleryList::findAlbumFor($gallery, $primary)->id)->toBe($listB->id)
        ->and(GalleryList::findAlbumFor($gallery, $partner)->id)->toBe($listB->id);

    $studioProps = $this->actingAs($admin, 'staff')
        ->get("/galerien/{$gallery->public_id}/auswahl")
        ->assertOk()
        ->viewData('page')['props'];
    expect($studioProps['albumSelection']['list']['id'])->toBe($listB->public_id);

    useSurface(Surface::PORTAL);
    $primaryProps = $this->actingAs($primary, 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $partnerProps = $this->actingAs($partner, 'portal')
        ->get("/galerien/{$gallery->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($primaryProps['lists'])->firstWhere('id', 'album')['listId'])->toBe($listB->public_id)
        ->and(collect($partnerProps['lists'])->firstWhere('id', 'album')['listId'])->toBe($listB->public_id)
        ->and(GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->count())->toBe(2)
        ->and($listA->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[0]->key])
        ->and($listB->fresh()->items()->pluck('asset_key')->all())->toEqualCanonicalizing([$assets[1]->key, $assets[2]->key]);
});

it('R3-H1-M1 scrubs erased PII from submitted_note regardless of owner/sender/state and shows neutral sentBy when sender is erased', function (string $state, string $ownerKind, string $senderKind, string $noteKind) {
    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Anna & Bert']);
    $erased = Contact::factory()->create(['name' => 'Anna Maria Beispiel', 'email' => 'anna.erased@example.test']);
    $remaining = Contact::factory()->create(['name' => 'Bert Beispiel', 'email' => 'bert@example.test']);
    $third = Contact::factory()->create(['name' => 'Clara Planung', 'email' => 'clara@example.test']);
    $case->attachContact($erased, CaseContactRole::Primary);
    $case->attachContact($remaining, CaseContactRole::Partner);
    $case->attachContact($third, CaseContactRole::Planner);

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'title' => 'Anna & Bert',
        'album_limit' => 20,
    ]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/r3-h1/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $gallery->fresh()->publish();

    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $owner = $ownerKind === 'erased' ? $erased : $remaining;

    $album = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $owner->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $asset->key, 'position' => 1]);

    $note = match ($noteKind) {
        'name' => 'Porträt von Anna Maria aufs Cover',
        'email' => 'Rückfragen an anna.erased@example.test bitte',
        default => 'Bitte 30x30 Leinen natur',
    };

    $sender = match ($senderKind) {
        'erased' => $erased,
        'remaining' => $remaining,
        'third' => $third,
        default => $remaining,
    };

    app(SendGalleryList::class)($album->fresh(), $sender, $note);
    if ($state === 'accepted') {
        $album->fresh()->update(['accepted_at' => now(), 'accepted_by_user_id' => $admin->id]);
    } elseif ($state === 'reopened') {
        app(ReopenGalleryList::class)($album->fresh(), $admin);
    }

    app(EraseContactDsgvo::class)($erased, $admin, RetentionPolicyData::everything());

    $fresh = GalleryList::query()->whereKey($album->id)->first();
    expect($fresh)->not->toBeNull()
        ->and($fresh->contact_id)->toBe($remaining->id)
        ->and($fresh->items()->pluck('asset_key')->all())->toBe([$asset->key]);

    $expectScrubbed = $senderKind === 'erased'
        || ($ownerKind === 'erased' && $state === 'reopened')
        || $noteKind !== 'neutral';

    if ($expectScrubbed) {
        expect($fresh->submitted_note)->toBeNull();
    } else {
        expect($fresh->submitted_note)->toBe('Bitte 30x30 Leinen natur');
    }

    if ($state === 'reopened' || $senderKind === 'erased') {
        expect($fresh->sent_by_contact_id)->toBeNull();
    } else {
        expect($fresh->sent_by_contact_id)->toBe($sender->id);
    }

    useSurface(Surface::ADMIN);
    $studioProps = $this->actingAs($admin, 'staff')
        ->get("/galerien/{$gallery->public_id}/auswahl")
        ->assertOk()
        ->viewData('page')['props'];

    $expectedSentBy = match (true) {
        $state === 'reopened', $senderKind === 'erased' => null,
        default => $sender->name,
    };

    expect($studioProps['albumSelection']['list']['sentBy'])->toBe($expectedSentBy);
    if ($expectScrubbed) {
        expect($studioProps['albumSelection']['list']['submittedNote'])->toBeNull();
    }
})->with([
    'sent, owner erased, sender remaining, note mentions name' => ['sent', 'erased', 'remaining', 'name'],
    'sent, owner erased, sender remaining, note mentions email' => ['sent', 'erased', 'remaining', 'email'],
    'sent, owner remaining, sender remaining, note mentions name' => ['sent', 'remaining', 'remaining', 'name'],
    'sent, owner remaining, sender remaining, note mentions email' => ['sent', 'remaining', 'remaining', 'email'],
    'accepted, owner remaining, sender third, note mentions name' => ['accepted', 'remaining', 'third', 'name'],
    'accepted, owner erased, sender third, note mentions email' => ['accepted', 'erased', 'third', 'email'],
    'reopened, owner remaining, sender null, note mentions email' => ['reopened', 'remaining', 'null', 'email'],
    'reopened, owner remaining, sender null, neutral note stays' => ['reopened', 'remaining', 'null', 'neutral'],
    'sent, owner erased, sender erased -> studio sentBy neutral' => ['sent', 'erased', 'erased', 'neutral'],
    'sent, owner remaining, sender erased -> studio sentBy neutral' => ['sent', 'remaining', 'erased', 'neutral'],
    'sent, owner erased, sender remaining, neutral note stays' => ['sent', 'erased', 'remaining', 'neutral'],
]);

it('R3-H2 hands shared album to client side (partner then payer) and never to voucher recipients or revoked contacts', function (array $others, ?string $expectedWinnerKey) {
    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Hochzeit Rollen']);
    $leaving = Contact::factory()->create(['name' => 'Eva Ausscheidet', 'email' => 'eva-h2@example.test']);
    $case->attachContact($leaving, CaseContactRole::Primary);

    // Create lower-priority contacts BEFORE higher-priority ones so contacts.id order fights role priority.
    $byKey = [];
    foreach ($others as $key => [$role, $revoked]) {
        $contact = Contact::factory()->create([
            'name' => "Kontakt {$key}",
            'email' => "{$key}-h2@example.test",
            'portal_access_revoked_at' => $revoked ? now()->subDay() : null,
        ]);
        $case->attachContact($contact, $role);
        $byKey[$key] = $contact;
    }

    $gallery = Gallery::factory()->for($case, 'case')->create(['title' => 'Hochzeit Rollen', 'album_limit' => 20]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/r3-h2/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $gallery->fresh()->publish();

    $album = GalleryList::albumFor($gallery, $leaving);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $asset->key, 'position' => 1]);
    app(SendGalleryList::class)($album->fresh(), $leaving, 'Notiz von Eva');

    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    app(EraseContactDsgvo::class)($leaving, $admin, RetentionPolicyData::everything());

    $fresh = GalleryList::query()->whereKey($album->id)->first();
    if ($expectedWinnerKey === null) {
        expect($fresh)->toBeNull();
    } else {
        expect($fresh)->not->toBeNull()
            ->and($fresh->contact_id)->toBe($byKey[$expectedWinnerKey]->id)
            ->and($fresh->isLocked())->toBeTrue()
            ->and($fresh->sent_by_contact_id)->toBeNull()
            ->and($fresh->submitted_note)->toBeNull();
    }
})->with([
    'planner (low id) + partner (high id) -> partner' => [
        ['planner' => [CaseContactRole::Planner, false], 'partner' => [CaseContactRole::Partner, false]],
        'partner',
    ],
    'vendor (low id) + payer (high id) -> payer' => [
        ['vendor' => [CaseContactRole::Vendor, false], 'payer' => [CaseContactRole::Payer, false]],
        'payer',
    ],
    'payer (low id) + partner (high id) -> partner' => [
        ['payer' => [CaseContactRole::Payer, false], 'partner' => [CaseContactRole::Partner, false]],
        'partner',
    ],
    'free-text Trauredner (low id) + partner (high id) -> partner' => [
        ['trauredner' => ['Trauredner', false], 'partner' => [CaseContactRole::Partner, false]],
        'partner',
    ],
    'voucher recipient (low id) + partner (high id) -> partner' => [
        ['voucher' => [Voucher::RECIPIENT_ROLE, false], 'partner' => [CaseContactRole::Partner, false]],
        'partner',
    ],
    'voucher recipient (low id) + payer (high id) -> payer' => [
        ['voucher' => [Voucher::RECIPIENT_ROLE, false], 'payer' => [CaseContactRole::Payer, false]],
        'payer',
    ],
    'only voucher recipient -> album deleted, never transferred' => [
        ['voucher' => [Voucher::RECIPIENT_ROLE, false]],
        null,
    ],
    'revoked partner (low id) + active payer (high id) -> payer' => [
        ['partner' => [CaseContactRole::Partner, true], 'payer' => [CaseContactRole::Payer, false]],
        'payer',
    ],
    'only revoked partner -> album stays with revoked partner' => [
        ['partner' => [CaseContactRole::Partner, true]],
        'partner',
    ],
    'only planner with gallery access -> planner fallback' => [
        ['planner' => [CaseContactRole::Planner, false]],
        'planner',
    ],
    'only free-text role with gallery access -> free-text fallback' => [
        ['trauredner' => ['Trauredner', false]],
        'trauredner',
    ],
]);

it('R3-H2-revoked-note scrubs erased PII from a revoked partner album note even when no active heir exists', function () {
    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Eva & Paul']);
    $leaving = Contact::factory()->create(['name' => 'Eva Muster', 'email' => 'eva-rev@example.test']);
    $revoked = Contact::factory()->create([
        'name' => 'Paul Muster',
        'email' => 'paul-rev@example.test',
        'portal_access_revoked_at' => now()->subDay(),
    ]);
    $case->attachContact($leaving, CaseContactRole::Primary);
    $case->attachContact($revoked, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($case, 'case')->create(['title' => 'Eva & Paul', 'album_limit' => 20]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/r3-rev/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $gallery->fresh()->publish();

    $album = GalleryList::albumFor($gallery, $revoked);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $asset->key, 'position' => 1]);
    app(SendGalleryList::class)($album->fresh(), $revoked, 'Eva Muster wünscht 30x30');

    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    app(EraseContactDsgvo::class)($leaving, $admin, RetentionPolicyData::everything());

    expect($album->fresh()->submitted_note)->toBeNull()
        ->and($album->fresh()->isLocked())->toBeTrue();
});

it('R3-M2 preserves album list and lock on a previously detached project (RemoveCaseContact) while scrubbing erased PII', function (string $scenario) {
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $p1 = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Leas Solo']);
    $p2 = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Lea & Tim']);
    $lea = Contact::factory()->create(['name' => 'Lea Muster', 'email' => 'lea-m2@example.test']);
    $tim = Contact::factory()->create(['name' => 'Tim Partner', 'email' => 'tim-m2@example.test']);

    $p1->attachContact($lea, CaseContactRole::Primary);
    $p2->attachContact($lea, CaseContactRole::Primary);
    $p2->attachContact($tim, $scenario === 'voucher_only' ? Voucher::RECIPIENT_ROLE : CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($p2, 'case')->create(['title' => 'Lea & Tim', 'album_limit' => 20]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/r3-m2/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $gallery->fresh()->publish();

    $owner = $scenario === 'tim_owns_lea_sent' ? $tim : $lea;
    $album = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $owner->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $asset->key, 'position' => 1]);

    if ($scenario === 'lea_owns_reopened_with_legacy_dup') {
        $legacyTim = GalleryList::create([
            'gallery_id' => $gallery->id,
            'contact_id' => $tim->id,
            'name' => GalleryList::ALBUM,
            'is_album' => true,
        ]);
        app(SendGalleryList::class)($album->fresh(), $lea, 'Notiz von Lea Muster');
        app(ReopenGalleryList::class)($album->fresh(), $admin);
    } elseif ($scenario === 'lea_owns_tim_sent_neutral') {
        app(SendGalleryList::class)($album->fresh(), $tim, 'Bitte Mattpapier');
    } elseif ($scenario === 'lea_owns_tim_sent_pii') {
        app(SendGalleryList::class)($album->fresh(), $tim, 'Für Lea Muster, lea-m2@example.test');
    } elseif ($scenario === 'lea_owns_lea_sent' || $scenario === 'tim_owns_lea_sent') {
        app(SendGalleryList::class)($album->fresh(), $lea, 'Bitte Leineneinband');
    }

    // Detach Lea from p2 BEFORE erasing her later.
    app(RemoveCaseContact::class)($p2, $lea);

    app(EraseContactDsgvo::class)($lea, $admin, RetentionPolicyData::everything());

    $fresh = GalleryList::query()->whereKey($album->id)->first();

    if ($scenario === 'voucher_only') {
        expect($fresh)->toBeNull();

        return;
    }

    expect($fresh)->not->toBeNull()
        ->and($fresh->contact_id)->toBe($tim->id)
        ->and($fresh->items()->pluck('asset_key')->all())->toBe([$asset->key]);

    if ($scenario === 'lea_owns_reopened_with_legacy_dup') {
        expect($fresh->reopened_at)->not->toBeNull()
            ->and($fresh->submitted_note)->toBeNull()
            ->and(GalleryList::activeAlbumFor($gallery->fresh())->id)->toBe($album->id);
    } elseif ($scenario === 'lea_owns_tim_sent_neutral') {
        expect($fresh->isLocked())->toBeTrue()
            ->and($fresh->sent_by_contact_id)->toBe($tim->id)
            ->and($fresh->submitted_note)->toBe('Bitte Mattpapier');
    } elseif ($scenario === 'lea_owns_tim_sent_pii') {
        expect($fresh->isLocked())->toBeTrue()
            ->and($fresh->sent_by_contact_id)->toBe($tim->id)
            ->and($fresh->submitted_note)->toBeNull();
    } else {
        expect($fresh->isLocked())->toBeTrue()
            ->and($fresh->sent_by_contact_id)->toBeNull()
            ->and($fresh->submitted_note)->toBeNull();
    }
})->with([
    'lea owns, tim sent neutral' => ['lea_owns_tim_sent_neutral'],
    'lea owns, tim sent with PII' => ['lea_owns_tim_sent_pii'],
    'lea owns, lea sent' => ['lea_owns_lea_sent'],
    'tim owns, lea sent' => ['tim_owns_lea_sent'],
    'lea owns reopened with legacy duplicate on tim' => ['lea_owns_reopened_with_legacy_dup'],
    'detached project with only voucher recipient deletes album' => ['voucher_only'],
]);

it('R3-N1-dsgvo preserves an active reopened legacy album list on DSGVO erasure even when partner holds an untouched legacy duplicate', function () {
    [$gallery, $primary, $partner, , $assets] = coupleGallery821();
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $reopened = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $primary->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $reopened->id, 'asset_key' => $assets[0]->key, 'position' => 1]);
    GalleryListItem::create(['gallery_list_id' => $reopened->id, 'asset_key' => $assets[1]->key, 'position' => 2]);

    $untouched = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $partner->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $untouched->id, 'asset_key' => $assets[2]->key, 'position' => 1]);

    app(SendGalleryList::class)($reopened->fresh(), $primary, 'Notiz von Lena');
    app(ReopenGalleryList::class)($reopened->fresh(), $admin);

    app(EraseContactDsgvo::class)($primary, $admin, RetentionPolicyData::everything());

    expect(GalleryList::query()->whereKey($reopened->id)->exists())->toBeTrue()
        ->and($reopened->fresh()->contact_id)->toBe($partner->id)
        ->and($reopened->fresh()->reopened_at)->not->toBeNull()
        ->and($reopened->fresh()->submitted_note)->toBeNull()
        ->and($reopened->fresh()->items()->pluck('asset_key')->all())->toEqualCanonicalizing([$assets[0]->key, $assets[1]->key])
        ->and($untouched->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[2]->key])
        ->and(GalleryList::activeAlbumFor($gallery->fresh())->id)->toBe($reopened->id)
        ->and(GalleryList::findAlbumFor($gallery->fresh(), $partner->fresh())->id)->toBe($reopened->id);
});

it('R3-N1-merge ranks reopened album lists ahead of untouched drafts and below sent lists in MergeContacts', function (string $mode) {
    [$gallery, $survivor, $duplicate, , $assets] = coupleGallery821();
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $listS = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $survivor->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listS->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    $listD = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $duplicate->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $listD->id, 'asset_key' => $assets[1]->key, 'position' => 1]);

    if ($mode === 'dup_reopened_vs_survivor_draft') {
        app(SendGalleryList::class)($listD->fresh(), $duplicate);
        app(ReopenGalleryList::class)($listD->fresh(), $admin);
    } elseif ($mode === 'survivor_reopened_vs_dup_draft') {
        app(SendGalleryList::class)($listS->fresh(), $survivor);
        app(ReopenGalleryList::class)($listS->fresh(), $admin);
    } elseif ($mode === 'dup_sent_vs_survivor_reopened') {
        app(SendGalleryList::class)($listS->fresh(), $survivor);
        app(ReopenGalleryList::class)($listS->fresh(), $admin);
        app(SendGalleryList::class)($listD->fresh(), $duplicate);
    }

    app(MergeContacts::class)($survivor, $duplicate, [], $admin);

    if ($mode === 'dup_reopened_vs_survivor_draft') {
        expect($listD->fresh()->is_album)->toBeTrue()
            ->and($listD->fresh()->contact_id)->toBe($survivor->id)
            ->and($listD->fresh()->reopened_at)->not->toBeNull()
            ->and($listS->fresh()->is_album)->toBeFalse()
            ->and($listS->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[0]->key]);
    } elseif ($mode === 'survivor_reopened_vs_dup_draft') {
        expect($listS->fresh()->is_album)->toBeTrue()
            ->and($listS->fresh()->reopened_at)->not->toBeNull()
            ->and($listD->fresh()->is_album)->toBeFalse();
    } else {
        expect($listD->fresh()->is_album)->toBeTrue()
            ->and($listD->fresh()->isLocked())->toBeTrue()
            ->and($listS->fresh()->is_album)->toBeFalse()
            ->and($listS->fresh()->reopened_at)->toBeNull();
    }
})->with([
    'duplicate reopened beats survivor draft' => ['dup_reopened_vs_survivor_draft'],
    'survivor reopened beats duplicate draft' => ['survivor_reopened_vs_dup_draft'],
    'duplicate sent beats survivor reopened' => ['dup_sent_vs_survivor_reopened'],
]);

it('R4-1 preserves shared album and lock for non-erased contact without portal access while preferring active contacts', function (string $scenario) {
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Eva & Paul']);
    $leaving = Contact::factory()->create(['name' => 'Eva Ausscheidet', 'email' => 'eva-r4@example.test']);
    $case->attachContact($leaving, CaseContactRole::Primary);

    $revokedPartner = null;
    $revokedPlanner = null;
    $activeContact = null;
    $erasedPartner = null;

    if ($scenario === 'only_erased_partner') {
        $erasedPartner = Contact::factory()->create([
            'name' => '[gelöscht]',
            'email' => null,
            'dsgvo_erased_at' => now()->subDays(5),
            'portal_access_revoked_at' => now()->subDays(5),
        ]);
        $case->attachContact($erasedPartner, CaseContactRole::Partner);
    } elseif ($scenario === 'active_planner_beats_revoked_partner') {
        $revokedPartner = Contact::factory()->create([
            'name' => 'Paul Widerrufen',
            'email' => 'paul-rev-r4@example.test',
            'portal_access_revoked_at' => now()->subDay(),
        ]);
        $activeContact = Contact::factory()->create([
            'name' => 'Maja Aktiv',
            'email' => 'maja-r4@example.test',
        ]);
        $case->attachContact($revokedPartner, CaseContactRole::Partner);
        $case->attachContact($activeContact, CaseContactRole::Planner);
    } elseif ($scenario === 'revoked_partner_beats_revoked_planner') {
        $revokedPlanner = Contact::factory()->create([
            'name' => 'Maja Widerrufen',
            'email' => 'maja-rev-r4@example.test',
            'portal_access_revoked_at' => now()->subDay(),
        ]);
        $revokedPartner = Contact::factory()->create([
            'name' => 'Paul Widerrufen',
            'email' => 'paul-rev-r4@example.test',
            'portal_access_revoked_at' => now()->subDay(),
        ]);
        $case->attachContact($revokedPlanner, CaseContactRole::Planner);
        $case->attachContact($revokedPartner, CaseContactRole::Partner);
    } else {
        $revokedPartner = Contact::factory()->create([
            'name' => 'Paul Widerrufen',
            'email' => 'paul-rev-r4@example.test',
            'portal_access_revoked_at' => now()->subDay(),
        ]);
        $case->attachContact($revokedPartner, CaseContactRole::Partner);
    }

    $gallery = Gallery::factory()->for($case, 'case')->create(['title' => 'Eva & Paul', 'album_limit' => 20]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/r4-1/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $gallery->fresh()->publish();

    $album = GalleryList::albumFor($gallery, $leaving);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $asset->key, 'position' => 1]);

    if ($scenario === 'revoked_partner_accepted_own') {
        app(SendGalleryList::class)($album->fresh(), $revokedPartner, 'Bitte Leinen Sand');
        $album->fresh()->update(['accepted_at' => now(), 'accepted_by_user_id' => $admin->id]);
    } elseif ($scenario === 'revoked_partner_reopened') {
        app(SendGalleryList::class)($album->fresh(), $leaving, 'Notiz von Eva Ausscheidet');
        app(ReopenGalleryList::class)($album->fresh(), $admin);
    } elseif ($scenario !== 'revoked_partner_draft') {
        app(SendGalleryList::class)($album->fresh(), $leaving, 'Notiz von Eva Ausscheidet');
    }

    app(EraseContactDsgvo::class)($leaving, $admin, RetentionPolicyData::everything());

    $fresh = GalleryList::query()->whereKey($album->id)->first();

    if ($scenario === 'only_erased_partner') {
        expect($fresh)->toBeNull();

        return;
    }

    $expectedOwner = $activeContact ?? $revokedPartner;
    expect($fresh)->not->toBeNull()
        ->and($fresh->contact_id)->toBe($expectedOwner->id)
        ->and($fresh->items()->pluck('asset_key')->all())->toBe([$asset->key]);

    if ($scenario === 'revoked_partner_accepted_own') {
        expect($fresh->isLocked())->toBeTrue()
            ->and($fresh->accepted_at)->not->toBeNull()
            ->and($fresh->sent_by_contact_id)->toBe($revokedPartner->id)
            ->and($fresh->submitted_note)->toBe('Bitte Leinen Sand');
    } elseif ($scenario === 'revoked_partner_draft') {
        expect($fresh->isLocked())->toBeFalse();
    } elseif ($scenario === 'revoked_partner_reopened') {
        expect($fresh->isLocked())->toBeFalse()
            ->and($fresh->reopened_at)->not->toBeNull()
            ->and($fresh->submitted_note)->toBeNull();
    } else {
        expect($fresh->isLocked())->toBeTrue()
            ->and($fresh->sent_by_contact_id)->toBeNull()
            ->and($fresh->submitted_note)->toBeNull();
    }
})->with([
    'only revoked partner, accepted by partner (U5)' => ['revoked_partner_accepted_own'],
    'only revoked partner, draft' => ['revoked_partner_draft'],
    'only revoked partner, reopened' => ['revoked_partner_reopened'],
    'active planner beats revoked partner' => ['active_planner_beats_revoked_partner'],
    'revoked partner beats revoked planner' => ['revoked_partner_beats_revoked_planner'],
    'only already-erased partner deletes album' => ['only_erased_partner'],
]);

it('R4-2 scrubs only album submitted_note everywhere on full name or email match including detached projects, leaving other notes untouched', function (string $caseKind) {
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $solo = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Leas Solo']);
    $lea = Contact::factory()->create(['name' => 'Lea Muster', 'email' => 'lea-r4@example.test']);
    $solo->attachContact($lea, CaseContactRole::Primary);

    $otherCase = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Tim & Gäste']);
    $tim = Contact::factory()->create(['name' => 'Tim Partner', 'email' => 'tim-r4@example.test']);
    $otherCase->attachContact($tim, CaseContactRole::Primary);

    if (in_array($caseKind, ['detached_u1_fullname', 'detached_u1_email', 'detached_u2_reopened'], true)) {
        $otherCase->attachContact($lea, CaseContactRole::Partner);
    }

    $gallery = Gallery::factory()->for($otherCase, 'case')->create(['title' => 'Tim Galerie', 'album_limit' => 20]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $asset = Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'originals/r4-2/a.jpg',
        'filename' => 'a.jpg',
        'status' => AssetStatus::Ready,
    ]);
    $gallery->fresh()->publish();
    $version = $gallery->fresh()->currentVersion;

    // Non-album free texts mentioning Lea must remain untouched.
    $internalNote = InternalNote::create([
        'case_id' => $otherCase->id,
        'author_id' => $admin->id,
        'body' => 'Interne Notiz zu Lea Muster (lea-r4@example.test)',
    ]);
    $comment = AssetComment::create([
        'gallery_version_id' => $version->id,
        'asset_key' => $asset->key,
        'contact_id' => $tim->id,
        'author_name' => $tim->name,
        'body' => 'Kommentar über Lea Muster und lea-r4@example.test',
    ]);

    $album = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $tim->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
    ]);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $asset->key, 'position' => 1]);

    $note = match ($caseKind) {
        'detached_u1_fullname' => 'Für Lea Muster bitte matt',
        'detached_u1_email' => 'Rückfragen an lea-r4@example.test',
        'detached_u2_reopened' => 'Von Lea Muster, lea-r4@example.test',
        'unrelated_homonym_fullname' => 'Geschenk für Lea Muster',
        'unrelated_exact_email' => 'Kopie an lea-r4@example.test',
        'unrelated_first_name_only' => 'Lea wünscht 30x30 Leinen',
        'unrelated_last_name_only' => 'Familie Muster Album',
        default => 'Bitte 30x30 Leinen natur',
    };

    if ($caseKind === 'detached_u2_reopened') {
        app(SendGalleryList::class)($album->fresh(), $lea, $note);
        app(ReopenGalleryList::class)($album->fresh(), $admin);
    } else {
        app(SendGalleryList::class)($album->fresh(), $tim, $note);
    }

    if (in_array($caseKind, ['detached_u1_fullname', 'detached_u1_email', 'detached_u2_reopened'], true)) {
        app(RemoveCaseContact::class)($otherCase, $lea);
    }

    app(EraseContactDsgvo::class)($lea, $admin, RetentionPolicyData::everything());

    $expectScrubbed = in_array($caseKind, [
        'detached_u1_fullname',
        'detached_u1_email',
        'detached_u2_reopened',
        'unrelated_homonym_fullname',
        'unrelated_exact_email',
    ], true);

    expect($album->fresh())->not->toBeNull()
        ->and($album->fresh()->submitted_note)->toBe($expectScrubbed ? null : $note)
        ->and($internalNote->fresh()->body)->toBe('Interne Notiz zu Lea Muster (lea-r4@example.test)')
        ->and($comment->fresh()->body)->toBe('Kommentar über Lea Muster und lea-r4@example.test');
})->with([
    'detached U1 full name -> scrubbed' => ['detached_u1_fullname'],
    'detached U1 email -> scrubbed' => ['detached_u1_email'],
    'detached U2 reopened own note -> scrubbed' => ['detached_u2_reopened'],
    'unrelated gallery exact full name (homonym) -> scrubbed' => ['unrelated_homonym_fullname'],
    'unrelated gallery exact email -> scrubbed' => ['unrelated_exact_email'],
    'unrelated gallery first name only -> untouched' => ['unrelated_first_name_only'],
    'unrelated gallery last name only -> untouched' => ['unrelated_last_name_only'],
    'unrelated gallery neutral note -> untouched' => ['unrelated_neutral'],
]);

it('R4-3 leaves at most one album list per gallery on MergeContacts even when a contact holds multiple legacy album rows and loses no items', function (string $layout) {
    [$gallery, $survivor, $duplicate, , $assets] = coupleGallery821();
    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $makeAlbum = function (Contact $owner, string $assetKey): GalleryList {
        $list = GalleryList::create([
            'gallery_id' => $owner->cases()->firstOrFail()->galleries()->firstOrFail()->id,
            'contact_id' => $owner->id,
            'name' => GalleryList::ALBUM,
            'is_album' => true,
        ]);
        GalleryListItem::create(['gallery_list_id' => $list->id, 'asset_key' => $assetKey, 'position' => 1]);

        return $list;
    };

    if ($layout === 'dup_has_reopened_and_sent_survivor_has_draft') {
        $sDraft = $makeAlbum($survivor, $assets[0]->key);
        $dReopened = $makeAlbum($duplicate, $assets[1]->key);
        $dSent = $makeAlbum($duplicate, $assets[2]->key);

        app(SendGalleryList::class)($dReopened->fresh(), $duplicate);
        app(ReopenGalleryList::class)($dReopened->fresh(), $admin);
        app(SendGalleryList::class)($dSent->fresh(), $duplicate);

        $expectedWinnerId = $dSent->id;
        $allIds = [$sDraft->id, $dReopened->id, $dSent->id];
    } elseif ($layout === 'dup_has_draft_and_reopened_survivor_has_none') {
        $dDraft = $makeAlbum($duplicate, $assets[0]->key);
        $dReopened = $makeAlbum($duplicate, $assets[1]->key);

        app(SendGalleryList::class)($dReopened->fresh(), $duplicate);
        app(ReopenGalleryList::class)($dReopened->fresh(), $admin);

        $expectedWinnerId = $dReopened->id;
        $allIds = [$dDraft->id, $dReopened->id];
    } else {
        $sDraft = $makeAlbum($survivor, $assets[0]->key);
        $sAccepted = $makeAlbum($survivor, $assets[1]->key);
        $dSent = $makeAlbum($duplicate, $assets[2]->key);

        app(SendGalleryList::class)($sAccepted->fresh(), $survivor);
        $sAccepted->fresh()->update(['accepted_at' => now(), 'accepted_by_user_id' => $admin->id]);
        $dSent->update(['sent_at' => now()->subMinute(), 'sent_by_contact_id' => $duplicate->id]);

        $expectedWinnerId = $sAccepted->id;
        $allIds = [$sDraft->id, $sAccepted->id, $dSent->id];
    }

    app(MergeContacts::class)($survivor, $duplicate, [], $admin);

    $survivorAlbums = GalleryList::query()
        ->where('gallery_id', $gallery->id)
        ->where('contact_id', $survivor->id)
        ->where('is_album', true)
        ->get();

    expect($survivorAlbums)->toHaveCount(1)
        ->and($survivorAlbums->first()->id)->toBe($expectedWinnerId);

    foreach ($allIds as $id) {
        $row = GalleryList::query()->whereKey($id)->first();
        expect($row)->not->toBeNull()
            ->and($row->contact_id)->toBe($survivor->id)
            ->and($row->items()->count())->toBe(1);
    }
})->with([
    'duplicate holds reopened + sent, survivor holds draft (U8)' => ['dup_has_reopened_and_sent_survivor_has_draft'],
    'duplicate holds draft + reopened, survivor holds none' => ['dup_has_draft_and_reopened_survivor_has_none'],
    'survivor holds draft + accepted, duplicate holds sent' => ['survivor_has_draft_and_accepted_dup_has_sent'],
]);
