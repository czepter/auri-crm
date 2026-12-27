<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Models\InAppNotification;
use App\Payments\Models\Invoice;
use App\Privacy\Actions\ApplyRetention;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use App\Privacy\Notifications\Studio\RetentionFailed;
use App\Privacy\Support\RetentionCandidates;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function retentionMonths(?int $months, ?RetentionPolicyData $policy = null): void
{
    StudioSettings::query()->update(['retention_months' => $months, 'retention_policy' => $policy?->removed()]);
    StudioSettings::forgetCurrent();
}

function inquiry(?LeadOutcome $outcome = LeadOutcome::Lost, int $idleMonths = 13): Contact
{
    $contact = Contact::factory()->create();
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $lead = Lead::factory()->for($project, 'case')->create(['inquiry_text' => 'Hochzeit im Mai']);

    $outcome === null || $project->forceFill(['close_outcome' => $outcome, 'closed_at' => now()->subMonths($idleMonths)])->save();
    DB::table('leads')->where('id', $lead->id)->update(['updated_at' => now()->subMonths($idleMonths)]);

    return $contact;
}

function erased(Contact $contact): bool
{
    return $contact->fresh()->isDsgvoErased();
}

/** The erasure of $contact throws where it writes the contact row, after everything else of theirs is gone. */
function failErasureOf(Contact $contact): void
{
    Contact::updating(fn (Contact $updated) => $updated->is($contact) ? throw new RuntimeException('erasure failed') : null);
}

it('erases nothing while the setting is off', function () {
    $contact = inquiry();

    $this->artisan('retention:erase')->assertSuccessful();

    expect(erased($contact))->toBeFalse();
});

it('anonymizes lost and declined inquiries past the deadline, once, keeping the lead for the reports', function () {
    retentionMonths(12);
    $lost = inquiry(LeadOutcome::Lost);
    $declined = inquiry(LeadOutcome::Declined);

    $this->artisan('retention:erase')->assertSuccessful();
    $this->artisan('retention:erase')->assertSuccessful();

    expect(erased($lost))->toBeTrue()
        ->and(erased($declined))->toBeTrue()
        ->and(Lead::query()->count())->toBe(2)
        ->and(Lead::query()->whereNotNull('inquiry_text')->count())->toBe(0)
        ->and(ClientCase::query()->where('name', '[gelöscht]')->count())->toBe(2)
        ->and(AuditLog::query()->where('event', 'retention.erased')->sole()->context)->toBe(['count' => 2, 'months' => 12]);
});

it('keeps uploaded contracts past the deadline and deletes the other uploads', function () {
    Storage::fake('documents');
    retentionMonths(12);
    $contact = inquiry();
    [$contract, $other] = array_map(fn (LegacyDocumentType $type) => LegacyDocument::factory()->create([
        'type' => $type, 'contact_id' => $contact->id, 'file_path' => "legacy-documents/t/{$type->value}.pdf",
    ]), [LegacyDocumentType::Contract, LegacyDocumentType::Other]);
    Storage::disk('documents')->put($contract->file_path, 'x');
    Storage::disk('documents')->put($other->file_path, 'x');

    $this->artisan('retention:erase')->assertSuccessful();

    expect(erased($contact))->toBeTrue()
        ->and(LegacyDocument::pluck('id')->all())->toBe([$contract->id]);
    expect(Storage::disk('documents')->allFiles())->toBe([$contract->file_path]);
});

it('keeps open and closed inquiries and those within the deadline', function () {
    retentionMonths(12);
    $kept = [inquiry(null), inquiry(LeadOutcome::Closed), inquiry(LeadOutcome::Lost, 11)];

    $this->artisan('retention:erase')->assertSuccessful();

    expect(array_map(erased(...), $kept))->toBe([false, false, false]);
});

it('keeps a contact with a booked project', function () {
    retentionMonths(12);
    $contact = inquiry();
    $booked = ClientCase::factory()->create();
    $booked->attachContact($contact, CaseContactRole::Primary);
    markBooked($booked);

    $this->artisan('retention:erase')->assertSuccessful();

    expect(erased($contact))->toBeFalse();
});

