<?php

use App\Crm\Actions\MergeContacts;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\InternalNote;
use App\Documents\Models\LegacyDocument;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
});

it('exports everything the studio holds about a contact as downloadable json', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test', 'social_profiles' => [['platform' => 'instagram', 'value' => '@lena']]]);
    $project = ClientCase::factory()->create(['name' => 'Meier — Hochzeit']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $thread = Thread::factory()->for($project, 'case')->create(['subject' => 'Frage zum Termin']);
    Message::factory()->for($thread)->create(['contact_id' => $contact->id, 'author_id' => null, 'body' => 'Können wir früher starten?']);
    Message::factory()->for($thread)->fromStaff($this->owner)->create(['body' => 'Klar, 9 Uhr passt.']);

    $response = $this->actingAs($this->owner, 'staff')
        ->get("/kontakte/{$contact->public_id}/dsgvo/export")
        ->assertOk();

    expect($response->headers->get('content-disposition'))
        ->toContain("dsgvo-export-{$contact->public_id}.json");

    $data = json_decode($response->getContent(), true);

    expect($data['contact']['id'])->toBe($contact->public_id)
        ->and($data['contact']['name'])->toBe('Lena Meier')
        ->and($data['contact']['email'])->toBe('lena@example.test')
        ->and($data['contact']['social_profiles'])->toEqual([['platform' => 'instagram', 'value' => '@lena']])
        ->and($data['projects'])->toHaveCount(1);

    $exportedProject = $data['projects'][0];
    expect($exportedProject['id'])->toBe($project->public_id)
        ->and($exportedProject['role'])->toBe('primary')
        ->and($exportedProject['threads'][0]['subject'])->toBe('Frage zum Termin')
        ->and(collect($exportedProject['threads'][0]['messages'])->pluck('body'))
        ->toContain('Können wir früher starten?', 'Klar, 9 Uhr passt.');

    // The whole document names every id it carries via public_id — never an
    // internal integer primary key, the same rule every other JSON/Inertia
    // response in this app already follows.
    expect(integerIdPaths($data))->toBe([]);
});

it("never leaks another contact's own words from a shared project", function () {
    $subject = Contact::factory()->create(['name' => 'Lena Meier']);
    $partner = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $project = ClientCase::factory()->create();
    $project->attachContact($subject, CaseContactRole::Primary);
    $project->attachContact($partner, CaseContactRole::Partner);

    $thread = Thread::factory()->for($project, 'case')->create();
    Message::factory()->for($thread)->create(['contact_id' => $subject->id, 'author_id' => null, 'body' => 'Meine Nachricht']);
    Message::factory()->for($thread)->create(['contact_id' => $partner->id, 'author_id' => null, 'body' => 'Toms Geheimnis']);

    $data = json_decode(
        $this->actingAs($this->owner, 'staff')
            ->get("/kontakte/{$subject->public_id}/dsgvo/export")
            ->getContent(),
        true
    );

    $bodies = collect($data['projects'][0]['threads'][0]['messages'])->pluck('body');

    expect($bodies)->toContain('Meine Nachricht')->not->toContain('Toms Geheimnis');
});

it('excludes internal notes, unshared checklists and another contact\'s questionnaire answers', function () {
    $subject = Contact::factory()->create(['name' => 'Lena Meier']);
    $partner = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $project = ClientCase::factory()->create();
    $project->attachContact($subject, CaseContactRole::Primary);
    $project->attachContact($partner, CaseContactRole::Partner);

    InternalNote::factory()->for($project, 'case')->create(['body' => 'Interne Studionotiz']);

    $internalChecklist = FormInstance::factory()->for($project, 'case')->create(['name' => 'Interne Checkliste', 'shared_at' => null]);
    FormInstanceField::factory()->for($internalChecklist, 'formInstance')->create(['label' => 'SD-Karte geprüft'])->answer('Ja');

    $sharedForm = FormInstance::factory()->for($project, 'case')->create(['name' => 'Ablaufplan', 'shared_at' => now()]);
    FormInstanceField::factory()->for($sharedForm, 'formInstance')->create(['label' => 'Lenas Wunsch', 'sort_order' => 0])->answer('Walzer', $subject);
    FormInstanceField::factory()->for($sharedForm, 'formInstance')->create(['label' => 'Toms Überraschung', 'sort_order' => 1])->answer('Feuerwerk', $partner);

    $json = $this->actingAs($this->owner, 'staff')
        ->get("/kontakte/{$subject->public_id}/dsgvo/export")
        ->assertOk()
        ->getContent();

    $data = json_decode($json, true);
    $exportedProject = $data['projects'][0];

    expect($exportedProject)->not->toHaveKey('notes')
        ->and($json)->not->toContain('Interne Studionotiz')
        ->and($json)->not->toContain('Interne Checkliste')
        ->and($json)->not->toContain('Feuerwerk')
        ->and($exportedProject['form_instances'])->toBe([[
            'name' => 'Ablaufplan',
            'fields' => [
                ['label' => 'Lenas Wunsch', 'answer' => 'Walzer'],
                ['label' => 'Toms Überraschung', 'answer' => null],
            ],
        ]]);
});

