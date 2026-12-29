<?php

use App\Automation\Actions\DraftAlbumSelectionReminders;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Enums\StaffRole;
use App\Gallery\Actions\BuildGalleryZip;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\GalleryPublished;
use App\Media\Enums\AssetStatus;
use App\Media\Enums\ZipBuildScope;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\Invoice;
use App\Support\Surface;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * @param  list<string>  $filenames
 * @return array{0: Gallery, 1: Contact, 2: ClientCase, 3: list<Asset>}
 */
function albumGallery821(array $attributes = [], array $filenames = ['IMG_0001.jpg', 'IMG_0002.jpg', 'IMG_0003.jpg'], bool $publish = true): array
{
    static $seq = 0;
    $seq++;

    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Lena & Jonas']);
    $contact = Contact::factory()->create(['name' => 'Lena & Jonas', 'email' => "lena{$seq}@example.test"]);
    $case->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'title' => 'Lena & Jonas',
        ...$attributes,
    ]);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();

    $assets = [];
    foreach ($filenames as $index => $filename) {
        $key = "originals/g821-{$gallery->public_id}-{$index}/{$filename}";
        $assets[] = Asset::factory()->create([
            'gallery_id' => $gallery->id,
            'gallery_set_id' => $set->id,
            'key' => $key,
            'filename' => $filename,
            'status' => AssetStatus::Ready,
            'byte_size' => 1024,
        ]);
    }

    if ($publish) {
        $gallery->fresh()->publish();
    }

    return [$gallery->fresh(), $contact, $case, $assets];
}

// ---------- 821-D1: Sperre sofort nach Absenden, alle Schreibwege, Übernehmen & Wieder öffnen ----------

it('821-D1-lock rejects album item mutations via HTTP immediately after the couple sends', function () {
    [$gallery, $contact, , $assets] = albumGallery821(['album_limit' => 2]);

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal');

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[0]->key])->assertRedirect();
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden")->assertRedirect();

    $album = GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->sole();

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[1]->key])->assertStatus(409);
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}/bild", ['key' => $assets[0]->key])->assertStatus(409);
    expect($album->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[0]->key]);
});

it('821-D1 locks the album immediately after sending across all write paths and lets the studio accept or reopen it', function () {
    [$gallery, $contact, , $assets] = albumGallery821(['album_limit' => 2]);

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal');

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[0]->key])->assertRedirect();
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[1]->key])->assertRedirect();

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", [
        'submitted_note' => 'Bitte als Leineneinband',
    ])->assertRedirect();

    $album = GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->sole();

    expect($album->sent_at)->not->toBeNull()
        ->and($album->isLocked())->toBeTrue()
        ->and($album->submitted_note)->toBe('Bitte als Leineneinband')
        ->and(Task::query()->where('gallery_list_id', $album->id)->count())->toBe(1);

    // Every couple write path must fail with 409 (or 404 for rename/delete) and leave the list untouched.
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[2]->key])->assertStatus(409);
    $this->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[2]->key, 'on' => true])->assertStatus(409);
    $this->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[0]->key, 'on' => false])->assertStatus(409);
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}/bild", ['key' => $assets[2]->key])->assertStatus(409);
    $this->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}/bild", ['key' => $assets[0]->key, 'on' => false])->assertStatus(409);
    $this->patch("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}", ['name' => 'Anders'])->assertNotFound();
    $this->delete("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}")->assertNotFound();
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Überschrieben'])->assertStatus(409);

    $album->refresh();
    expect($album->items()->pluck('asset_key')->all())->toBe([$assets[0]->key, $assets[1]->key])
        ->and($album->submitted_note)->toBe('Bitte als Leineneinband')
        ->and(Task::query()->where('gallery_list_id', $album->id)->count())->toBe(1);

    // Studio accepts -> accepted_at set, task completed.
    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin, 'name' => 'Christian']);
    $this->actingAs($staff, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/uebernehmen")
        ->assertRedirect();

    $album->refresh();
    expect($album->accepted_at)->not->toBeNull()
        ->and($album->isLocked())->toBeTrue()
        ->and(Task::query()->where('gallery_list_id', $album->id)->sole()->completed_at)->not->toBeNull();

    // Unauthorized staff cannot reopen.
    $reader = User::factory()->withMfa()->create(['role' => StaffRole::Reader]);
    $this->actingAs($reader, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/freigeben")
        ->assertForbidden();

    // Studio reopens -> unlocked again, items kept, audit written.
    $this->actingAs($staff, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/freigeben")
        ->assertRedirect();

    $album->refresh();
    expect($album->sent_at)->toBeNull()
        ->and($album->sent_by_contact_id)->toBeNull()
        ->and($album->accepted_at)->toBeNull()
        ->and($album->accepted_by_user_id)->toBeNull()
        ->and($album->isLocked())->toBeFalse()
        ->and($album->status())->toBe('draft')
        ->and($album->items()->pluck('asset_key')->all())->toBe([$assets[0]->key, $assets[1]->key])
        ->and(AuditLog::query()->where('event', 'gallery.list.reopened')->where('subject', $album->public_id)->exists())->toBeTrue();

    // Reopening an unlocked draft is rejected.
    $this->actingAs($staff, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/freigeben")
        ->assertStatus(422);

    // Couple can edit again after reopen.
    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal')
        ->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[2]->key])
        ->assertRedirect();
    expect($album->fresh()->items()->count())->toBe(3);
});