it('keeps a contact who has an invoice, directly or through a project', function () {
    retentionMonths(12);
    $direct = inquiry();
    Invoice::create(['number' => 'RE-1', 'issued_at' => now(), 'contact_id' => $direct->id]);
    $viaProject = inquiry();
    Invoice::create(['number' => 'RE-2', 'issued_at' => now(), 'case_id' => $viaProject->cases()->sole()->id]);

    $this->artisan('retention:erase')->assertSuccessful();

    expect(erased($direct))->toBeFalse()->and(erased($viaProject))->toBeFalse();
});

it('shows the page and saves the deadline for the owner only', function () {
    $this->actingAs(staffMember(StaffRole::Manager), 'staff')->get('/einstellungen/aufbewahrung')->assertNotFound();
    $this->actingAs(staffMember(StaffRole::Manager), 'staff')->patch('/einstellungen/aufbewahrung', ['retention_months' => 6])->assertNotFound();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $this->get('/einstellungen/aufbewahrung')->assertOk()->assertInertia(fn ($page) => $page->where('months', null));
    $this->patch('/einstellungen/aufbewahrung', ['retention_months' => 6, 'policy' => ['name' => true, 'text' => true, 'messages' => true, 'offers' => true, 'galleries' => true, 'order' => false]])->assertRedirect();
    expect(StudioSettings::current()->retention_months)->toBe(6);

    $this->patch('/einstellungen/aufbewahrung', ['retention_months' => 121])->assertSessionHasErrors('retention_months');
    $this->patch('/einstellungen/aufbewahrung', ['retention_months' => null])->assertRedirect();
    expect(StudioSettings::current()->retention_months)->toBeNull();
});

it('removes lead and project when the policy takes the order', function () {
    retentionMonths(12, RetentionPolicyData::everything());
    $contact = inquiry();

    $this->artisan('retention:erase')->assertSuccessful();

    expect(erased($contact))->toBeTrue()->and(Lead::query()->count())->toBe(0)->and(ClientCase::query()->count())->toBe(0);
});

it('drops only the texts and leaves the name when that is the policy, and does not come back for the contact', function () {
    retentionMonths(12, new RetentionPolicyData(name: false, text: true, messages: false, offers: false, galleries: false, order: false));
    $contact = inquiry();
    $name = $contact->name;

    $this->artisan('retention:erase')->expectsOutput('1 bearbeitet.')->assertSuccessful();
    $this->artisan('retention:erase')->expectsOutput('0 bearbeitet.')->assertSuccessful();

    expect(erased($contact))->toBeFalse()
        ->and($contact->fresh()->name)->toBe($name)
        ->and($contact->fresh()->retention_applied_at)->not->toBeNull()
        ->and(Lead::query()->whereNotNull('inquiry_text')->count())->toBe(0);
});

