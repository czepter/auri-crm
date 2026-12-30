<?php

use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSignature;
use App\Crm\Actions\MergeContacts;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\ContactConsent;
use App\Crm\Models\FormInstance;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\Task;
use App\Crm\Models\Voucher;
use App\Documents\Models\LegacyDocument;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Models\PrivateAsset;
use App\Models\AuditLog;
use App\Models\User;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Models\InvoiceDraft;
use App\Portal\Models\EmailChange;
use App\Privacy\Models\DsgvoRequest;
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
        'credit_notes' => [['number' => 'GS-1', 'issued_on' => '2019-08-02', 'amount' => 5_000, 'refund_amount' => 0, 'file_name' => 'gs.pdf']],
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

it('exports all contact-related sections without tokens, hashes, paths, voucher codes or internal integer ids', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'Lena@Example.test']);
    $other = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);
    $project = ClientCase::factory()->create(['name' => 'Lena Meier — Portrait']);
    $project->attachContact($contact, CaseContactRole::Primary);

    InboundMessage::create(['from_address' => 'other@example.test', 'to_address' => 'studio@example.test', 'subject' => 'Per Kontakt', 'body' => 'Hallo 1', 'state' => InboundMessageState::Triage, 'contact_id' => $contact->id]);
    InboundMessage::create(['from_address' => 'lena@example.test', 'to_address' => 'studio@example.test', 'subject' => 'Per Adresse', 'body' => 'Hallo 2', 'state' => InboundMessageState::Triage]);
    InboundMessage::create(['from_address' => 'tom@example.test', 'to_address' => 'studio@example.test', 'subject' => 'Fremd', 'body' => 'Geheim', 'state' => InboundMessageState::Triage, 'contact_id' => $other->id]);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();

    $list = GalleryList::create(['gallery_id' => $gallery->id, 'contact_id' => $contact->id, 'name' => 'Favoriten']);
    $list->items()->create(['asset_key' => 'img-1.jpg', 'position' => 1]);

    $guest = GalleryGuest::forGallery($gallery, 'lena@example.test', 'Lena Meier');
    $guestComment = AssetComment::factory()->for($version)->create(['contact_id' => null, 'guest_identifier' => $guest->identifier, 'asset_key' => 'img-1.jpg', 'body' => 'Gast-Kommentar']);
    $guestFav = AssetFavorite::factory()->for($version)->create(['contact_id' => null, 'guest_identifier' => $guest->identifier, 'asset_key' => 'img-1.jpg']);
    AssetHide::create(['gallery_id' => $gallery->id, 'asset_key' => 'img-2.jpg', 'contact_id' => $contact->id]);
    PrivateAsset::create(['gallery_id' => $gallery->id, 'asset_key' => 'img-3.jpg', 'set_by' => PrivateAsset::CLIENT, 'contact_id' => $contact->id]);

    $emailVerTokenHash = GalleryEmailVerification::hash('secret-gallery-token');
    $emailVerCodeHash = hash('sha256', '654321');
    GalleryEmailVerification::create([
        'gallery_id' => $gallery->id,
        'email' => '  lena@example.test ',
        'token_hash' => $emailVerTokenHash,
        'code_hash' => $emailVerCodeHash,
        'expires_at' => now()->addMinutes(30),
    ]);

    ContactConsent::create([
        'contact_id' => $contact->id,
        'purpose' => ConsentPurpose::Sales,
        'status' => ConsentStatus::Granted,
        'source' => ConsentSource::InquiryForm,
        'recorded_at' => now(),
    ]);

    $contract = Contract::factory()->rendered()->for($project, 'case')->create();
    $signature = ContractSignature::factory()->for($contract)->create([
        'contact_id' => $contact->id,
        'typed_name' => 'Lena Meier',
        'ip_address' => '203.0.113.12',
        'user_agent' => 'TestUA/1.0',
    ]);

    $emailChangeHash = EmailChange::hash('secret-email-change-token');
    EmailChange::create([
        'contact_id' => $contact->id,
        'new_email' => 'lena-neu@example.test',
        'token_hash' => $emailChangeHash,
        'expires_at' => now()->addDay(),
    ]);

    $form = FormInstance::factory()->for($project, 'case')->create();
    $fileField = $form->fields()->create(['label' => 'Ausweis', 'type' => 'file']);
    $fileField->files()->create([
        'path' => 'form-files/secret-storage-path.pdf',
        'name' => 'ausweis.pdf',
        'mime' => 'application/pdf',
        'size' => 123,
        'contact_id' => $contact->id,
    ]);

    DsgvoRequest::create(['contact_id' => $contact->id, 'kind' => DsgvoRequest::EXPORT]);

    Task::factory()->create(['case_id' => null, 'contact_id' => $contact->id, 'title' => 'Rückruf Lena']);
    Task::factory()->create(['case_id' => null, 'contact_id' => $other->id, 'title' => 'Rückruf Tom']);

    $voucherCode = 'SECRET-BEARER-CODE-99';
    Voucher::create([
        'case_id' => $project->id,
        'code' => $voucherCode,
        'value_cents' => 15000,
        'buyer_contact_id' => $contact->id,
        'recipient_contact_id' => $other->id,
        'issued_on' => now()->toDateString(),
        'expires_on' => now()->addYear()->toDateString(),
    ]);

    InvoiceDraft::create([
        'contact_id' => $contact->id,
        'case_id' => $project->id,
        'payload' => ['due_on' => '2026-06-01', 'contact' => ['name' => 'Lena Meier'], 'items' => [['title' => 'Shooting', 'quantity' => 1, 'unit_price' => 50000]]],
    ]);
    InvoiceDraft::create([
        'contact_id' => $other->id,
        'payload' => ['due_on' => '2026-06-02', 'contact' => ['name' => 'Tom Kowalski']],
    ]);
    InvoiceDraft::create([
        'contact_id' => null,
        'payload' => ['due_on' => '2026-06-03', 'contact' => ['name' => 'Lena Meier', 'email' => 'LENA@EXAMPLE.TEST']],
    ]);

    $json = $this->actingAs($this->owner, 'staff')
        ->get("/kontakte/{$contact->public_id}/dsgvo/export")
        ->assertOk()
        ->getContent();
    $data = json_decode($json, true);

    expect($data['inbound_messages'])->toHaveCount(2)
        ->and($data['gallery_lists'])->toHaveCount(1)
        ->and($data['gallery_lists'][0]['items'])->toHaveCount(1)
        ->and($data['gallery_guests'])->toHaveCount(1)
        ->and($data['gallery_guests'][0])->not->toHaveKey('identifier')
        ->and(collect($data['asset_comments'])->pluck('id')->all())->toContain($guestComment->public_id)
        ->and(collect($data['asset_favorites'])->pluck('id')->all())->toContain($guestFav->public_id)
        ->and($data['contact_consents'])->toHaveCount(1)
        ->and($data['contract_signatures'])->toHaveCount(1)
        ->and($data['contract_signatures'][0])->toMatchArray([
            'id' => $signature->public_id,
            'contract' => $contract->public_id,
            'typed_name' => 'Lena Meier',
            'document_sha256' => $signature->document_sha256,
            'contract_template_version' => $signature->contract_template_version,
            'ip_address' => '203.0.113.12',
            'user_agent' => 'TestUA/1.0',
        ])
        ->and($data['contact_email_changes'])->toHaveCount(1)
        ->and($data['contact_email_changes'][0]['new_email'])->toBe('lena-neu@example.test')
        ->and($data['asset_hides'])->toHaveCount(1)
        ->and($data['private_assets'])->toHaveCount(1)
        ->and($data['form_instance_files'])->toHaveCount(1)
        ->and($data['form_instance_files'][0]['name'])->toBe('ausweis.pdf')
        ->and($data['dsgvo_requests'])->toHaveCount(1)
        ->and($data['gallery_email_verifications'])->toHaveCount(1)
        ->and($data['tasks'])->toHaveCount(1)
        ->and($data['tasks'][0]['title'])->toBe('Rückruf Lena')
        ->and($data['vouchers'])->toHaveCount(1)
        ->and($data['vouchers'][0]['role'])->toBe('buyer')
        ->and($data['invoice_drafts'])->toHaveCount(2)
        ->and(collect($data['invoice_drafts'])->pluck('due_on')->all())->toBe(['2026-06-01', '2026-06-03']);

    // No tokens, hashes, paths, guest identifiers, voucher codes, or internal integer IDs.
    expect($json)
        ->not->toContain($guest->identifier)
        ->not->toContain($emailChangeHash)
        ->not->toContain($emailVerTokenHash)
        ->not->toContain($emailVerCodeHash)
        ->not->toContain('form-files/secret-storage-path.pdf')
        ->not->toContain($voucherCode)
        ->not->toContain('Rückruf Tom')
        ->and(integerIdPaths($data))->toBe([]);
});