// ---------- 821-G1: Aufpreis-Berechnung (ohne Rechnung) ----------

it('821-G1 calculates extra image surcharge without creating any invoice', function () {
    $files = array_map(fn (int $i) => sprintf('IMG_%04d.jpg', $i), range(1, 44));

    // Fall A: 44 images, limit 40, extra price 800 cents -> 3200 cents
    [$galleryA, $contactA, , $assetsA] = albumGallery821([
        'album_limit' => 40,
        'album_extra_price_cents' => 800,
    ], $files);

    $listA = GalleryList::albumFor($galleryA, $contactA);
    foreach ($assetsA as $pos => $asset) {
        GalleryListItem::create(['gallery_list_id' => $listA->id, 'asset_key' => $asset->key, 'position' => $pos + 1]);
    }

    expect($galleryA->albumExtraCount(44))->toBe(4)
        ->and($galleryA->albumSurchargeCents(44))->toBe(3200)
        ->and($galleryA->albumExtraCount(38))->toBe(0)
        ->and($galleryA->albumSurchargeCents(38))->toBe(0);

    // Portal exposes exact surcharge and sending creates no invoice.
    useSurface(Surface::PORTAL);
    $this->actingAs($contactA, 'portal');
    $portalProps = props("/galerien/{$galleryA->public_id}");
    expect($portalProps['album'])->toMatchArray([
        'count' => 44,
        'limit' => 40,
        'extraPriceCents' => 800,
        'extraCount' => 4,
        'surchargeCents' => 3200,
    ]);

    $this->post("/galerien/{$galleryA->public_id}/eure-auswahl/listen/album/senden")->assertRedirect();
    expect(Invoice::count())->toBe(0);

    // Admin Auswahl pane exposes the same surcharge.
    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $adminProps = $this->actingAs($staff, 'staff')
        ->get("/galerien/{$galleryA->public_id}/auswahl")
        ->assertOk()
        ->viewData('page')['props'];
    expect($adminProps['albumSelection']['list'])->toMatchArray([
        'count' => 44,
        'extraCount' => 4,
        'surchargeCents' => 3200,
        'locked' => true,
        'status' => 'sent',
    ]);

    // Fall B: 38 images -> 0 cents
    [$galleryB] = albumGallery821([
        'album_limit' => 40,
        'album_extra_price_cents' => 800,
    ], array_slice($files, 0, 38));
    expect($galleryB->albumExtraCount(38))->toBe(0)
        ->and($galleryB->albumSurchargeCents(38))->toBe(0);

    // Fall C: album_extra_price_cents = null, 44 images -> 0 cents, no surcharge price
    [$galleryC, $contactC, , $assetsC] = albumGallery821([
        'album_limit' => 40,
        'album_extra_price_cents' => null,
    ], $files);
    $listC = GalleryList::albumFor($galleryC, $contactC);
    foreach ($assetsC as $pos => $asset) {
        GalleryListItem::create(['gallery_list_id' => $listC->id, 'asset_key' => $asset->key, 'position' => $pos + 1]);
    }
    expect($galleryC->albumExtraCount(44))->toBe(4)
        ->and($galleryC->albumSurchargeCents(44))->toBe(0);

    useSurface(Surface::PORTAL);
    $portalC = $this->actingAs($contactC, 'portal')->get("/galerien/{$galleryC->public_id}")->assertOk()->viewData('page')['props'];
    expect($portalC['album'])->toMatchArray([
        'count' => 44,
        'extraPriceCents' => null,
        'extraCount' => 4,
        'surchargeCents' => 0,
    ]);
});