it('runs now only with the owner\'s password, and saves what was chosen', function () {
    $owner = staffMember(StaffRole::Admin);
    $this->actingAs($owner, 'staff');
    $contact = inquiry();
    $body = ['retention_months' => 12, 'policy' => ['name' => false, 'text' => true, 'messages' => false, 'offers' => false, 'galleries' => false, 'order' => false]];

    $this->post('/einstellungen/aufbewahrung/durchfuehren', $body + ['current_password' => 'falsch'])->assertSessionHasErrors('current_password');
    expect(erased($contact))->toBeFalse();

    $this->post('/einstellungen/aufbewahrung/durchfuehren', $body + ['current_password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
    expect(erased($contact))->toBeFalse()
        ->and(Lead::query()->whereNotNull('inquiry_text')->count())->toBe(0)
        ->and(StudioSettings::current()->retention_months)->toBe(12)
        ->and(RetentionPolicyData::current()->name)->toBeFalse();
});

it('offers every candidate to the page, with its age and whether an invoice keeps it', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    inquiry(LeadOutcome::Lost, 14);
    $kept = inquiry(LeadOutcome::Declined, 3);
    Invoice::create(['number' => 'RE-3', 'issued_at' => now(), 'contact_id' => $kept->id]);

    $this->get('/einstellungen/aufbewahrung')->assertInertia(fn ($page) => $page
        ->has('candidates', 2)
        ->where('candidates.0.idleMonths', 14)
        ->where('candidates.0.invoiced', false)
        ->where('candidates.1.invoiced', true)
        ->where('funnel.total', 2)
        ->where('policy.order', false));
});

it('removes the variants and favorite files with the galleries, and only takes the person out of them otherwise', function (bool $galleries) {
    Storage::fake('media');
    Storage::fake('documents');
    retentionMonths(12, new RetentionPolicyData(name: true, text: true, messages: true, offers: true, galleries: $galleries, order: false));
    $contact = inquiry();
    $project = $contact->cases()->sole();
    $gallery = Gallery::factory()->for($project, 'case')->create();
    $variants = cachedVariants("galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/a/x.jpg");
    $export = deletedGalleryExport('frueher', $project->id, [['file' => 'x.jpg', 'by' => $contact->name, 'contact' => $contact->public_id]]);

    $this->artisan('retention:erase')->assertSuccessful();

    if ($galleries) {
        Storage::disk('media')->assertMissing($variants);
        Storage::disk('documents')->assertMissing($export);
    } else {
        Storage::disk('media')->assertExists($variants);
        expect(json_decode(Storage::disk('documents')->get($export), true)['favorites'])->toBe([]);
    }
})->with(['galleries go' => true, 'galleries stay' => false]);

it('takes the gallery title out of the files of deleted galleries the run keeps, old ones included', function () {
    Storage::fake('documents');
    retentionMonths(12, new RetentionPolicyData(name: true, text: false, messages: false, offers: false, galleries: false, order: false));
    $contact = inquiry();
    $project = $contact->cases()->sole();
    $current = deletedGalleryExport('neu', $project->id, [['file' => 'x.jpg', 'by' => $contact->name, 'contact' => $contact->public_id]], title: "{$contact->name} Portraits");
    $old = deletedGalleryExport('alt', $project->id, [['file' => 'y.jpg', 'by' => $contact->name]], title: "{$contact->name} Portraits");

    $this->artisan('retention:erase')->assertSuccessful();

    expect(json_decode(Storage::disk('documents')->get($current), true))->toBe(['gallery' => 'neu', 'title' => null, 'favorites' => [], 'comments' => []])
        ->and(json_decode(Storage::disk('documents')->get($old), true))->toBe(['gallery' => 'alt', 'title' => null, 'favorites' => [], 'comments' => []]);
});

it('erases the other due contacts when one of them fails', function () {
    Exceptions::fake();
    retentionMonths(12);
    [$first, $failing, $last] = [inquiry(), inquiry(), inquiry()];
    failErasureOf($failing);
    $before = DB::table('contacts')->where('id', $failing->id)->first();

    $this->artisan('retention:erase')->expectsOutputToContain('2 bearbeitet.')->assertSuccessful();

    expect(erased($first))->toBeTrue()
        ->and(erased($last))->toBeTrue()
        ->and(Lead::query()->whereNotNull('inquiry_text')->count())->toBe(1)
        ->and(collect(DB::table('contacts')->where('id', $failing->id)->first())->except('retention_failed_at')->all())->toEqual(collect($before)->except('retention_failed_at')->all())
        ->and($failing->fresh()->retention_failed_at)->not->toBeNull()
        ->and($failing->fresh()->retention_applied_at)->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'erasure failed');
});

function retentionNotices(User $owner): MorphMany
{
    return $owner->inAppNotifications()->where('type', RetentionFailed::class);
}

function healErasures(): void
{
    Event::forget('eloquent.updating: '.Contact::class);
}

it('keeps naming a contact in the due list after its erasure failed', function () {
    Exceptions::fake();
    $failing = inquiry();
    $name = $failing->name;
    failErasureOf($failing);
    retentionMonths(12, new RetentionPolicyData(name: true, text: true, messages: true, offers: true, galleries: true, order: false));

    app(ApplyRetention::class)(12);

    expect(collect(RetentionCandidates::preview())->sole()->name)->toBe($name);
});