it('refuses every role but the owner', function (StaffRole $role) {
    $contact = Contact::factory()->create();

    $this->actingAs(User::factory()->withMfa()->create(['role' => $role]), 'staff')
        ->get("/kontakte/{$contact->public_id}/dsgvo/export")
        ->assertForbidden();
})->with([StaffRole::Manager, StaffRole::Contributor, StaffRole::Contributor, StaffRole::Contributor]);

it('rejects unauthenticated access', function () {
    $contact = Contact::factory()->create();

    $this->get("/kontakte/{$contact->public_id}/dsgvo/export")->assertRedirect('/login');
});

it('lists the archived documents of a contact without paths or hashes', function () {
    $contact = Contact::factory()->create();
    LegacyDocument::factory()->create(['contact_id' => $contact->id, 'number' => '2019-0114', 'note' => 'Alt', 'file_name' => 'a.pdf', 'file_path' => 'legacy-documents/t/a.pdf', 'file_sha256' => str_repeat('a', 64)]);
    LegacyDocument::factory()->create();

    $json = $this->actingAs($this->owner, 'staff')->get("/kontakte/{$contact->public_id}/dsgvo/export")->assertOk()->getContent();
    $data = json_decode($json, true);

    expect($data['legacy_documents'])->toHaveCount(1)
        ->and($data['legacy_documents'][0]['number'])->toBe('2019-0114')
        ->and($data['legacy_documents'][0]['file_name'])->toBe('a.pdf')
        ->and($json)->not->toContain('legacy-documents/t')->not->toContain(str_repeat('a', 64));
});

it('lists the invoices of a contact without paths or hashes', function () {
    Storage::fake('documents');
    $contact = Contact::factory()->create();
    $invoice = app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        null,
        legacyPdf('alt.pdf'),
    );
    app(ImportCreditNote::class)($invoice, ['number' => 'GS-1', 'issued_on' => '2019-08-02', 'amount' => 5_000], legacyPdf('gs.pdf', 'b'));

    $json = $this->actingAs($this->owner, 'staff')->get("/kontakte/{$contact->public_id}/dsgvo/export")->assertOk()->getContent();
    $data = json_decode($json, true);

    expect($data['invoices'])->toBe([[
        'number' => '2019-0114', 'issued_on' => '2019-06-21', 'amount' => 119_000, 'status' => 'overdue', 'file_name' => 'alt.pdf',
        'credit_notes' => [['number' => 'GS-1', 'issued_on' => '2019-08-02', 'amount' => 5_000, 'file_name' => 'gs.pdf']],
    ]])
        ->and($json)->not->toContain('legacy-documents/');
});

it('lists the audit rows of contacts merged into this one, transitively, and nobody else', function () {
    $survivor = Contact::factory()->create();
    $middle = Contact::factory()->create();
    $oldest = Contact::factory()->create();
    $stranger = Contact::factory()->create();

    foreach ([$oldest, $middle, $stranger] as $contact) {
        AuditLog::create(['event' => 'contact.email_changed', 'subject' => $contact->public_id, 'context' => ['to' => 'x']]);
    }

    AuditLog::create(['event' => 'quote.accepted', 'subject' => 'q1', 'context' => ['contact' => $oldest->public_id]]);
    AuditLog::create(['event' => 'quote.accepted', 'subject' => 'q2', 'context' => ['contact' => $stranger->public_id]]);

    app(MergeContacts::class)($middle, $oldest, []);
    app(MergeContacts::class)($survivor, $middle, []);

    $data = json_decode($this->actingAs($this->owner, 'staff')->get("/kontakte/{$survivor->public_id}/dsgvo/export")->getContent(), true);

    expect(collect($data['audit_log'])->pluck('event')->countBy()->all())->toBe(['contact.email_changed' => 2, 'quote.accepted' => 1, 'contact.merged' => 2]);
});
