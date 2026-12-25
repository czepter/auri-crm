<?php

use App\Crm\Actions\CaptureInquiry;
use App\Crm\Actions\CompleteTask;
use App\Crm\Data\CaptureInquiryData;
use App\Crm\Enums\CaptureChannel;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\CaseNameOrigin;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Task;
use App\Crm\Support\CrmVocabulary;
use App\Enums\StaffRole;
use App\Gallery\Actions\CreateGallery;
use App\Gallery\Actions\DeleteGallery;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\DraftDeviation;
use App\Gallery\Support\GalleryActivity;
use App\Media\Models\Asset;
use App\Models\AuditLog;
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

/** Anna primary, Bert partner; null origin is a project from before the origin was stored. */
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

it('stores the origin the server sees, whatever the form claims', function () {
    $capture = fn (array $overrides) => $this->post('/anfragen', [
        'contact_id' => $this->anna->public_id,
        'project_name' => 'TEST Paar Anna — Hochzeit',
        'type' => 'wedding',
        ...$overrides,
    ])->assertRedirect();

    $capture([]);
    $capture(['project_name' => 'TEST Gut Basthorst']);
    $capture(['contact_id' => null, 'contact_name' => 'TEST Anna', 'contact_email' => 'anna@example.test', 'project_name' => 'TEST Anna — Hochzeit']);

    expect(ClientCase::query()->orderBy('id')->pluck('name_origin')->all())
        ->toBe([CaseNameOrigin::ContactAndType, CaseNameOrigin::Studio, CaseNameOrigin::ContactAndType]);
});

it('gives a web-form inquiry without a title the bare-name origin', function () {
    $project = app(CaptureInquiry::class)(new CaptureInquiryData(
        contact_id: null, contact_name: 'TEST Paar Anna', contact_email: 'anna@example.test', contact_phone: null,
        project_name: 'TEST Paar Anna', type: 'wedding', source: null, captured_via: CaptureChannel::WebForm,
        date: null, inquiry_text: null, referred_by_contact_id: null,
    ), null);

    expect($project->name_origin)->toBe(CaseNameOrigin::Contact);
});

it('turns a renamed title into the studio\'s', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);

    $this->patch("/auftraege/{$project->public_id}", ['name' => 'TEST Paar Anna — Hochzeit'])->assertRedirect();
    expect($project->fresh()->name_origin)->toBe(CaseNameOrigin::ContactAndType);

    $this->patch("/auftraege/{$project->public_id}", ['name' => 'TEST Anna & Bert'])->assertRedirect();
    expect($project->fresh()->name_origin)->toBe(CaseNameOrigin::Studio);
});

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

it('rebuilds a bare-name title from before the origin was stored, for a web-form inquiry only', function () {
    $webForm = coupleProject('TEST Paar Anna');
    Lead::factory()->for($webForm, 'case')->create(['captured_via' => CaptureChannel::WebForm]);
    $byPhone = coupleProject('TEST Paar Anna');
    Lead::factory()->for($byPhone, 'case')->create(['captured_via' => CaptureChannel::Phone]);

    eraseAnna();

    expect($webForm->fresh()->name)->toBe('TEST Paar Bert')
        ->and($byPhone->fresh()->name)->toBe('TEST Paar Anna');
});

it('rebuilds an exact match from before the origin was stored and keeps a near miss', function () {
    $exact = coupleProject('TEST Paar Anna — Hochzeit');
    $typo = coupleProject('TEST Paar Anna — Hochzeitsfeier');
    $otherDash = coupleProject('TEST Paar Anna - Hochzeit');

    eraseAnna();

    expect($exact->fresh()->name)->toBe('TEST Paar Bert — Hochzeit')
        ->and($exact->fresh()->name_origin)->toBe(CaseNameOrigin::ContactAndType)
        ->and($typo->fresh()->name)->toBe('TEST Paar Anna — Hochzeitsfeier')
        ->and($otherDash->fresh()->name)->toBe('TEST Paar Anna - Hochzeit');
});

it('keeps an old title once the contact was renamed after it was built', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit');
    $this->anna->update(['name' => 'TEST Anna Berg']);

    eraseAnna();

    expect($project->fresh()->name)->toBe('TEST Paar Anna — Hochzeit');
});