// ---------- Fristablauf: Hinweis ohne Sperre ----------

it('marks an expired album deadline without locking edits or sending', function () {
    StudioSettings::query()->update(['timezone' => 'Europe/Berlin']);
    StudioSettings::forgetCurrent();
    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00', 'Europe/Berlin'));

    [$gallery, $contact, , $assets] = albumGallery821([
        'album_limit' => 30,
        'album_deadline_on' => '2026-12-27',
    ]);

    expect($gallery->isAlbumDeadlinePassed())->toBeTrue();

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal');

    $portalProps = props("/galerien/{$gallery->public_id}");
    expect($portalProps['album'])->toMatchArray([
        'deadlineOn' => '2026-12-27',
        'deadlinePassed' => true,
        'locked' => false,
    ]);

    // Couple can still pick and submit after deadline.
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[0]->key])->assertRedirect();
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden")->assertRedirect();

    expect(GalleryList::query()->where('gallery_id', $gallery->id)->where('is_album', true)->sole()->status())->toBe('sent');
});

// ---------- 821-V1: Veröffentlichen mit Passwort & 7-Tage-Erinnerung ----------

it('821-V1 publishes v1, saves 7-day reminder setting, and mails portal deep link with guest password', function () {
    Notification::fake();

    [$gallery, $contact] = albumGallery821([
        'album_limit' => 40,
    ], ['IMG_1001.jpg', 'IMG_1002.jpg'], publish: false);
    $gallery->rotateViewPassword('herbstlicht');

    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $this->actingAs($staff, 'staff')
        ->post("/galerien/{$gallery->public_id}/veroeffentlichen", [
            'subject' => 'Eure Hochzeitsbilder sind da',
            'message' => 'Hallo ihr zwei, eure Bilder sind da.',
            'include_password' => true,
            'album_reminder_after_days' => 7,
        ])
        ->assertRedirect();

    $gallery->refresh();
    expect($gallery->currentVersion?->version)->toBe(1)
        ->and($gallery->album_reminder_after_days)->toBe(7)
        ->and($gallery->album_reminder_sent_at)->toBeNull();

    Notification::assertSentTo($contact, GalleryPublished::class, function (GalleryPublished $notification) use ($contact) {
        $mail = $notification->toMail($contact);
        $lines = implode("\n", [...$mail->introLines, ...$mail->outroLines]);

        return str_contains($lines, 'herbstlicht')
            && str_contains((string) $mail->actionUrl, '/link#');
    });
});

// ---------- 821-V2: 7-Tage-Erinnerung als Entwurf (nie automatischer Versand) ----------

