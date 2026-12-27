<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\CaseNameOrigin;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\InternalNote;
use App\Enums\StaffRole;
use App\Gallery\Actions\DeleteGallery;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\DraftDeviation;
use App\Media\Models\Asset;
use App\Models\RecentView;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents');
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $this->actingAs($this->owner, 'staff');
    $this->anna = Contact::factory()->create(['name' => 'TEST Paar Anna', 'email' => 'anna@example.test']);
    $this->bert = Contact::factory()->create(['name' => 'TEST Paar Bert', 'email' => 'bert@example.test']);
});

function coupleProject(string $name, ?CaseNameOrigin $origin = null): ClientCase
{
    $project = ClientCase::factory()->create(['name' => $name, 'type' => 'wedding']);
    $project->forceFill(['name_origin' => $origin])->save();
    $project->attachContact(test()->anna, CaseContactRole::Primary);
    $project->attachContact(test()->bert, CaseContactRole::Partner);

    return $project;
}

function eraseAnna(): void
{
    test()->post('/kontakte/'.test()->anna->public_id.'/dsgvo/loeschen')->assertRedirect('/kontakte');
}

function galleryAddressRows(): string
{
    return json_encode([DB::table('galleries')->get(), DB::table('gallery_former_addresses')->get()], JSON_UNESCAPED_UNICODE);
}

function erasedNameRows(): string
{
    return mb_strtolower(json_encode([
        DB::table('galleries')->get(),
        DB::table('gallery_former_addresses')->get(),
        DB::table('internal_notes')->get(),
    ], JSON_UNESCAPED_UNICODE));
}

function guestTitles(Gallery $gallery): array
{
    $gallery = $gallery->fresh();
    useSurface(Surface::API);
    StudioSettings::query()->update(['gallery_home_mode' => 'overview']);
    StudioSettings::forgetCurrent();
    $read = test()->getJson("/api/galleries/{$gallery->public_id}");
    $home = test()->getJson('/api/gallery-home')->assertOk();
    $heading = test()->getJson("/api/gallery-home?adresse={$gallery->prefix}/{$gallery->slug}")->assertOk();

    return [
        [$read->isOk() ? $read->json('gallery.title') : null, $read->content()],
        [collect($home->json('galleries'))->firstWhere('path', "{$gallery->prefix}/{$gallery->slug}")['title'] ?? null, $home->content()],
        [$heading->json('title'), $heading->content()],
    ];
}

function versionFingerprint(GalleryVersion $version): array
{
    return $version->fresh()->only(['public_id', 'version', 'published_at', 'assets', 'design', 'cover_key']);
}

it('rebuilds an automatic title from the contact who stays, everywhere it was shown', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $this->get("/auftraege/{$project->public_id}")->assertOk();
    $this->get("/galerien/{$gallery->public_id}")->assertOk();

    eraseAnna();

    expect($project->fresh()->name)->toBe('TEST Paar Bert — Hochzeit')
        ->and($project->fresh()->name_origin)->toBe(CaseNameOrigin::ContactAndType)
        ->and($gallery->fresh()->title)->toBe('TEST Paar Bert — Hochzeit')
        ->and(RecentView::query()->pluck('title')->all())->each->toBe('TEST Paar Bert — Hochzeit')
        ->and($this->getJson('/suche?q=Paar Anna')->json('results'))->toBe([])
        ->and(json_encode(props("/kontakte/{$this->bert->public_id}")['projects']))->not->toContain('Paar Anna');
});

it('keeps the studio\'s title and leaves address untouched', function () {
    $studio = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);
    $gallery = Gallery::factory()->for($studio, 'case')->create(['title' => 'TEST Anna & Bert']);
    $before = $gallery->fresh()->only(['prefix', 'slug', 'title']);

    eraseAnna();

    expect($studio->fresh()->name)->toBe('TEST Anna & Bert')
        ->and($gallery->fresh()->only(['prefix', 'slug', 'title']))->toBe($before)
        ->and(DB::table('gallery_former_addresses')->count())->toBe(0);
});