it('keeps an automatic title once its project type was renamed or changed after it was built', function () {
    $stored = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $legacy = coupleProject('TEST Paar Anna — Hochzeit');
    $changed = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    ProjectType::query()->where('key', 'wedding')->sole()->update(['name' => 'Trauung']);
    app(CrmVocabulary::class)->forget();
    $changed->update(['type' => ProjectType::query()->where('key', '!=', 'wedding')->orderBy('id')->firstOrFail()->key]);

    expect(collect(props("/kontakte/{$this->anna->public_id}")['keptTitles'])->pluck('id')->all())
        ->toEqualCanonicalizing([$stored->public_id, $legacy->public_id, $changed->public_id]);

    eraseAnna();

    expect([$stored->fresh()->name, $legacy->fresh()->name, $changed->fresh()->name])->each->toBe('TEST Paar Anna — Hochzeit');
});

it('keeps a title with a stored origin once the contact was renamed after it was built', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $this->anna->update(['name' => 'TEST Anna Berg']);

    eraseAnna();

    expect($project->fresh()->name)->toBe('TEST Paar Anna — Hochzeit');
});

it('keeps the studio\'s title and names it in the dialog beforehand', function () {
    $studio = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);
    coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $sole = ClientCase::factory()->create(['name' => 'TEST Nur Anna']);
    $sole->attachContact($this->anna, CaseContactRole::Primary);

    expect(props("/kontakte/{$this->anna->public_id}")['keptTitles'])->toBe([['id' => $studio->public_id, 'name' => 'TEST Anna & Bert']]);

    eraseAnna();

    expect($studio->fresh()->name)->toBe('TEST Anna & Bert');
});

it('does the same in the retention run, where the contact stays on the project', function () {
    $automatic = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $studio = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);

    app(EraseContactDsgvo::class)($this->anna, null, RetentionPolicyData::anonymize());

    expect($automatic->fresh()->name)->toBe('TEST Paar Bert — Hochzeit')
        ->and($studio->fresh()->name)->toBe('TEST Anna & Bert');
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

it('leaves a project of another studio alone', function () {
    coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $foreign = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $foreign->attachContact(Contact::factory()->create(['name' => 'TEST Paar Anna', 'portal_overrides' => null]), CaseContactRole::Primary);
    $foreign->attachContact(Contact::factory()->create(['name' => 'TEST Paar Carl', 'portal_overrides' => null]), CaseContactRole::Partner);
    config(['tenancy.tenant_id' => $own]);

    eraseAnna();

    expect(ClientCase::query()->withoutGlobalScopes()->whereKey($foreign->id)->value('name'))->toBe('TEST Paar Anna — Hochzeit');
});

/** Every stored column of the project's galleries and their former addresses, as one string. */
function galleryAddressRows(): string
{
    return json_encode([DB::table('galleries')->get(), DB::table('gallery_former_addresses')->get()], JSON_UNESCAPED_UNICODE);
}

it('moves every gallery of the project off the old name, and old links still lead there', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $copied = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $trauung = Gallery::factory()->for($project, 'case')->create(['title' => 'Trauung alt']);
    $trauung->update(['slug' => 'trauung']);
    $copied->publish();
    $trauung->publish();
    expect([$copied->fresh()->reference(), $trauung->fresh()->reference()])
        ->toBe(['test-paar-anna-hochzeit~test-paar-anna-hochzeit', 'test-paar-anna-hochzeit~trauung']);

    eraseAnna();

    expect([$copied->fresh()->reference(), $trauung->fresh()->reference()])
        ->toBe(['test-paar-bert-hochzeit~test-paar-bert-hochzeit', 'test-paar-bert-hochzeit~trauung'])
        ->and(mb_strtolower(galleryAddressRows()))->not->toContain('paar-anna')->not->toContain('paar anna');

    useSurface(Surface::API);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~test-paar-anna-hochzeit')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/test-paar-bert-hochzeit']);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~trauung-alt')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/trauung']);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~trauung')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/trauung']);
    $this->getJson('/api/gallery-address/trauung')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/trauung']);
});

it('lets a gallery that takes the old address again win over the hashed one', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit'])->publish();

    eraseAnna();

    $newcomer = Gallery::factory()->create(['prefix' => 'test-paar-anna-hochzeit', 'slug' => 'test-paar-anna-hochzeit', 'title' => 'TEST Neu']);
    $newcomer->publish();

    useSurface(Surface::API);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~test-paar-anna-hochzeit')->assertOk()->assertExactJson(['path' => 'test-paar-anna-hochzeit/test-paar-anna-hochzeit']);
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

it('leaves address and title of a studio title alone', function () {
    $project = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Anna & Bert']);
    $before = $gallery->fresh()->only(['prefix', 'slug', 'title']);

    eraseAnna();

    expect($gallery->fresh()->only(['prefix', 'slug', 'title']))->toBe($before)
        ->and(DB::table('gallery_former_addresses')->count())->toBe(0);
});

it('moves the address in the retention run too', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);

    app(EraseContactDsgvo::class)($this->anna, null, RetentionPolicyData::anonymize());

    expect($gallery->fresh()->reference())->toBe('test-paar-bert-hochzeit~test-paar-bert-hochzeit')
        ->and(mb_strtolower(galleryAddressRows()))->not->toContain('paar-anna');
});

