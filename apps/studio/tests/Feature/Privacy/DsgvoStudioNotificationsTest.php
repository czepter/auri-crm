<?php

use App\Crm\Actions\NotifyStudio;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\CaseNameOrigin;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Notifications\Studio\InquiryReceived;
use App\Enums\StaffRole;
use App\Gallery\Actions\NotifyStudioOfEngagement;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Notifications\AssetFavorited;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Enums\TelegramEvent;
use App\Notifications\Models\InAppNotification;
use App\Notifications\Models\TelegramPending;
use App\Notifications\NotificationService;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use App\Privacy\Models\DsgvoRequest;
use App\Privacy\Notifications\Studio\DsgvoRequested;
use App\Privacy\Notifications\Studio\RetentionFailed;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\Studio\QuoteAccepted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents');
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
});

it('records case_id on gallery engagement notifications and contact public_id on DsgvoRequested', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project = ClientCase::factory()->create(['name' => 'Lena Meier — Hochzeit']);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => $project->name]);
    $version = GalleryVersion::factory()->for($gallery)->create();
    $comment = AssetComment::factory()->for($version)->create(['contact_id' => $contact->id, 'body' => 'Wunderschön']);
    $favorite = AssetFavorite::factory()->for($version)->create(['contact_id' => $contact->id]);
    $dsgvo = DsgvoRequest::create(['contact_id' => $contact->id, 'kind' => DsgvoRequest::ERASURE]);

    app(NotifyStudioOfEngagement::class)(new AssetCommented($gallery, $comment));
    app(NotifyStudioOfEngagement::class)(new AssetFavorited($gallery, $favorite));
    app(NotifyStudio::class)(new DsgvoRequested($dsgvo));

    expect(InAppNotification::where('type', AssetCommented::class)->where('notifiable_id', $this->owner->id)->sole()->case_id)->toBe($project->id)
        ->and(InAppNotification::where('type', AssetFavorited::class)->where('notifiable_id', $this->owner->id)->sole()->case_id)->toBe($project->id)
        ->and(InAppNotification::where('type', DsgvoRequested::class)->where('notifiable_id', $this->owner->id)->sole()->data['contact'])->toBe($contact->public_id);
});