it('821-V2 creates an inbox draft only for eligible galleries and sends nothing automatically', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin'));

    // Gallery A: published 7 days ago, album still draft
    [$galleryA, $contactA] = albumGallery821([
        'title' => 'Galerie A',
        'album_limit' => 40,
        'album_reminder_after_days' => 7,
    ]);
    $galleryA->currentVersion->update(['published_at' => now()->subDays(7)]);

    // Gallery B: published 7 days ago, album already sent
    [$galleryB, $contactB, , $assetsB] = albumGallery821([
        'title' => 'Galerie B',
        'album_limit' => 40,
        'album_reminder_after_days' => 7,
    ]);
    $galleryB->currentVersion->update(['published_at' => now()->subDays(7)]);
    $listB = GalleryList::albumFor($galleryB, $contactB);
    GalleryListItem::create(['gallery_list_id' => $listB->id, 'asset_key' => $assetsB[0]->key, 'position' => 1]);
    $listB->update(['sent_at' => now()->subDay(), 'sent_by_contact_id' => $contactB->id]);

    // Gallery C: published 7 days ago, withdrawn
    [$galleryC] = albumGallery821([
        'title' => 'Galerie C',
        'album_limit' => 40,
        'album_reminder_after_days' => 7,
    ]);
    $galleryC->currentVersion->update(['published_at' => now()->subDays(7)]);
    $galleryC->forceFill(['unpublished_at' => now()->subDays(2)])->save();

    // Gallery D: published only 3 days ago
    [$galleryD] = albumGallery821([
        'title' => 'Galerie D',
        'album_limit' => 40,
        'album_reminder_after_days' => 7,
    ]);
    $galleryD->currentVersion->update(['published_at' => now()->subDays(3)]);

    $this->artisan('galleries:remind-album-selection')->assertSuccessful();

    // Nothing auto-sent!
    Notification::assertNothingSent();

    expect($galleryA->fresh()->album_reminder_sent_at)->not->toBeNull()
        ->and($galleryB->fresh()->album_reminder_sent_at)->toBeNull()
        ->and($galleryC->fresh()->album_reminder_sent_at)->toBeNull()
        ->and($galleryD->fresh()->album_reminder_sent_at)->toBeNull();

    $draft = AutomationRun::query()->sole();
    expect($draft->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and($draft->anchorable_type)->toBe($galleryA->getMorphClass())
        ->and($draft->anchorable_id)->toBe($galleryA->id)
        ->and($draft->contact_ids)->toBe([$contactA->id]);

    // Visible in /posteingang/entwuerfe for studio staff.
    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $inboxDrafts = $this->actingAs($staff, 'staff')
        ->get('/posteingang/entwuerfe')
        ->assertOk()
        ->viewData('page')['props']['drafts'];
    expect(collect($inboxDrafts)->pluck('id')->all())->toContain($draft->public_id);

    // Next day run: no duplicate draft created.
    $this->travel(1)->day();
    $this->artisan('galleries:remind-album-selection')->assertSuccessful();
    Notification::assertNothingSent();
    expect(AutomationRun::count())->toBe(1);
});

// ---------- 821-D2: Export (.txt & Original-ZIP) nur aus Album-GalleryList, keine Gäste-Favoriten ----------