/** galleries, gallery_former_addresses and internal_notes, as one lowercase string. */
function erasedNameRows(): string
{
    return mb_strtolower(json_encode([
        DB::table('galleries')->get(),
        DB::table('gallery_former_addresses')->get(),
        DB::table('internal_notes')->get(),
    ], JSON_UNESCAPED_UNICODE));
}

it('still leads a slug-only link from before prefixes to the new address', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit'])->publish();

    eraseAnna();

    expect(erasedNameRows())->not->toContain('paar-anna')->not->toContain('paar anna');

    useSurface(Surface::API);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit')->assertOk()->assertExactJson(['path' => 'test-paar-bert-hochzeit/test-paar-bert-hochzeit']);

    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit')->assertNotFound();
    config(['tenancy.tenant_id' => $own]);
});

it('keeps every earlier slug-only link working across two erasures', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $carl = Contact::factory()->create(['name' => 'TEST Paar Carl']);
    $project->attachContact($carl, CaseContactRole::Payer);
    Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit'])->publish();

    eraseAnna();
    app(EraseContactDsgvo::class)($this->bert->fresh());

    expect(erasedNameRows())->not->toContain('paar-anna')->not->toContain('paar-bert')->not->toContain('paar bert');

    useSurface(Surface::API);
    foreach (['test-paar-anna-hochzeit', 'test-paar-bert-hochzeit'] as $slug) {
        $this->getJson("/api/gallery-address/{$slug}")->assertOk()->assertExactJson(['path' => 'test-paar-carl-hochzeit/test-paar-carl-hochzeit']);
    }
});

it('answers 404 for a slug-only link two galleries have or had', function () {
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

    Gallery::factory()->create(['slug' => 'test-paar-anna-taufe', 'title' => 'TEST Neu'])->publish();
    $this->getJson('/api/gallery-address/test-paar-anna-taufe')->assertNotFound();
});

it('keeps a withdrawn gallery at 404 under its former slug', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $gallery->publish();

    eraseAnna();

    useSurface(Surface::API);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit')->assertOk();

    $gallery->fresh()->forceFill(['unpublished_at' => now()])->save();
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit')->assertNotFound();
});

it('takes the title out of deleted-gallery notes and leaves a hand-written note alone', function () {
    $project = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);
    $old = InternalNote::factory()->create(['case_id' => $project->id, 'body' => __('gallery.deleted_note', ['title' => 'TEST Paar Anna — Hochzeit', 'path' => 'exports/galleries/gal_old.json'])]);
    $hand = InternalNote::factory()->create(['case_id' => $project->id, 'body' => 'Galerie „Trauung“ gelöscht. Favoriten und Kommentare: exports/galleries/gal_x.json, Kopie an Bert']);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'Paar Anna Standesamt']);
    app(DeleteGallery::class)($gallery, $this->owner);

    eraseAnna();

    expect($old->fresh()->body)->toBe('Galerie gelöscht. Favoriten und Kommentare: exports/galleries/gal_old.json')
        ->and($project->notes()->where('body', 'like', "%{$gallery->public_id}%")->value('body'))
        ->toBe("Galerie gelöscht. Favoriten und Kommentare: exports/galleries/{$gallery->public_id}.json")
        ->and($hand->fresh()->body)->toBe('Galerie „Trauung“ gelöscht. Favoriten und Kommentare: exports/galleries/gal_x.json, Kopie an Bert')
        ->and(erasedNameRows())->not->toContain('paar anna');
});

it('takes the title out of deleted-gallery notes in a retention run that keeps the notes', function () {
    $project = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $project->attachContact($this->anna, CaseContactRole::Primary);
    $note = InternalNote::factory()->create(['case_id' => $project->id, 'body' => __('gallery.deleted_note', ['title' => 'TEST Paar Anna — Hochzeit', 'path' => 'exports/galleries/gal_old.json'])]);

    app(EraseContactDsgvo::class)($this->anna, null, RetentionPolicyData::fromStored(['name']));

    expect($note->fresh()->body)->toBe('Galerie gelöscht. Favoriten und Kommentare: exports/galleries/gal_old.json')
        ->and(erasedNameRows())->not->toContain('paar anna');
});