it('writes [gelöscht] where nobody stays and leaves the issued invoice as it was', function () {
    $project = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $project->forceFill(['name_origin' => CaseNameOrigin::ContactAndType])->save();
    $project->attachContact($this->anna, CaseContactRole::Primary);
    PaymentPlan::factory()->for(markBooked($project), 'case')->create(['total' => 100000]);
    $invoice = Invoice::create(['number' => 'RE-2026-0001', 'issued_at' => now(), 'contact_id' => $this->anna->id, 'case_id' => $project->id, 'intro' => 'TEST Paar Anna — Hochzeit']);
    $before = $invoice->fresh()->getAttributes();

    eraseAnna();

    expect($project->fresh()->name)->toBe('[gelöscht]')
        ->and($invoice->fresh()->getAttributes())->toBe($before);
});

it('drops the erased person\'s favorite lists and keeps everyone else\'s', function () {
    $project = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);
    $gallery = Gallery::factory()->for($project, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();
    GalleryList::unnamedFor($gallery, $this->anna)->items()->create(['asset_key' => 'a.jpg']);
    $berts = GalleryList::albumFor($gallery, $this->bert);
    $berts->update(['sent_at' => now(), 'sent_by_contact_id' => $this->anna->id]);
    AssetComment::factory()->for($version)->create(['contact_id' => $this->bert->id, 'body' => 'TEST Bitte in Farbe']);

    eraseAnna();

    expect(GalleryList::query()->pluck('contact_id')->all())->toBe([$this->bert->id])
        ->and($berts->fresh()->sent_by_contact_id)->toBeNull()
        ->and(AssetComment::query()->pluck('body')->all())->toBe(['TEST Bitte in Farbe']);
});

it('leaves projects and gallery versions of other studios alone', function () {
    coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $foreign = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $foreign->attachContact(Contact::factory()->create(['name' => 'TEST Paar Anna', 'portal_overrides' => null]), CaseContactRole::Primary);
    $foreign->attachContact(Contact::factory()->create(['name' => 'TEST Paar Carl', 'portal_overrides' => null]), CaseContactRole::Partner);
    GalleryVersion::factory()->create(['title' => 'TEST Paar Anna — Hochzeit']);
    config(['tenancy.tenant_id' => $own]);

    eraseAnna();

    expect(ClientCase::query()->withoutGlobalScopes()->whereKey($foreign->id)->value('name'))->toBe('TEST Paar Anna — Hochzeit')
        ->and(GalleryVersion::query()->withoutGlobalScopes()->pluck('title')->all())->each->toBe('TEST Paar Anna — Hochzeit');
});

it('moves every gallery of the project off the old name, and old links still lead there', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $copied = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $trauung = Gallery::factory()->for($project, 'case')->create(['title' => 'Trauung alt']);
    $trauung->update(['slug' => 'trauung']);
    $copied->publish();
    $trauung->publish();

    eraseAnna();

    expect([$copied->fresh()->reference(), $trauung->fresh()->reference()])
        ->toBe(['test-paar-bert-hochzeit~test-paar-bert-hochzeit', 'test-paar-bert-hochzeit~trauung'])
        ->and(mb_strtolower(galleryAddressRows()))->not->toContain('paar-anna')->not->toContain('paar anna');

    useSurface(Surface::API);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~test-paar-anna-hochzeit')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/test-paar-bert-hochzeit']);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~trauung')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/trauung']);
    $this->getJson('/api/gallery-address/trauung')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/trauung']);
});

it('still finds an old link after the app key changed, through the previous key', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit'])->publish();

    eraseAnna();

    $old = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);

    useSurface(Surface::API);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~test-paar-anna-hochzeit')->assertOk();

    config(['app.previous_keys' => []]);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~test-paar-anna-hochzeit')->assertNotFound();
});