it('notifies each admin once however often the same contact fails', function () {
    Exceptions::fake();
    retentionMonths(12);
    $owner = staffMember(StaffRole::Admin);
    $manager = staffMember(StaffRole::Manager);
    $failing = inquiry();
    failErasureOf($failing);

    $this->artisan('retention:erase')->assertSuccessful();
    $this->artisan('retention:erase')->assertSuccessful();

    // inquiry() creates an admin of its own as the lead's capturer.
    expect(InAppNotification::query()->where('type', RetentionFailed::class)->pluck('notifiable_id')->sort()->values()->all())
        ->toBe(User::query()->where('role', StaffRole::Admin)->orderBy('id')->pluck('id')->all())
        ->and(retentionNotices($manager)->count())->toBe(0)
        ->and(retentionNotices($owner)->sole()->data)->toMatchArray([
            'title' => 'Löschung fehlgeschlagen',
            'body' => "{$failing->name} wurde nicht gelöscht. Von Hand löschen oder den nächsten Lauf abwarten.",
            'url' => "/kontakte/{$failing->public_id}",
            'contact' => $failing->public_id,
        ]);
});

it('brings a new unread notice when another contact fails after the first was read', function () {
    Exceptions::fake();
    retentionMonths(12);
    $owner = staffMember(StaffRole::Admin);
    failErasureOf(inquiry());
    $this->artisan('retention:erase')->assertSuccessful();
    $this->actingAs($owner, 'staff')->post('/benachrichtigungen/gelesen')->assertRedirect();
    expect(retentionNotices($owner)->whereNull('read_at')->count())->toBe(0);

    $second = inquiry();
    failErasureOf($second);
    $this->artisan('retention:erase')->assertSuccessful();

    expect(retentionNotices($owner)->count())->toBe(2)
        ->and(retentionNotices($owner)->whereNull('read_at')->sole()->data['contact'])->toBe($second->public_id);
});

it('removes the notice and the mark once a later run erases the contact', function () {
    Exceptions::fake();
    retentionMonths(12);
    $owner = staffMember(StaffRole::Admin);
    $contact = inquiry();
    failErasureOf($contact);
    $this->artisan('retention:erase')->assertSuccessful();
    expect(retentionNotices($owner)->count())->toBe(1);

    healErasures();
    $this->artisan('retention:erase')->expectsOutput('1 bearbeitet.')->doesntExpectOutputToContain('nicht gelöscht')->assertSuccessful();

    expect(retentionNotices($owner)->count())->toBe(0)
        ->and($contact->fresh()->retention_failed_at)->toBeNull()
        ->and($contact->fresh()->retention_applied_at)->not->toBeNull();
});

it('removes the notice once the contact is no longer due', function (Closure $settle) {
    Exceptions::fake();
    retentionMonths(12);
    $owner = staffMember(StaffRole::Admin);
    $contact = inquiry();
    failErasureOf($contact);
    $this->artisan('retention:erase')->assertSuccessful();
    expect(retentionNotices($owner)->count())->toBe(1);

    healErasures();
    $settle($contact);
    $this->artisan('retention:erase')->expectsOutput('0 bearbeitet.')->assertSuccessful();

    expect(retentionNotices($owner)->count())->toBe(0)
        ->and($contact->fresh()->retention_failed_at)->toBeNull();
})->with([
    'booked' => [fn (Contact $contact) => markBooked($contact->cases()->sole())],
    'open project' => [fn (Contact $contact) => ClientCase::factory()->create()->attachContact($contact, CaseContactRole::Primary)],
    'longer deadline' => [fn () => retentionMonths(24)],
    'setting off' => [fn () => retentionMonths(null)],
    'erased by hand' => [fn (Contact $contact) => app(EraseContactDsgvo::class)($contact)],
]);

it('tells the command and the owner how many contacts were not erased', function () {
    Exceptions::fake();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    [, $failing] = [inquiry(), inquiry()];
    failErasureOf($failing);
    $body = ['retention_months' => 12, 'policy' => ['name' => true, 'text' => true, 'messages' => true, 'offers' => true, 'galleries' => true, 'order' => false], 'current_password' => 'password'];

    $this->post('/einstellungen/aufbewahrung/durchfuehren', $body)
        ->assertRedirect()->assertSessionHasErrors(['run' => '1 von 2 Kontakten nicht gelöscht.']);
    $this->artisan('retention:erase')->expectsOutput('0 bearbeitet.')->expectsOutput('1 nicht gelöscht.')->assertSuccessful();

    healErasures();
    session()->forget('errors');
    $this->post('/einstellungen/aufbewahrung/durchfuehren', $body)->assertRedirect()->assertSessionHasNoErrors();
});