it('writes no gallery title into the audit log on create and delete', function () {
    $project = ClientCase::factory()->create();
    $gallery = app(CreateGallery::class)(['title' => 'TEST Paar Anna — Hochzeit'], $project, null, $this->owner);
    app(DeleteGallery::class)($gallery, $this->owner);

    $logs = AuditLog::query()->whereIn('event', ['gallery.created', 'gallery.deleted'])->get();

    expect($logs)->toHaveCount(2)
        ->and(mb_strtolower($logs->toJson(JSON_UNESCAPED_UNICODE)))->not->toContain('paar anna')
        ->and($logs->firstWhere('event', 'gallery.deleted')->context)->toBe(['export' => DeleteGallery::exportPath($gallery->public_id)]);
});

it('writes no task title into the audit log on complete and reopen', function () {
    $project = ClientCase::factory()->create();
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $task = Task::factory()->create(['case_id' => $project->id, 'title' => GalleryActivity::taskTitle($gallery)]);

    app(CompleteTask::class)($task, $this->owner);
    app(CompleteTask::class)->reopen($task->fresh(), $this->owner);

    $logs = AuditLog::query()->whereIn('event', ['task.completed', 'task.reopened'])->get();

    expect($logs)->toHaveCount(2)
        ->and(mb_strtolower($logs->toJson(JSON_UNESCAPED_UNICODE)))->not->toContain('paar anna')
        ->and($logs->pluck('subject')->unique()->all())->toBe([$task->public_id])
        ->and($logs->pluck('case_id')->unique()->all())->toBe([$project->id]);
});

/**
 * What guests read on the api surface: the gallery itself (null behind a
 * password), its home-page tile and the password page's heading, each with
 * its whole response.
 *
 * @return list<array{0: ?string, 1: string}>
 */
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

/** @return array<string, mixed> */
function versionFingerprint(GalleryVersion $version): array
{
    return $version->fresh()->only(['public_id', 'version', 'published_at', 'assets', 'design', 'cover_key']);
}

it('serves the new title to guests of a published gallery, in every version, with nothing left to publish', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit', 'listed_on_home' => true]);
    $first = $gallery->publish();
    $second = $gallery->publish();
    $before = [versionFingerprint($first), versionFingerprint($second)];

    eraseAnna();

    expect($gallery->versions()->pluck('title')->all())->toBe(['TEST Paar Bert — Hochzeit', 'TEST Paar Bert — Hochzeit'])
        ->and([versionFingerprint($first), versionFingerprint($second)])->toEqual($before)
        ->and(DraftDeviation::of($gallery->fresh()))->toBeFalse();

    foreach (guestTitles($gallery) as [$title, $body]) {
        expect($title)->toBe('TEST Paar Bert — Hochzeit')
            ->and(mb_strtolower($body))->not->toContain('paar anna');
    }
});

it('keeps unpublished pictures, design and cover unpublished while the published title follows', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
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

    useSurface(Surface::API);
    $read = $this->getJson("/api/galleries/{$gallery->public_id}")->assertOk();
    expect($read->json('gallery.version.assets.*.key'))->toBe([$published->key])
        ->and($read->json('gallery.design.colour'))->not->toBe('olive')
        ->and($read->json('gallery.cover.key'))->not->toBe($added->key);
});

it('renames only the published title once the studio renamed the draft without publishing', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $version = $gallery->publish();
    $gallery->update(['title' => 'TEST Hochzeit am See']);

    eraseAnna();

    expect($gallery->fresh()->title)->toBe('TEST Hochzeit am See')
        ->and($version->fresh()->title)->toBe('TEST Paar Bert — Hochzeit')
        ->and(DraftDeviation::of($gallery->fresh()))->toBeTrue();
});

it('leaves a gallery title of the studio\'s own in draft and versions', function () {
    $automatic = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $own = Gallery::factory()->for($automatic, 'case')->create(['title' => 'TEST Trauung Paar Anna']);
    $own->publish();
    $studio = coupleProject('TEST Anna & Bert', CaseNameOrigin::Studio);
    $copied = Gallery::factory()->for($studio, 'case')->create(['title' => 'TEST Anna & Bert']);
    $copied->publish();

    eraseAnna();

    expect([$own->fresh()->title, $own->versions()->value('title')])->each->toBe('TEST Trauung Paar Anna')
        ->and([$copied->fresh()->title, $copied->versions()->value('title')])->each->toBe('TEST Anna & Bert');
});