it('scrubs and deletes studio notifications on manual DSGVO erasure while preserving other contacts and custom gallery titles', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);

    $shared = ClientCase::factory()->create(['name' => 'Lena Meier — Hochzeit', 'type' => 'wedding']);
    $shared->forceFill(['name_origin' => CaseNameOrigin::ContactAndType])->save();
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($tom, CaseContactRole::Partner);
    $lead = Lead::factory()->for($shared, 'case')->create();
    $quote = Quote::factory()->for($shared, 'case')->create(['number' => 'AN-2026-001']);

    $autoGallery = Gallery::factory()->for($shared, 'case')->create(['title' => $shared->name]);
    $autoVersion = GalleryVersion::factory()->for($autoGallery)->create();
    $customGallery = Gallery::factory()->for($shared, 'case')->create(['title' => 'Abendlicht am See']);
    $customVersion = GalleryVersion::factory()->for($customGallery)->create();

    $lenaGuest = GalleryGuest::forGallery($autoGallery, 'lena@example.test', 'Lena Meier');
    $lenaComment = AssetComment::factory()->for($autoVersion)->create(['contact_id' => $lena->id, 'body' => 'Geheimer Kommentar von Lena']);
    $lenaGuestComment = AssetComment::factory()->for($autoVersion)->create(['contact_id' => null, 'guest_identifier' => $lenaGuest->identifier, 'body' => 'Gast-Kommentar von Lena']);
    $tomComment = AssetComment::factory()->for($autoVersion)->create(['contact_id' => $tom->id, 'body' => 'Toms Kommentar bleibt']);
    $tomAutoFav = AssetFavorite::factory()->for($autoVersion)->create(['contact_id' => $tom->id]);
    $tomCustomFav = AssetFavorite::factory()->for($customVersion)->create(['contact_id' => $tom->id]);

    $dsgvo = DsgvoRequest::create(['contact_id' => $lena->id, 'kind' => DsgvoRequest::ERASURE]);

    $engagement = app(NotifyStudioOfEngagement::class);
    $engagement(new AssetCommented($autoGallery, $lenaComment));
    $engagement(new AssetCommented($autoGallery, $lenaGuestComment));
    $engagement(new AssetCommented($autoGallery, $tomComment));
    $engagement(new AssetFavorited($autoGallery, $tomAutoFav));
    $engagement(new AssetFavorited($customGallery, $tomCustomFav));

    app(NotifyStudio::class)(new InquiryReceived($lead));
    app(NotifyStudio::class)(new QuoteAccepted($quote));
    app(NotifyStudio::class)(new DsgvoRequested($dsgvo));
    app(NotificationService::class)->send($this->owner, new RetentionFailed($lena));

    // Legacy DsgvoRequested row written before `contact` key existed (matched via url).
    InAppNotification::create([
        'notifiable_type' => User::class,
        'notifiable_id' => $this->owner->id,
        'type' => DsgvoRequested::class,
        'data' => ['title' => 'Datenschutz-Anfrage', 'body' => 'Lena Meier · Löschung', 'url' => "/kontakte/{$lena->public_id}"],
    ]);

    TelegramPending::create([
        'user_id' => $this->owner->id,
        'event' => TelegramEvent::Drafts->value,
        'title' => 'Entwurf wartet',
        'line' => 'Lena Meier — Hochzeit',
        'url' => "/anfragen/{$shared->public_id}",
        'count' => 1,
    ]);
    TelegramPending::create([
        'user_id' => $this->owner->id,
        'event' => TelegramEvent::Reply->value,
        'title' => 'Kundenantwort eingegangen',
        'line' => 'Lena Meier',
        'url' => "/kontakte/{$lena->public_id}",
        'count' => 1,
    ]);

    app(EraseContactDsgvo::class)($lena, $this->owner);

    $response = $this->actingAs($this->owner, 'staff')
        ->withHeader('X-Inertia', 'true')
        ->get('/benachrichtigungen')
        ->assertOk();

    $pageJson = json_encode($response->json('props.notifications'), JSON_UNESCAPED_UNICODE);
    expect($pageJson)
        ->not->toContain('Lena Meier')
        ->not->toContain('Geheimer Kommentar von Lena')
        ->not->toContain('Gast-Kommentar von Lena')
        ->toContain('Toms Kommentar bleibt')
        ->toContain('Tom Kowalski — Hochzeit');

    $ownerRows = InAppNotification::where('notifiable_type', User::class)->where('notifiable_id', $this->owner->id)->get();

    expect($ownerRows->where('type', DsgvoRequested::class))->toHaveCount(0)
        ->and($ownerRows->where('type', RetentionFailed::class))->toHaveCount(0)
        ->and($ownerRows->where('type', AssetCommented::class)->pluck('data.comment_public_id')->all())->toBe([$tomComment->public_id])
        ->and($ownerRows->where('type', AssetCommented::class)->sole()->data['gallery_title'])->toBe('Tom Kowalski — Hochzeit')
        ->and($ownerRows->where('type', AssetFavorited::class)->firstWhere('data.gallery_public_id', $autoGallery->public_id)->data['gallery_title'])->toBe('Tom Kowalski — Hochzeit')
        ->and($ownerRows->where('type', AssetFavorited::class)->firstWhere('data.gallery_public_id', $customGallery->public_id)->data['gallery_title'])->toBe('Abendlicht am See');

    expect(TelegramPending::query()->pluck('line')->all())->toBe(['Tom Kowalski — Hochzeit']);
});

