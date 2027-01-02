<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Gallery\Actions\RecordGalleryView;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Models\GalleryPreset;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryView;
use App\Gallery\Support\GalleryPreviewPass;
use App\Gallery\Support\GalleryViewPass;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Media\Models\Asset;
use App\Media\Models\DownloadEvent;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Support\LiveUpdate;
use App\Support\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function publishedGalleryWithAsset(array $attributes = [], ?ClientCase $case = null, string $key = 'galleries/g/a.jpg'): Gallery
{
    $factory = Gallery::factory();
    if ($case !== null) {
        $factory = $factory->for($case, 'case');
    }

    $gallery = $factory->create($attributes);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => $key,
        'filename' => basename($key),
    ]);
    $gallery->fresh()->publish();

    return $gallery->fresh();
}

function galleryInvoice(ClientCase $case, int $amount, int $paid = 0): Invoice
{
    static $seq = 0;

    $invoice = Invoice::query()->forceCreate([
        'number' => 'RE-819-'.(++$seq),
        'case_id' => $case->id,
        'issued_at' => now(),
    ]);

    $plan = PaymentPlan::query()->firstOrCreate(['case_id' => $case->id], ['total' => 0]);
    $plan->update(['total' => $plan->total + $amount]);

    $status = match (true) {
        $paid >= $amount => PaymentInstallmentStatus::Paid,
        $paid > 0 => PaymentInstallmentStatus::Partial,
        default => PaymentInstallmentStatus::Invoiced,
    };

    PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => $amount,
        'paid_amount' => $paid,
        'invoice_id' => $invoice->id,
        'status' => $status,
    ]);

    return $invoice->fresh('installments');
}

// ---------- G819-01: Abgelaufene Galerie — Zeitzonen-genaues Ablaufdatum ----------

it('evaluates expiry, expiringWithinDays and actionGroup by studio timezone date', function () {
    StudioSettings::query()->update(['timezone' => 'Europe/Berlin']);
    StudioSettings::forgetCurrent();
    $this->travelTo(CarbonImmutable::parse('2026-12-28 22:30:00', 'UTC')); // 2026-12-28 23:30 Europe/Berlin

    $staff = staffMember(StaffRole::Admin);

    $expired = publishedGalleryWithAsset(['title' => 'Gestern', 'expires_at' => '2026-12-27']);
    $today = publishedGalleryWithAsset(['title' => 'Heute', 'expires_at' => '2026-12-28']);
    $day14 = publishedGalleryWithAsset(['title' => 'Tag 14', 'expires_at' => '2027-01-11']);
    $day15 = publishedGalleryWithAsset(['title' => 'Tag 15', 'expires_at' => '2027-01-12']);

    expect($expired->isExpired())->toBeTrue()
        ->and($today->isExpired())->toBeFalse()
        ->and($day14->isExpired())->toBeFalse()
        ->and($day15->isExpired())->toBeFalse();

    $rows = collect($this->actingAs($staff, 'staff')->get('/galerien')->assertOk()->viewData('page')['props']['galleries'])
        ->keyBy('id');

    expect($rows[$expired->public_id])
        ->toMatchArray(['status' => 'expired', 'expiringWithinDays' => null, 'actionGroup' => null])
        ->and($rows[$today->public_id])
        ->toMatchArray(['status' => 'published', 'expiringWithinDays' => 0, 'actionGroup' => 'expiring'])
        ->and($rows[$day14->public_id])
        ->toMatchArray(['status' => 'published', 'expiringWithinDays' => 14, 'actionGroup' => 'expiring'])
        ->and($rows[$day15->public_id])
        ->toMatchArray(['status' => 'published', 'expiringWithinDays' => null, 'actionGroup' => 'client']);
});

// ---------- G819-02: Abgelaufene Galerie — Zugriffssperre Portal, API & Vorschau ----------