it('isolates another contact\'s tasks, form answers, notes, lead inquiry text and contract signatures on shared projects', function () {
    $primary = Contact::factory()->create(['name' => 'Lena Meier']);
    $partner = Contact::factory()->create(['name' => 'Tom Kowalski']);

    $shared = ClientCase::factory()->create(['name' => 'Hochzeit']);
    $shared->attachContact($primary, CaseContactRole::Primary);
    $shared->attachContact($partner, CaseContactRole::Partner);

    Lead::factory()->for($shared, 'case')->create(['inquiry_text' => 'Lenas geheime Anfrage']);
    InternalNote::factory()->for($shared, 'case')->create(['body' => 'Interne Studio-Notiz über beide']);
    Task::factory()->for($shared, 'case')->create(['contact_id' => $primary->id, 'title' => 'Lenas Aufgabe']);
    Task::factory()->for($shared, 'case')->create(['contact_id' => $partner->id, 'title' => 'Toms Aufgabe']);
    Task::factory()->for($shared, 'case')->create(['contact_id' => null, 'title' => 'Projekt-Aufgabe']);

    $form = FormInstance::factory()->for($shared, 'case')->create(['name' => 'Fragebogen']);
    $f1 = $form->fields()->create(['label' => 'Lenas Feld', 'type' => 'text']);
    $f1->answer('Lenas Antwort', $primary);
    $f2 = $form->fields()->create(['label' => 'Toms Feld', 'type' => 'text']);
    $f2->answer('Toms Antwort', $partner);

    $contract1 = Contract::factory()->rendered()->for($shared, 'case')->create(['version' => 1]);
    ContractSignature::factory()->for($contract1)->create(['contact_id' => $primary->id, 'typed_name' => 'Lena Meier']);
    $contract2 = Contract::factory()->rendered()->for($shared, 'case')->create(['version' => 2]);
    ContractSignature::factory()->for($contract2)->create(['contact_id' => $partner->id, 'typed_name' => 'Tom Kowalski']);

    $partnerJson = $this->actingAs($this->owner, 'staff')
        ->get("/kontakte/{$partner->public_id}/dsgvo/export")
        ->assertOk()
        ->getContent();
    $partnerData = json_decode($partnerJson, true);
    $exportedProject = $partnerData['projects'][0];

    expect($exportedProject['lead']['inquiry_text'])->toBeNull()
        ->and($exportedProject['notes'])->toBe([])
        ->and(collect($exportedProject['tasks'])->pluck('title')->all())->toContain('Toms Aufgabe', 'Projekt-Aufgabe')->not->toContain('Lenas Aufgabe')
        ->and(collect($exportedProject['form_instances'][0]['fields'])->firstWhere('label', 'Lenas Feld')['answer'])->toBeNull()
        ->and(collect($exportedProject['form_instances'][0]['fields'])->firstWhere('label', 'Toms Feld')['answer'])->toBe('Toms Antwort')
        ->and(collect($partnerData['contract_signatures'])->pluck('typed_name')->all())->toBe(['Tom Kowalski'])
        ->and($partnerJson)->not->toContain('Lenas geheime Anfrage')
        ->not->toContain('Interne Studio-Notiz')
        ->not->toContain('Lenas Antwort')
        ->and(integerIdPaths($partnerData))->toBe([]);
});