it('removes automatic gallery titles and erased comments from studio notifications on retention erasure and surviving booked projects', function () {
    StudioSettings::query()->update([
        'retention_months' => 12,
        'retention_policy' => RetentionPolicyData::anonymize()->removed(),
    ]);
    StudioSettings::forgetCurrent();

    $contact = Contact::factory()->create(['name' => 'Mara Lindner', 'email' => 'mara@example.test']);
    $project = ClientCase::factory()->create(['name' => 'Mara Lindner — Portrait']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $lead = Lead::factory()->for($project, 'case')->create(['inquiry_text' => 'Portrait im Herbst']);
    $project->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subMonths(14)])->save();
    DB::table('leads')->where('id', $lead->id)->update(['updated_at' => now()->subMonths(14)]);

    $autoGallery = Gallery::factory()->for($project, 'case')->create(['title' => $project->name]);
    $version = GalleryVersion::factory()->for($autoGallery)->create();
    $comment = AssetComment::factory()->for($version)->create(['contact_id' => $contact->id, 'body' => 'Maras privater Wunsch']);
    $guestFav = AssetFavorite::factory()->for($version)->create(['contact_id' => null, 'guest_identifier' => 'other-guest']);

    app(NotifyStudioOfEngagement::class)(new AssetCommented($autoGallery, $comment));
    app(NotifyStudioOfEngagement::class)(new AssetFavorited($autoGallery, $guestFav));
    app(NotifyStudio::class)(new InquiryReceived($lead));

    // Also verify a booked sole-contact project whose gallery is deleted while the project survives.
    $bookedContact = Contact::factory()->create(['name' => 'Klara Voigt', 'email' => 'klara@example.test']);
    $booked = ClientCase::factory()->create(['name' => 'Klara Voigt — Hochzeit']);
    $booked->attachContact($bookedContact, CaseContactRole::Primary);
    PaymentPlan::factory()->for(markBooked($booked), 'case')->create(['total' => 50000]);
    $bookedGallery = Gallery::factory()->for($booked, 'case')->create(['title' => $booked->name]);
    $bookedVersion = GalleryVersion::factory()->for($bookedGallery)->create();
    $otherFav = AssetFavorite::factory()->for($bookedVersion)->create(['contact_id' => null, 'guest_identifier' => 'stranger']);
    app(NotifyStudioOfEngagement::class)(new AssetFavorited($bookedGallery, $otherFav));

    $this->artisan('retention:erase')->assertSuccessful();
    app(EraseContactDsgvo::class)($bookedContact, $this->owner);

    $response = $this->actingAs($this->owner, 'staff')
        ->withHeader('X-Inertia', 'true')
        ->get('/benachrichtigungen')
        ->assertOk();

    expect($response->getContent())
        ->not->toContain('Mara Lindner')
        ->not->toContain('Maras privater Wunsch')
        ->not->toContain('Klara Voigt');

    $favs = InAppNotification::where('notifiable_type', User::class)
        ->where('notifiable_id', $this->owner->id)
        ->where('type', AssetFavorited::class)
        ->get();

    expect($favs->firstWhere('data.gallery_public_id', $autoGallery->public_id)->data['gallery_title'])->toBe('[gelöscht]')
        ->and($favs->firstWhere('data.gallery_public_id', $bookedGallery->public_id)->data['gallery_title'])->toBe('[gelöscht]');
});

it('replaces erased names only as whole words so other contacts in telegram or notifications stay intact', function () {
    $jan = Contact::factory()->create(['name' => 'Jan', 'email' => 'jan@example.test']);
    $janine = Contact::factory()->create(['name' => 'Janine Müller', 'email' => 'janine@example.test']);

    TelegramPending::create([
        'user_id' => $this->owner->id,
        'event' => TelegramEvent::Reply,
        'title' => 'Nachricht von Janine Müller',
        'line' => 'Janine Müller hat geschrieben',
        'url' => "/kontakte/{$janine->public_id}",
    ]);
    TelegramPending::create([
        'user_id' => $this->owner->id,
        'event' => TelegramEvent::Reply,
        'title' => 'Nachricht von Jan',
        'line' => 'Jan hat geantwortet',
        'url' => '/posteingang',
    ]);

    app(EraseContactDsgvo::class)($jan, $this->owner);

    $rows = TelegramPending::query()->orderBy('id')->get();
    expect($rows[0]->title)->toBe('Nachricht von Janine Müller')
        ->and($rows[0]->line)->toBe('Janine Müller hat geschrieben')
        ->and($rows[1]->title)->toBe('Nachricht von [gelöscht]')
        ->and($rows[1]->line)->toBe('[gelöscht] hat geantwortet');
});

it('redacts German genitive forms of erased names without touching unrelated names', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    Contact::factory()->create(['name' => 'Lena Meiersen', 'email' => 'meiersen@example.test']);

    TelegramPending::create([
        'user_id' => $this->owner->id,
        'event' => TelegramEvent::Reply,
        'title' => 'Lena Meiers Anfrage',
        'line' => 'Lena Meier’s Rückmeldung zu Lena Meiersen',
        'url' => '/posteingang',
    ]);

    app(EraseContactDsgvo::class)($lena, $this->owner);

    $row = TelegramPending::query()->sole();
    expect($row->title)->toBe('[gelöscht] Anfrage')
        ->and($row->line)->toBe('[gelöscht] Rückmeldung zu Lena Meiersen');
});