it('blocks portal, api, image and preview access for an expired gallery', function () {
    Storage::fake('media');
    $tz = StudioSettings::current()->localTimezone();
    $gallery = publishedGalleryWithAsset(['expires_at' => now($tz)->subDay()->toDateString()]);
    $gallery->rotateViewPassword('herbstlicht');
    $version = $gallery->currentVersion;
    $key = 'galleries/g/a.jpg';
    Storage::disk('media')->put($key, syntheticJpeg(40, 40));

    $previewToken = app(GalleryPreviewPass::class)->issue($gallery, GalleryPreviewPass::LINK_MINUTES);
    $viewPass = app(GalleryViewPass::class)->issue($gallery);
    $imagePass = app(GalleryViewPass::class)->issueForImages($gallery);

    useSurface(Surface::PORTAL);
    $this->get("/galerien/{$gallery->public_id}")->assertNotFound();
    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'herbstlicht'])
        ->assertRedirect()
        ->assertSessionHasErrors(['password' => __('gallery.password_wrong')]);
    $this->get("/galerien/{$gallery->public_id}/download")->assertNotFound();
    $this->get("/galerie-bilder/{$version->public_id}/{$key}?w=400&fmt=jpeg")->assertNotFound();

    useSurface(Surface::API);
    $this->withToken($viewPass)->getJson("/api/galleries/{$gallery->public_id}")->assertNotFound();
    $this->getJson("/api/galleries/{$gallery->public_id}?preview=".urlencode($previewToken))->assertNotFound();
    $this->get("/api/galleries/{$gallery->public_id}/entwurf-bilder/{$key}?w=400&fmt=jpeg&preview=".urlencode($previewToken))->assertNotFound();
    $this->postJson("/api/galleries/{$gallery->public_id}/passwort", ['password' => 'herbstlicht'])
        ->assertStatus(422)
        ->assertJson(['message' => __('gallery.password_wrong')]);
    $this->withToken($viewPass)->postJson("/api/galleries/{$gallery->public_id}/download/link", ['email' => 'gast@example.test', 'size' => 'web'])->assertNotFound();
    $this->get("/api/gallery-versions/{$version->public_id}/images/{$key}?w=400&fmt=jpeg&pass=".urlencode($imagePass))->assertNotFound();
    $this->getJson("/api/gallery-address/{$gallery->public_id}")->assertNotFound();
    $this->getJson("/api/gallery-address/{$gallery->reference()}")->assertNotFound();

    app(RecordGalleryView::class)($gallery, 'visitor-expired', null);
    expect(GalleryView::count())->toBe(0);
});

// ---------- G819-03: Schnellaktion Verlängern ----------

it('extends gallery expiry by days or explicit date, resets reminder, audits and reopens access', function () {
    StudioSettings::query()->update(['timezone' => 'Europe/Berlin']);
    StudioSettings::forgetCurrent();
    $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00', 'Europe/Berlin'));

    $staff = staffMember(StaffRole::Admin);
    $this->actingAs($staff, 'staff');

    $expired = publishedGalleryWithAsset(['expires_at' => '2026-12-18']);
    $expired->forceFill(['expiry_reminded_at' => now()->subDays(12)])->save();

    $soon = publishedGalleryWithAsset(['expires_at' => '2027-01-02'], key: 'galleries/g/b.jpg');
    $soon->forceFill(['expiry_reminded_at' => now()->subDay()])->save();

    $this->post("/galerien/{$expired->public_id}/verlaengern", ['days' => 30])->assertRedirect();
    $expired->refresh();
    expect($expired->expires_at->toDateString())->toBe('2027-01-27')
        ->and($expired->expiry_reminded_at)->toBeNull()
        ->and($expired->lifecycle())->toBe('published');

    expect(AuditLog::query()->where('event', 'gallery.expiry_extended')->where('subject', $expired->public_id)->exists())->toBeTrue();

    $this->post("/galerien/{$soon->public_id}/verlaengern", ['days' => 30])->assertRedirect();
    expect($soon->fresh()->expires_at->toDateString())->toBe('2027-02-01')
        ->and($soon->fresh()->expiry_reminded_at)->toBeNull();

    $this->post("/galerien/{$soon->public_id}/verlaengern", ['expires_at' => '2027-03-31'])->assertRedirect();
    expect($soon->fresh()->expires_at->toDateString())->toBe('2027-03-31');

    // Past date and contradictory payloads refused
    $this->post("/galerien/{$soon->public_id}/verlaengern", ['expires_at' => '2026-12-27'])->assertSessionHasErrors('expires_at');
    $this->post("/galerien/{$soon->public_id}/verlaengern", ['days' => 0])->assertSessionHasErrors('days');
    $this->post("/galerien/{$soon->public_id}/verlaengern", ['days' => 10, 'expires_at' => '2027-04-01'])->assertSessionHasErrors();

    // Unassigned contributor refused
    $contributor = staffMember(StaffRole::Contributor);
    $this->actingAs($contributor, 'staff')
        ->post("/galerien/{$soon->public_id}/verlaengern", ['days' => 14])
        ->assertForbidden();

    // Extended gallery is reachable again on API surface
    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$expired->public_id}")->assertOk();
});