it('821-D2 exports filenames and builds original ZIP exclusively from the album list without mixing guest favorites', function () {
    Storage::fake('media');
    $albumFiles = ['ALBUM_01.jpg', 'ALBUM_02.jpg', 'ALBUM_03.jpg'];
    $guestFiles = ['GUEST_01.jpg', 'GUEST_02.jpg', 'GUEST_03.jpg', 'GUEST_04.jpg', 'GUEST_05.jpg'];

    [$gallery, $contact, , $assets] = albumGallery821(
        ['album_limit' => 3],
        [...$albumFiles, ...$guestFiles],
    );

    foreach ($assets as $asset) {
        $bytes = "photo-bytes-{$asset->filename}";
        Storage::disk('media')->put($asset->key, $bytes);
        $asset->update(['byte_size' => strlen($bytes)]);
    }

    $album = GalleryList::albumFor($gallery, $contact);
    foreach (array_slice($assets, 0, 3) as $pos => $asset) {
        GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $asset->key, 'position' => $pos + 1]);
    }
    $album->update(['sent_at' => now(), 'sent_by_contact_id' => $contact->id]);

    // Guest marks the 5 other images as favorites; couple comments on ALBUM_02.jpg.
    $version = $gallery->currentVersion;
    foreach (array_slice($assets, 3) as $guestAsset) {
        AssetFavorite::create([
            'gallery_version_id' => $version->id,
            'asset_key' => $guestAsset->key,
            'guest_identifier' => 'guest-browser-1',
        ]);
    }
    AssetComment::create([
        'gallery_version_id' => $version->id,
        'asset_key' => $assets[1]->key,
        'guest_identifier' => 'client-'.$contact->id,
        'contact_id' => $contact->id,
        'body' => 'Bitte etwas heller',
    ]);

    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    // 1) Auswahl pane contains only the 3 album items with original filenames & comment.
    $props = $this->actingAs($staff, 'staff')
        ->get("/galerien/{$gallery->public_id}/auswahl")
        ->assertOk()
        ->viewData('page')['props'];

    $items = collect($props['albumSelection']['list']['items']);
    expect($items->pluck('filename')->all())->toBe($albumFiles)
        ->and($items[1]['comments'][0]['body'])->toBe('Bitte etwas heller');

    // 2) .txt export contains exclusively the 3 album filenames.
    $txt = $this->actingAs($staff, 'staff')
        ->get("/galerien/{$gallery->public_id}/listen/{$album->public_id}/dateinamen.txt")
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->getContent();

    expect(explode("\n", trim($txt)))->toBe($albumFiles);

    // 3) Studio ZIP download builds Original ZIP containing exclusively the 3 album files.
    $captured = [];
    $aborted = [];
    app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));

    $this->actingAs($staff, 'staff')
        ->post("/galerien/{$gallery->public_id}/listen/{$album->public_id}/download")
        ->assertRedirect();

    $build = ZipBuild::query()->where('gallery_list_id', $album->id)->sole();
    expect($build->scope)->toBe(ZipBuildScope::ListSelection)
        ->and($build->size)->toBe(ZipBuildSize::Original)
        ->and($build->guests)->toBeFalse();

    app(BuildGalleryZip::class)($build, attempt: $build->attempt);

    $build->refresh();
    expect($build->status)->toBe(ZipBuildStatus::Ready);

    $part = $build->parts()->sole();
    $archiveBytes = assembledUpload($captured, array_key_first($captured));
    Storage::disk('media')->put($part->key, $archiveBytes);

    $tmp = tempnam(sys_get_temp_dir(), 'zip821');
    file_put_contents($tmp, $archiveBytes);

    $zip = new ZipArchive;
    expect($zip->open($tmp))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    $zip->close();
    @unlink($tmp);

    expect($names)->toBe($albumFiles);

    // 4) Authorized staff can stream the ready part; unauthorized staff gets 403.
    $this->actingAs($staff, 'staff')
        ->get("/galerien/{$gallery->public_id}/listen/{$album->public_id}/download/{$part->public_id}")
        ->assertOk();

    $reader = User::factory()->withMfa()->create(['role' => StaffRole::Reader]);
    $this->actingAs($reader, 'staff')
        ->get("/galerien/{$gallery->public_id}/listen/{$album->public_id}/download/{$part->public_id}")
        ->assertForbidden();
});

it('821-819 blocks album writes and album selection reminder drafts on expired, withdrawn and locked galleries', function (string $state, int $expectedStatus) {
    $overrides = match ($state) {
        'expired' => ['expires_at' => now()->subDay()->toDateString()],
        'withdrawn' => ['unpublished_at' => now()],
        'locked' => ['view_mode' => 'locked'],
    };

    [$gallery, $contact, , $assets] = albumGallery821(
        attributes: [
            'album_limit' => 20,
            'album_reminder_after_days' => 7,
            ...$overrides,
        ],
        filenames: ['IMG_0001.jpg', 'IMG_0002.jpg'],
    );

    GalleryVersion::query()->where('gallery_id', $gallery->id)->update(['published_at' => now()->subDays(10)]);

    $album = GalleryList::albumFor($gallery, $contact);
    GalleryListItem::create(['gallery_list_id' => $album->id, 'asset_key' => $assets[0]->key, 'position' => 1]);

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal');

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/bild", ['key' => $assets[1]->key])
        ->assertStatus($expectedStatus);
    $this->postJson("/galerien/{$gallery->public_id}/eure-auswahl/listen/{$album->public_id}/bild", ['key' => $assets[0]->key, 'on' => false])
        ->assertStatus($expectedStatus);
    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/album/senden", ['submitted_note' => 'Nicht erlaubt'])
        ->assertStatus($expectedStatus);

    expect($album->fresh()->items()->pluck('asset_key')->all())->toBe([$assets[0]->key])
        ->and($album->fresh()->sent_at)->toBeNull()
        ->and($album->fresh()->submitted_note)->toBeNull();

    $drafted = app(DraftAlbumSelectionReminders::class)();

    expect($drafted)->toBe(0)
        ->and(AutomationRun::query()->where('anchorable_id', $gallery->id)->count())->toBe(0)
        ->and($gallery->fresh()->album_reminder_sent_at)->toBeNull();
})->with([
    'expired' => ['expired', 404],
    'withdrawn' => ['withdrawn', 404],
    'locked' => ['locked', 403],
]);