it('serves the new title on the home tile and the password page of a gallery behind a password', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit', 'listed_on_home' => true]);
    $gallery->publish();
    $gallery->rotateViewPassword('basthorst2026');

    eraseAnna();

    [$read, $tile, $heading] = guestTitles($gallery);
    expect($read[0])->toBeNull()
        ->and([$tile[0], $heading[0]])->each->toBe('TEST Paar Bert — Hochzeit')
        ->and(mb_strtolower($tile[1].$heading[1]))->not->toContain('paar anna');
});

it('renames the versions of withdrawn and expired galleries too', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $withdrawn = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $withdrawn->publish();
    $withdrawn->forceFill(['unpublished_at' => now()])->save();
    $expired = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $expired->publish();
    $expired->update(['expires_at' => now()->subDay()]);

    eraseAnna();

    expect(GalleryVersion::query()->pluck('title')->all())->toBe(['TEST Paar Bert — Hochzeit', 'TEST Paar Bert — Hochzeit']);
});

it('leaves the versions of other projects and other studios alone', function () {
    coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $other = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $other->attachContact(Contact::factory()->create(['name' => 'TEST Paar Anna']), CaseContactRole::Primary);
    $other->attachContact(Contact::factory()->create(['name' => 'TEST Paar Carl']), CaseContactRole::Partner);
    $ours = Gallery::factory()->for($other, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $ours->publish();
    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    GalleryVersion::factory()->create(['title' => 'TEST Paar Anna — Hochzeit']);
    config(['tenancy.tenant_id' => $own]);

    eraseAnna();

    expect(GalleryVersion::query()->withoutGlobalScopes()->pluck('title')->all())->each->toBe('TEST Paar Anna — Hochzeit')
        ->and($ours->fresh()->title)->toBe('TEST Paar Anna — Hochzeit');
});

it('rebuilds draft and published title from the contact who stays in the retention run', function () {
    $project = coupleProject('TEST Paar Anna — Hochzeit', CaseNameOrigin::ContactAndType);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit']);
    $version = $gallery->publish();

    app(EraseContactDsgvo::class)($this->anna, null, RetentionPolicyData::fromStored(['name']));

    expect([$gallery->fresh()->title, $version->fresh()->title])->each->toBe('TEST Paar Bert — Hochzeit')
        ->and($gallery->fresh()->reference())->toBe('test-paar-bert-hochzeit~test-paar-bert-hochzeit')
        ->and(DraftDeviation::of($gallery->fresh()))->toBeFalse();
});

it('calls the gallery Galerie and moves its address off the name in a retention run that keeps galleries and nobody stays', function () {
    $project = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $project->forceFill(['name_origin' => CaseNameOrigin::ContactAndType])->save();
    $project->attachContact($this->anna, CaseContactRole::Primary);
    $copied = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit', 'listed_on_home' => true]);
    $copied->publish();
    $copied->publish();
    $own = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Trauung']);
    $own->publish();

    app(EraseContactDsgvo::class)($this->anna, null, RetentionPolicyData::fromStored(['name']));

    expect($project->fresh()->name)->toBe('[gelöscht]')
        ->and([$copied->fresh()->title, ...$copied->versions()->pluck('title')])->each->toBe('Galerie')
        ->and([$own->fresh()->title, $own->versions()->value('title')])->each->toBe('TEST Trauung')
        ->and([$copied->fresh()->reference(), $own->fresh()->reference()])->toBe(['galerie~galerie', 'galerie~test-trauung'])
        ->and(DraftDeviation::of($copied->fresh()))->toBeFalse()
        ->and(mb_strtolower(galleryAddressRows()))->not->toContain('paar-anna')->not->toContain('paar anna');

    foreach (guestTitles($copied) as [$title, $body]) {
        expect($title)->toBe('Galerie')
            ->and(mb_strtolower($body))->not->toContain('paar anna');
    }
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~test-paar-anna-hochzeit')->assertOk()->assertExactJson(['path' => 'galerie/galerie']);
    $this->getJson('/api/gallery-address/test-paar-anna-hochzeit~test-trauung')->assertOk()->assertExactJson(['path' => 'galerie/test-trauung']);
});

it('leaves no gallery and no version behind in a retention run that deletes galleries', function () {
    $project = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding']);
    $project->attachContact($this->anna, CaseContactRole::Primary);
    Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Paar Anna — Hochzeit'])->publish();

    app(EraseContactDsgvo::class)($this->anna, null, RetentionPolicyData::fromStored(['name', 'galleries']));

    expect($project->fresh()->name)->toBe('[gelöscht]')
        ->and(Gallery::query()->count())->toBe(0)
        ->and(GalleryVersion::query()->count())->toBe(0);
});