it('adds and drops the retention failure column', function () {
    $migration = require database_path('migrations/2026_12_26_100000_add_retention_failed_at_to_contacts_table.php');

    $migration->down();
    expect(Schema::hasColumn('contacts', 'retention_failed_at'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('contacts', 'retention_failed_at'))->toBeTrue();
});

it('keeps names and error text out of the audit rows and the contact row', function () {
    Exceptions::fake();
    retentionMonths(12);
    staffMember(StaffRole::Admin);
    [, $failing] = [inquiry(), inquiry()];
    failErasureOf($failing);

    $this->artisan('retention:erase')->assertSuccessful();

    expect(AuditLog::query()->where('event', 'retention.erased')->sole()->context)->toBe(['count' => 1, 'months' => 12])
        ->and(AuditLog::query()->get()->toJson())->not->toContain($failing->name)->not->toContain('erasure failed')
        ->and(json_encode(DB::table('contacts')->where('id', $failing->id)->first()))->not->toContain('erasure failed');
});

/** A failure whose message carries a value of the statement, as Postgres puts it. */
function queryFailure(string $value): QueryException
{
    $pdo = new class("SQLSTATE[23505]: Unique violation: Key (name)=({$value}) already exists.") extends PDOException
    {
        protected $code = '23505';
    };

    return new QueryException('pgsql', 'update "contacts" set "name" = ?', [$value], $pdo);
}

it('takes back the mark when the notice fails, erases the rest, and brings the notice on the next run', function () {
    Exceptions::fake();
    retentionMonths(12);
    $owner = staffMember(StaffRole::Admin);
    [$failing, $other] = [inquiry(), inquiry()];
    failErasureOf($failing);
    $broken = true;
    InAppNotification::creating(function () use (&$broken) {
        $broken && throw new RuntimeException('notice failed');
    });

    $this->artisan('retention:erase')->expectsOutputToContain('1 bearbeitet.')->assertSuccessful();

    expect(erased($other))->toBeTrue()
        ->and($failing->fresh()->retention_failed_at)->toBeNull()
        ->and(retentionNotices($owner)->count())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'notice failed');

    $broken = false;
    $this->artisan('retention:erase')->assertSuccessful();

    expect($failing->fresh()->retention_failed_at)->not->toBeNull()
        ->and(retentionNotices($owner)->count())->toBe(1);
});

it('reports a query failure of the run with class, SQLSTATE and contact only', function () {
    Exceptions::fake();
    retentionMonths(12);
    staffMember(StaffRole::Admin);
    $failing = inquiry();
    Contact::updating(fn (Contact $updated) => $updated->is($failing) ? throw queryFailure($failing->name) : null);
    InAppNotification::creating(fn () => throw queryFailure('owner@studio.test'));

    $this->artisan('retention:erase')->assertSuccessful();

    $reported = Exceptions::reported();
    expect($reported)->toHaveCount(2);
    foreach ($reported as $e) {
        expect($e)->not->toBeInstanceOf(QueryException::class)
            ->and($e->getPrevious())->toBeNull()
            ->and($e->getMessage())->toBe("Illuminate\\Database\\QueryException SQLSTATE 23505, contact {$failing->public_id}");
    }
});

it('removes the notice and the mark as soon as the contact is erased by hand', function () {
    Exceptions::fake();
    retentionMonths(12);
    $owner = staffMember(StaffRole::Admin);
    $contact = inquiry();
    failErasureOf($contact);
    $this->artisan('retention:erase')->assertSuccessful();
    expect(retentionNotices($owner)->count())->toBe(1);

    healErasures();
    $this->actingAs($owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    expect(retentionNotices($owner)->count())->toBe(0)
        ->and($contact->fresh()->retention_failed_at)->toBeNull()
        ->and(erased($contact))->toBeTrue();
});

it('counts a contact as erased when only the cleanup after its erasure fails', function () {
    Exceptions::fake();
    retentionMonths(12);
    $owner = staffMember(StaffRole::Admin);
    $contact = inquiry();
    Contact::updating(fn (Contact $updated) => $updated->isDirty('retention_applied_at') ? throw new RuntimeException('stamp failed') : null);

    $this->artisan('retention:erase')->expectsOutput('1 bearbeitet.')->doesntExpectOutputToContain('nicht gelöscht')->assertSuccessful();

    expect(erased($contact))->toBeTrue()
        ->and($contact->fresh()->retention_failed_at)->toBeNull()
        ->and(retentionNotices($owner)->count())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'stamp failed');
});