it('answers 404 for an ambiguous or withdrawn former slug', function () {
    foreach ([1, 2] as $n) {
        Gallery::factory()->for(coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType), 'case')
            ->create(['title' => 'TEST Paar Anna — Hochzeit'])->publish();
    }
    $single = Gallery::factory()->for(coupleProject('TEST Paar Anna — Taufe', CaseNameOrigin::ContactAndType), 'case')
        ->create(['title' => 'TEST Paar Anna — Taufe']);
    $single->publish();

    eraseAnna();

    useSurface(Surface::API);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit')->assertNotFound();
    $this->getJson('/api/gallery-address/test-paar-anna-taufe')->assertOk();

    $single->fresh()->forceFill(['unpublished_at' => now()])->save();
    $this->getJson('/api/gallery-address/test-paar-anna-taufe')->assertNotFound();
});

it('takes the title out of deleted-gallery notes and leaves a hand-written note alone', function () {
    $project = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);
    $old = InternalNote::factory()->create(['case_id' => $project->id, 'body' => __('gallery.deleted_note', ['title' => 'TEST Paar Anna — Hochzeit', 'path' => 'exports/galleries/gal_old.json'])]);
    $hand = InternalNote::factory()->create(['case_id' => $project->id, 'body' => 'Galerie „Trauung“ gelöscht. Favoriten und Kommentare: exports/galleries/gal_x.json, Kopie an Bert']);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'Paar Anna Standesamt']);
    app(DeleteGallery::class)($gallery, $this->owner);

    eraseAnna();

    expect($old->fresh()->body)->toBe('Galerie gelöscht. Favoriten und Kommentare: exports/galleries/gal_old.json')
        ->and($hand->fresh()->body)->toBe('Galerie „Trauung“ gelöscht. Favoriten und Kommentare: exports/galleries/gal_x.json, Kopie an Bert')
        ->and(erasedNameRows())->not->toContain('paar anna');
});

it('updates published gallery versions without publishing draft pictures, design or cover', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit', 'listed_on_home' => true]);
    $published = Asset::factory()->create(['gallery_id' => $gallery->id]);
    $version = $gallery->publish();
    $before = versionFingerprint($version);
    $added = Asset::factory()->create(['gallery_id' => $gallery->id]);
    $gallery->update(['design' => ['colour' => 'olive'], 'cover_asset_id' => $added->id]);

    eraseAnna();

    expect($gallery->versions()->count())->toBe(1)
        ->and(versionFingerprint($version))->toEqual($before)
        ->and($version->fresh()->title)->toBe('TEST Paar Bert — Hochzeit')
        ->and(DraftDeviation::of($gallery->fresh()))->toBeTrue();

    foreach (guestTitles($gallery) as [$title, $body]) {
        expect($title)->toBe('TEST Paar Bert — Hochzeit')
            ->and(mb_strtolower($body))->not->toContain('paar anna');
    }

    $read = $this->getJson("/api/galleries/{$gallery->public_id}")->assertOk();
    expect($read->json('gallery.version.assets.*.key'))->toBe([$published->key])
        ->and($read->json('gallery.design.colour'))->not->toBe('olive')
        ->and($read->json('gallery.cover.key'))->not->toBe($added->key);
});

it('handles retention runs that keep or delete galleries when nobody stays', function () {
    $project = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $project->forceFill(['name_origin' => CaseNameOrigin::ContactAndType])->save();
    $project->attachContact($this->anna, CaseContactRole::Primary);
    $copied = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit', 'listed_on_home' => true]);
    $copied->publish();

    app(EraseContactDsgvo::class)($this->anna, null, RetentionPolicyData::fromStored(['name']));

    expect($project->fresh()->name)->toBe('[gelöscht]')
        ->and([$copied->fresh()->title, ...$copied->versions()->pluck('title')])->each->toBe('Galerie')
        ->and($copied->fresh()->reference())->toBe('galerie~galerie')
        ->and(mb_strtolower(galleryAddressRows()))->not->toContain('paar-anna')->not->toContain('paar anna');
});
