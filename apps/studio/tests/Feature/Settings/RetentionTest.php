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
use App\Payments\Models\Invoice;
use App\Privacy\Data\RetentionPolicyData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