it('counts a contact as erased when the erasure fails only after its commit', function () {
    Exceptions::fake();
    User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    retentionMonths(12);
    $contact = inquiry();
    // Runs after the commit, where a queued purge job would fail.
    Contact::updating(fn (Contact $updated) => $updated->is($contact) && $updated->isDirty('name')
        ? DB::afterCommit(fn () => throw new RuntimeException('queue down'))
        : null);

    expect(app(ApplyRetention::class)(12))->toBe(1)
        ->and(erased($contact))->toBeTrue()
        ->and($contact->fresh()->retention_failed_at)->toBeNull()
        ->and($contact->fresh()->retention_applied_at)->not->toBeNull()
        ->and(DB::table('in_app_notifications')->where('type', RetentionFailed::class)->count())->toBe(0);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'queue down');
});

it('leaves nothing half-deleted when the database fails mid-run and catches up on the next run', function () {
    Exceptions::fake();
    Storage::fake('media');
    Storage::fake('documents');
    retentionMonths(12, new RetentionPolicyData(name: true, text: true, messages: true, offers: true, galleries: true, order: false));

    $contact = inquiry();
    $project = $contact->cases()->sole();
    $thread = App\Engagement\Models\Thread::factory()->for($project, 'case')->create();
    App\Engagement\Models\Message::factory()->for($thread)->create(['contact_id' => $contact->id]);
    App\Quotes\Models\Quote::factory()->for($project, 'case')->create();
    $gallery = Gallery::factory()->for($project, 'case')->create();
    $variants = cachedVariants("galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/a/x.jpg");

    $dbDown = true;
    Contact::updating(function (Contact $updated) use ($contact, &$dbDown) {
        if ($dbDown && $updated->is($contact)) {
            throw queryFailure($contact->name);
        }
    });

    $this->artisan('retention:erase')->expectsOutputToContain('0 bearbeitet.')->assertSuccessful();

    // Rollback kept every child record and storage file intact — nothing half-deleted.
    expect(erased($contact))->toBeFalse()
        ->and($contact->fresh()->retention_applied_at)->toBeNull()
        ->and(Lead::query()->where('case_id', $project->id)->whereNotNull('inquiry_text')->exists())->toBeTrue()
        ->and(App\Engagement\Models\Thread::query()->where('case_id', $project->id)->exists())->toBeTrue()
        ->and(App\Engagement\Models\Message::query()->where('thread_id', $thread->id)->exists())->toBeTrue()
        ->and(App\Quotes\Models\Quote::query()->where('case_id', $project->id)->exists())->toBeTrue()
        ->and(Gallery::query()->where('case_id', $project->id)->exists())->toBeTrue();
    Storage::disk('media')->assertExists($variants);

    // Once the database is back, the next run catches up completely.
    $dbDown = false;
    $this->artisan('retention:erase')->expectsOutput('1 bearbeitet.')->doesntExpectOutputToContain('nicht gelöscht')->assertSuccessful();

    expect(erased($contact))->toBeTrue()
        ->and($contact->fresh()->retention_applied_at)->not->toBeNull()
        ->and($contact->fresh()->retention_failed_at)->toBeNull()
        ->and(App\Engagement\Models\Thread::query()->where('case_id', $project->id)->exists())->toBeFalse()
        ->and(App\Quotes\Models\Quote::query()->where('case_id', $project->id)->exists())->toBeFalse()
        ->and(Gallery::query()->where('case_id', $project->id)->exists())->toBeFalse();
    Storage::disk('media')->assertMissing($variants);
});