// ---------- G819-04: Liste 50 — Handlungs-Gruppen, Albumstatus, Zahlungssperre, Warnindikatoren ----------

it('builds GalleryRowData with action groups, album state, payment block, warnings and no integer ids', function () {
    $tz = StudioSettings::current()->localTimezone();
    $staff = staffMember(StaffRole::Admin);

    // 1. Draft gallery with shoot date
    $draftCase = ClientCase::factory()->create(['name' => 'Familie Haas']);
    $draftShoot = Shoot::factory()->for($draftCase, 'case')->create(['date' => '2026-12-14']);
    $draft = Gallery::factory()->for($draftCase, 'case')->create(['title' => 'Familie Haas', 'shoot_id' => $draftShoot->id]);

    // 2. Published with album_limit, waiting for couple
    $waiting = publishedGalleryWithAsset(['title' => 'Wartet', 'album_limit' => 40, 'expires_at' => now($tz)->addDays(60)->toDateString()], key: 'galleries/w/1.jpg');

    // 3. Published with submitted album list -> studio ("Du bist dran")
    $submittedCase = ClientCase::factory()->create(['name' => 'Lena & Jonas']);
    $contact = Contact::factory()->create();
    $submittedCase->attachContact($contact, CaseContactRole::Primary);
    $submitted = publishedGalleryWithAsset(['title' => 'Lena & Jonas', 'album_limit' => 30, 'expires_at' => now($tz)->addDays(10)->toDateString()], $submittedCase, 'galleries/s/1.jpg');
    $set = GallerySet::query()->where('gallery_id', $submitted->id)->firstOrFail();
    Asset::factory()->create(['gallery_id' => $submitted->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/s/2.jpg', 'filename' => '2.jpg']);
    $submitted->fresh()->publish();
    $submitted->refresh();

    $albumList = GalleryList::create([
        'gallery_id' => $submitted->id,
        'contact_id' => $contact->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
        'sent_at' => now(),
        'sent_by_contact_id' => $contact->id,
    ]);
    GalleryListItem::create(['gallery_list_id' => $albumList->id, 'asset_key' => 'galleries/s/1.jpg', 'position' => 0]);
    GalleryListItem::create(['gallery_list_id' => $albumList->id, 'asset_key' => 'galleries/s/2.jpg', 'position' => 1]);

    // 4. Published with accepted album list -> client
    $acceptedCase = ClientCase::factory()->create(['name' => 'Abgeschlossen']);
    $acceptedContact = Contact::factory()->create();
    $acceptedCase->attachContact($acceptedContact, CaseContactRole::Primary);
    $accepted = publishedGalleryWithAsset(['title' => 'Akzeptiert', 'album_limit' => 20, 'expires_at' => now($tz)->addDays(60)->toDateString()], $acceptedCase, 'galleries/a/1.jpg');
    GalleryList::create([
        'gallery_id' => $accepted->id,
        'contact_id' => $acceptedContact->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
        'sent_at' => now()->subDay(),
        'accepted_at' => now(),
        'accepted_by_user_id' => $staff->id,
    ]);

    // 5. Published with download_rule = after_payment + open invoice (119000) + views/downloads
    $blockedCase = ClientCase::factory()->create(['name' => 'Verlobung Meier & Kowalski']);
    $invoice = galleryInvoice($blockedCase, 119_000, paid: 0);
    $blocked = publishedGalleryWithAsset([
        'title' => 'Meier & Kowalski',
        'download_rule' => 'after_payment',
        'download_invoice_id' => $invoice->id,
        'expires_at' => now($tz)->addDays(45)->toDateString(),
    ], $blockedCase, 'galleries/b/1.jpg');

    GalleryView::create([
        'gallery_id' => $blocked->id,
        'visitor_identifier' => 'v-1',
        'viewed_on' => now()->toDateString(),
    ]);
    DownloadEvent::create([
        'gallery_version_id' => $blocked->currentVersion->id,
        'asset_key' => 'galleries/b/1.jpg',
        'requester_identifier' => 'v-1',
        'ip' => '127.0.0.1',
        'request_date' => now()->toDateString(),
    ]);

    $props = $this->actingAs($staff, 'staff')->get('/galerien')->assertOk()->viewData('page')['props'];
    expect(integerIdPaths($props))->toBe([]);

    $rows = collect($props['galleries'])->keyBy('id');

    expect($rows[$draft->public_id])->toMatchArray([
        'status' => 'draft',
        'actionGroup' => 'studio',
        'eventDate' => '2026-12-14',
        'albumListStatus' => null,
        'albumSelectedCount' => null,
        'albumLimit' => null,
        'downloadBlockedByPayment' => false,
        'downloadInvoiceOpenAmount' => null,
        'neverViewed' => true,
        'neverDownloaded' => true,
    ]);

    expect($rows[$waiting->public_id])->toMatchArray([
        'status' => 'published',
        'actionGroup' => 'client',
        'albumListStatus' => 'waiting',
        'albumSelectedCount' => 0,
        'albumLimit' => 40,
        'neverViewed' => true,
        'neverDownloaded' => true,
    ]);

    // Submitted album selection beats expiring-soon -> studio
    expect($rows[$submitted->public_id])->toMatchArray([
        'status' => 'published',
        'actionGroup' => 'studio',
        'albumListStatus' => 'submitted',
        'albumSelectedCount' => 2,
        'albumLimit' => 30,
        'expiringWithinDays' => 10,
    ]);

    expect($rows[$accepted->public_id])->toMatchArray([
        'actionGroup' => 'client',
        'albumListStatus' => 'accepted',
        'albumSelectedCount' => 0,
        'albumLimit' => 20,
    ]);

    expect($rows[$blocked->public_id])->toMatchArray([
        'actionGroup' => 'client',
        'downloadBlockedByPayment' => true,
        'downloadInvoiceOpenAmount' => 119_000,
        'viewCount' => 1,
        'downloadCount' => 1,
        'neverViewed' => false,
        'neverDownloaded' => false,
    ]);

    // Partial payment keeps download blocked with reduced open amount
    $invoice->installments()->update(['paid_amount' => 50_000, 'status' => PaymentInstallmentStatus::Partial]);
    $partialRow = collect($this->actingAs($staff, 'staff')->get('/galerien')->viewData('page')['props']['galleries'])
        ->firstWhere('id', $blocked->public_id);
    expect($partialRow)->toMatchArray([
        'downloadBlockedByPayment' => true,
        'downloadInvoiceOpenAmount' => 69_000,
    ]);

    // Full payment clears block and open amount
    $invoice->installments()->update(['paid_amount' => 119_000, 'status' => PaymentInstallmentStatus::Paid]);
    $paidRow = collect($this->actingAs($staff, 'staff')->get('/galerien')->viewData('page')['props']['galleries'])
        ->firstWhere('id', $blocked->public_id);
    expect($paidRow)->toMatchArray([
        'downloadBlockedByPayment' => false,
        'downloadInvoiceOpenAmount' => null,
    ]);
});

// ---------- G819-05: Detail 51 — Kennzahlen "seit gestern" ----------

it('returns 24h recent deltas alongside totals in GalleryRecordController figures', function () {
    $staff = staffMember(StaffRole::Admin);
    $gallery = publishedGalleryWithAsset();
    $version = $gallery->currentVersion;

    // Older than 24h
    $old = now()->subHours(48);
    GalleryView::query()->insert([
        'tenant_id' => $gallery->tenant_id, 'gallery_id' => $gallery->id, 'visitor_identifier' => 'old-1',
        'viewed_on' => $old->toDateString(), 'created_at' => $old, 'updated_at' => $old,
    ]);
    AssetFavorite::query()->insert([
        'tenant_id' => $gallery->tenant_id, 'public_id' => Str::lower(Str::random(24)),
        'gallery_version_id' => $version->id, 'asset_key' => 'galleries/g/a.jpg', 'guest_identifier' => 'old-1',
        'created_at' => $old, 'updated_at' => $old,
    ]);
    DownloadEvent::query()->insert([
        'tenant_id' => $gallery->tenant_id, 'public_id' => Str::lower(Str::random(24)),
        'gallery_version_id' => $version->id, 'asset_key' => 'galleries/g/a.jpg', 'requester_identifier' => 'old-1',
        'ip' => '127.0.0.1', 'request_date' => $old->toDateString(), 'created_at' => $old, 'updated_at' => $old,
    ]);

    // Within 24h
    $recent = now()->subHours(2);
    foreach (['r-1', 'r-2'] as $visitor) {
        GalleryView::query()->insert([
            'tenant_id' => $gallery->tenant_id, 'gallery_id' => $gallery->id, 'visitor_identifier' => $visitor,
            'viewed_on' => $recent->toDateString(), 'created_at' => $recent, 'updated_at' => $recent,
        ]);
    }
    foreach (['r-1', 'r-2', 'r-3'] as $visitor) {
        AssetFavorite::query()->insert([
            'tenant_id' => $gallery->tenant_id, 'public_id' => Str::lower(Str::random(24)),
            'gallery_version_id' => $version->id, 'asset_key' => 'galleries/g/a.jpg', 'guest_identifier' => $visitor,
            'created_at' => $recent, 'updated_at' => $recent,
        ]);
    }
    DownloadEvent::query()->insert([
        'tenant_id' => $gallery->tenant_id, 'public_id' => Str::lower(Str::random(24)),
        'gallery_version_id' => $version->id, 'asset_key' => 'galleries/g/a.jpg', 'requester_identifier' => 'r-1',
        'ip' => '127.0.0.1', 'request_date' => $recent->toDateString(), 'created_at' => $recent, 'updated_at' => $recent,
    ]);

    $props = $this->actingAs($staff, 'staff')->get("/galerien/{$gallery->public_id}")->assertOk()->viewData('page')['props'];

    expect($props['figures'])->toMatchArray([
        'viewed' => 3,
        'marked' => 4,
        'downloaded' => 2,
        'recent' => [
            'viewed' => 2,
            'marked' => 3,
            'downloaded' => 1,
        ],
    ]);

    $draft = Gallery::factory()->create();
    $draftProps = $this->actingAs($staff, 'staff')->get("/galerien/{$draft->public_id}")->assertOk()->viewData('page')['props'];
    expect($draftProps['figures']['recent'])->toBe(['viewed' => 0, 'marked' => 0, 'downloaded' => 0]);
});

// ---------- G819-06: Einstellungen 52 — Vorlage, Abweichungen, Rechnungs-Offenbetrag ----------

it('links presets on apply/save, computes deviations, and exposes single-page settings props without internal ids', function () {
    $staff = staffMember(StaffRole::Admin);
    $this->actingAs($staff, 'staff');

    $case = ClientCase::factory()->create();
    $invoice = galleryInvoice($case, 64_000, paid: 10_000);
    $gallery = Gallery::factory()->for($case, 'case')->create(['expires_at' => now()->addDays(60)->toDateString()]);

    $preset = GalleryPreset::factory()->create([
        'name' => 'Hochzeit Klassik',
        'design' => GalleryPreset::DESIGN,
        'expiry_mode' => 'days',
        'expiry_days' => 90,
        'view_mode' => 'text',
        'download_rule' => 'after_payment',
        'download_sizes' => ['web'],
        'permissions' => [
            'client' => ['favorites' => true, 'comments' => true, 'hide' => true, 'share' => true],
            'guest' => ['favorites' => true, 'comments' => false, 'hide' => false, 'share' => false],
        ],
        'intro_enabled' => true,
        'expiry_reminder' => true,
    ]);

    $this->post("/galerien/{$gallery->public_id}/vorlage-anwenden", ['gallery_preset_id' => $preset->public_id])
        ->assertRedirect();

    $gallery->refresh();
    expect($gallery->gallery_preset_id)->toBe($preset->id)
        ->and($gallery->view_mode)->toBe('text')
        ->and($gallery->download_rule)->toBe('after_payment')
        ->and($gallery->download_sizes)->toBe(['web'])
        ->and($gallery->intro_enabled)->toBeTrue()
        ->and($gallery->expiry_reminder)->toBeTrue();

    $settingsProps = $this->get("/galerien/{$gallery->public_id}/einstellungen")->assertOk()->viewData('page')['props'];
    expect(integerIdPaths($settingsProps))->toBe([])
        ->and($settingsProps['gallery']['preset'])->toBe([
            'id' => $preset->public_id,
            'name' => 'Hochzeit Klassik',
            'deviations' => [],
        ])
        ->and($settingsProps['gallery']['invoices'][0])->toMatchArray([
            'id' => $invoice->public_id,
            'openAmount' => 54_000,
        ])
        ->and($settingsProps['gallery']['downloadBlockedByPayment'])->toBeTrue()
        ->and($settingsProps['gallery']['downloadInvoiceOpenAmount'])->toBe(54_000);

    // Deviating fields are listed; setting view_password is NOT a preset deviation
    $this->patch("/galerien/{$gallery->public_id}", [
        'view_mode' => 'none',
        'intro_enabled' => false,
        'view_password' => 'herbstlicht',
    ])->assertRedirect();

    $afterPatch = $this->get("/galerien/{$gallery->public_id}/einstellungen")->assertOk()->viewData('page')['props'];
    expect($afterPatch['gallery']['preset']['deviations'])->toEqualCanonicalizing(['view_mode', 'intro_enabled']);

    // Saving gallery as new preset links it with 0 deviations
    $this->post("/galerien/{$gallery->public_id}/vorlage", ['name' => 'Eigene Hochzeit'])->assertRedirect();
    $afterSave = $this->get("/galerien/{$gallery->public_id}/einstellungen")->assertOk()->viewData('page')['props'];
    expect($afterSave['gallery']['preset']['name'])->toBe('Eigene Hochzeit')
        ->and($afterSave['gallery']['preset']['deviations'])->toBe([]);

    // New single-page anchors resolve without redirecting
    foreach (['zugang', 'ansehen', 'download', 'erlaubt', 'ablauf'] as $section) {
        $this->get("/galerien/{$gallery->public_id}/einstellungen/{$section}")->assertOk();
    }
});

// ---------- G819-07: Gast ohne Vorschau & Passwort-/PIN-Änderung nur durch Studio ----------

it('denies guest access without preview/view pass and restricts password/pin rotation to studio staff', function () {
    Storage::fake('media');
    $draft = Gallery::factory()->create();
    $set = GallerySet::query()->where('gallery_id', $draft->id)->firstOrFail();
    $asset = Asset::factory()->create(['gallery_id' => $draft->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/d/1.jpg']);
    Storage::disk('media')->put($asset->key, syntheticJpeg(20, 20));

    $other = Gallery::factory()->create();
    $wrongToken = app(GalleryPreviewPass::class)->issue($other, GalleryPreviewPass::BUTTON_MINUTES);

    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$draft->public_id}")->assertNotFound();
    $this->get("/api/galleries/{$draft->public_id}/entwurf-bilder/{$asset->key}?w=400&fmt=jpeg")->assertNotFound();
    $this->getJson("/api/galleries/{$draft->public_id}?preview=".urlencode($wrongToken))->assertNotFound();

    // Published password-protected gallery
    $published = publishedGalleryWithAsset();
    $published->rotateViewPassword('altpasswort');
    $oldPass = app(GalleryViewPass::class)->issue($published);
    $this->getJson("/api/galleries/{$published->public_id}")->assertNotFound();
    $this->withToken($oldPass)->getJson("/api/galleries/{$published->public_id}")->assertOk();

    // Portal client cannot rotate password, PIN or email gate
    useSurface(Surface::PORTAL);
    $contact = Contact::factory()->create();
    $this->actingAs($contact, 'portal');
    expect(fn () => $published->rotateViewPassword('hacked'))->toThrow(HttpException::class);
    expect(fn () => $published->rotateDownloadPin('9999'))->toThrow(HttpException::class);
    expect(fn () => $published->rotateEmailVerification(true))->toThrow(HttpException::class);

    // Staff rotates password -> old view pass is immediately invalid
    auth('portal')->logout();
    useSurface(Surface::ADMIN);
    $staff = staffMember(StaffRole::Admin);
    $this->actingAs($staff, 'staff')
        ->patch("/galerien/{$published->public_id}", ['view_password' => 'neupasswort'])
        ->assertRedirect();

    useSurface(Surface::API);
    $this->withToken($oldPass)->getJson("/api/galleries/{$published->public_id}")->assertNotFound();
});

// ---------- G819-08: Fremder Mandant ----------

it('isolates galleries, presets, invoices, figures and api access across tenants', function () {
    $foreignTenant = '00000000-0000-4000-8000-00000000dead';
    $staff = staffMember(StaffRole::Admin);

    $own = publishedGalleryWithAsset(['title' => 'Eigene Galerie']);
    $ownVersion = $own->currentVersion;

    // Foreign gallery, preset, invoice & rogue cross-tenant view/favorite rows
    $foreignGalleryPublicId = Str::lower(Str::random(24));
    $foreignGalleryId = DB::table('galleries')->insertGetId([
        'tenant_id' => $foreignTenant,
        'public_id' => $foreignGalleryPublicId,
        'title' => 'Fremde Galerie',
        'prefix' => 'fremd-prefix',
        'slug' => 'fremd-slug',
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

    $foreignPresetPublicId = Str::lower(Str::random(24));
    DB::table('gallery_presets')->insert([
        'tenant_id' => $foreignTenant,
        'public_id' => $foreignPresetPublicId,
        'name' => 'Fremde Vorlage',
        'expiry_mode' => 'inherit',
        'is_default' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $foreignInvoicePublicId = Str::lower(Str::random(24));
    DB::table('invoices')->insert([
        'tenant_id' => $foreignTenant,
        'public_id' => $foreignInvoicePublicId,
        'number' => 'RE-FOREIGN-1',
        'issued_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Insert foreign-tenant view/favorite/download rows referencing own gallery/version ids
    DB::table('gallery_views')->insert([
        'tenant_id' => $foreignTenant,
        'gallery_id' => $own->id,
        'visitor_identifier' => 'foreign-v',
        'viewed_on' => now()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('asset_favorites')->insert([
        'tenant_id' => $foreignTenant,
        'public_id' => Str::lower(Str::random(24)),
        'gallery_version_id' => $ownVersion->id,
        'asset_key' => 'galleries/g/a.jpg',
        'guest_identifier' => 'foreign-v',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('download_events')->insert([
        'tenant_id' => $foreignTenant,
        'public_id' => Str::lower(Str::random(24)),
        'gallery_version_id' => $ownVersion->id,
        'asset_key' => 'galleries/g/a.jpg',
        'requester_identifier' => 'foreign-v',
        'ip' => '127.0.0.1',
        'request_date' => now()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($staff, 'staff');

    $indexIds = collect($this->get('/galerien')->assertOk()->viewData('page')['props']['galleries'])->pluck('id')->all();
    expect($indexIds)->toContain($own->public_id)->not->toContain($foreignGalleryPublicId);

    $this->get("/galerien/{$foreignGalleryPublicId}")->assertNotFound();
    $this->post("/galerien/{$foreignGalleryPublicId}/verlaengern", ['days' => 14])->assertNotFound();
    $this->post("/galerien/{$own->public_id}/vorlage-anwenden", ['gallery_preset_id' => $foreignPresetPublicId])->assertNotFound();
    $this->patch("/galerien/{$own->public_id}", ['download_invoice_id' => $foreignInvoicePublicId])->assertSessionHasErrors('download_invoice_id');

    $figures = $this->get("/galerien/{$own->public_id}")->assertOk()->viewData('page')['props']['figures'];
    expect($figures['viewed'])->toBe(0)
        ->and($figures['marked'])->toBe(0)
        ->and($figures['downloaded'])->toBe(0)
        ->and($figures['recent'])->toBe(['viewed' => 0, 'marked' => 0, 'downloaded' => 0]);

    // API surface also isolates foreign tenant
    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageShoots)->create();
    $bearer = 'Bearer '.bearerToken($token);

    $apiIds = collect($this->withHeader('Authorization', $bearer)->getJson('/api/galleries')->assertOk()->json('data'))
        ->pluck('id')->all();
    expect($apiIds)->toContain($own->public_id)->not->toContain($foreignGalleryPublicId);

    $this->withHeader('Authorization', $bearer)->getJson("/api/gallery-records/{$foreignGalleryPublicId}")->assertNotFound();
    $this->withHeader('Authorization', $bearer)->withHeader('Idempotency-Key', 't-foreign-1')
        ->patchJson("/api/gallery-records/{$foreignGalleryPublicId}", ['expires_at' => '2028-01-01'])
        ->assertNotFound();

    expect($foreignGalleryId)->toBeGreaterThan(0);
});

// ---------- G819-09: Zwei Tabs — parallele Änderungen & LiveUpdate ----------

it('keeps partial tab updates orthogonal, versions password rotations atomically, and publishes LiveUpdate', function () {
    Http::fake();
    config([
        'services.mercure.url' => 'http://hub/.well-known/mercure',
        'services.mercure.publisher_key' => 'publisher-key',
    ]);

    $staff = staffMember(StaffRole::Admin);
    $this->actingAs($staff, 'staff');
    $gallery = publishedGalleryWithAsset(['expires_at' => now()->addDays(5)->toDateString()]);

    // Tab 1 changes view_password; Tab 2 patches view_mode + expires_at without sending view_password
    $this->patch("/galerien/{$gallery->public_id}", ['view_password' => 'tab1pass'])->assertRedirect();
    $this->patch("/galerien/{$gallery->public_id}", ['view_mode' => 'text', 'expires_at' => now()->addDays(40)->toDateString()])->assertRedirect();

    $gallery->refresh();
    expect($gallery->view_password)->toBe('tab1pass')
        ->and($gallery->view_mode)->toBe('text');

    // Stale model instance rotating password still increments from DB value, not stale in-memory value
    $tabA = Gallery::findOrFail($gallery->id);
    $tabB = Gallery::findOrFail($gallery->id);
    $before = $tabA->view_password_version;

    $tabA->rotateViewPassword('pass-a');
    $tabB->rotateViewPassword('pass-b');

    expect($gallery->fresh()->view_password_version)->toBe($before + 2)
        ->and($gallery->fresh()->view_password)->toBe('pass-b');

    // Explicit extendExpiry from two tabs is idempotent and publishes LiveUpdate
    Http::fake();
    $target = now()->addDays(90)->toDateString();
    $this->post("/galerien/{$gallery->public_id}/verlaengern", ['expires_at' => $target])->assertRedirect();
    $this->post("/galerien/{$gallery->public_id}/verlaengern", ['expires_at' => $target])->assertRedirect();
    expect($gallery->fresh()->expires_at->toDateString())->toBe($target);
    Http::assertSent(fn (HttpRequest $req) => $req['topic'] === LiveUpdate::topic());

    // Applying a preset also publishes LiveUpdate
    Http::fake();
    $preset = GalleryPreset::factory()->create(['view_mode' => 'logo']);
    $this->post("/galerien/{$gallery->public_id}/vorlage-anwenden", ['gallery_preset_id' => $preset->public_id])->assertRedirect();
    Http::assertSent(fn (HttpRequest $req) => $req['topic'] === LiveUpdate::topic());
});

// ---------- G819-10: API / MCP ----------

it('enforces API and MCP gallery scopes, keeps passwords admin-only, and reopens expired galleries on update', function () {
    useSurface(Surface::API);

    $tz = StudioSettings::current()->localTimezone();
    $case = ClientCase::factory()->create();
    $gallery = publishedGalleryWithAsset(['expires_at' => now($tz)->subDay()->toDateString()], $case);
    $gallery->rotateViewPassword('studio-secret');
    $gallery->rotateDownloadPin('4821');
    $gallery->forceFill(['expiry_reminded_at' => now()->subDays(5)])->save();
    $versionBefore = $gallery->view_password_version;

    // ApiToken with ManageShoots cannot change password/PIN via PATCH
    $apiToken = ApiToken::factory()->withScopes(Capability::ManageShoots)->create();
    $apiBearer = 'Bearer '.bearerToken($apiToken);

    $newExpiry = now()->addDays(30)->toDateString();
    $this->withHeader('Authorization', $apiBearer)
        ->withHeader('Idempotency-Key', 'api-819-1')
        ->patchJson("/api/gallery-records/{$gallery->public_id}", [
            'expires_at' => $newExpiry,
            'view_password' => 'evil-pass',
            'download_pin' => '0000',
        ])
        ->assertOk();

    $gallery->refresh();
    expect($gallery->view_password)->toBe('studio-secret')
        ->and($gallery->download_pin)->toBe('4821')
        ->and($gallery->view_password_version)->toBe($versionBefore)
        ->and($gallery->expires_at->toDateString())->toBe($newExpiry)
        ->and($gallery->expiry_reminded_at)->toBeNull();

    // MCP list_galleries, get_gallery, update_gallery work with ManageShoots
    request()->headers->set('Authorization', $apiBearer);
    $listTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'list_galleries'));
    $getTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'get_gallery'));
    $updateTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_gallery'));

    CrmServer::tool($listTool)->assertOk()->assertSee($gallery->public_id);
    CrmServer::tool($getTool, ['gallery' => $gallery->public_id])->assertOk()->assertSee($gallery->public_id);
    CrmServer::tool($updateTool, ['gallery' => $gallery->public_id, 'expires_at' => now()->addDays(60)->toDateString()])->assertOk();
    expect($gallery->fresh()->expires_at->toDateString())->toBe(now()->addDays(60)->toDateString());

    // Contributor OAuth token without case access gets 403
    $contributor = staffMember(StaffRole::Contributor);
    $contribBearer = 'Bearer '.$contributor->createToken('mcp', [Capability::ManageShoots->value])->plainTextToken;
    $this->withHeader('Authorization', $contribBearer)->getJson("/api/gallery-records/{$gallery->public_id}")->assertForbidden();
    $this->withHeader('Authorization', $contribBearer)->withHeader('Idempotency-Key', 'api-819-2')
        ->patchJson("/api/gallery-records/{$gallery->public_id}", ['expires_at' => now()->addDays(90)->toDateString()])
        ->assertForbidden();

    // Contact token cannot access gallery-records
    $contact = Contact::factory()->create();
    $contactBearer = 'Bearer '.bearerToken($contact);
    $this->withHeader('Authorization', $contactBearer)->getJson("/api/gallery-records/{$gallery->public_id}")->assertForbidden();
});
