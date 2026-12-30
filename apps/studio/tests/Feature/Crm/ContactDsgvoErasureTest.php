<?php

use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSignature;
use App\Crm\Actions\MergeContacts;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceFile;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\Task;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GalleryVersion;
use App\Media\Models\Asset;
use App\Models\AuditLog;
use App\Models\User;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Portal\Models\ClientAccess;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Privacy\Models\DsgvoRequest;
use App\Quotes\Actions\ImportQuote;
use App\Quotes\Http\Controllers\QuoteImportController;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteAcceptance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    Storage::fake('media');
    Storage::fake('documents');
});

function dsgvoErasableProject(Contact $contact): ClientCase
{
    $project = ClientCase::factory()->create(['name' => 'Meier — Hochzeit']);
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    $asset = Asset::factory()->for($gallery)->create(['key' => 'galleries/x/original.jpg']);
    Storage::disk('media')->put($asset->key, 'bytes');

    Quote::factory()->for($project, 'case')->create();

    $thread = Thread::factory()->for($project, 'case')->create();
    Message::factory()->for($thread)->create(['contact_id' => $contact->id, 'author_id' => null]);

    Task::factory()->for($project, 'case')->create();
    InternalNote::factory()->for($project, 'case')->create(['author_id' => null]);
    Lead::factory()->for($project, 'case')->create();

    return $project;
}

it('erases a sole-contact project, its storage objects and PII, logging no PII', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test', 'social_profiles' => [['platform' => 'instagram', 'value' => '@lena']]]);
    $project = dsgvoErasableProject($contact);
    $asset = Asset::query()->sole();
    $field = $project->formInstances()->create(['name' => 'Fragebogen'])->fields()->create(['label' => 'Vertrag', 'type' => 'file']);
    $field->files()->create(['path' => 'form-files/x.pdf', 'name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 3]);
    Storage::disk('documents')->put('form-files/x.pdf', 'pdf');

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertRedirect('/kontakte');

    expect(ClientCase::query()->whereKey($project->id)->exists())->toBeFalse()
        ->and(Gallery::query()->exists())->toBeFalse()
        ->and(Quote::query()->exists())->toBeFalse()
        ->and(Thread::query()->exists())->toBeFalse()
        ->and(FormInstanceFile::query()->exists())->toBeFalse();

    Storage::disk('media')->assertMissing($asset->key);
    Storage::disk('documents')->assertMissing('form-files/x.pdf');

    $contact->refresh();
    expect($contact->name)->not->toBe('Lena Meier')
        ->and($contact->email)->toBeNull()
        ->and($contact->social_profiles)->toBeNull()
        ->and($contact->dsgvo_erased_at)->not->toBeNull();

    $row = AuditLog::where('event', 'contact.dsgvo_erased')->sole();
    expect($row->subject)->toBe($contact->public_id)
        ->and(json_encode($row->context))->not->toContain('Lena Meier');
});

it('keeps payment plans, issued invoices and imported invoice/credit-note originals while scrubbing names', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project = dsgvoErasableProject($contact);
    $plan = PaymentPlan::factory()->for(markBooked($project), 'case')->create(['total' => 100000]);
    $invoice = Invoice::create([
        'number' => 'RE-2026-0001',
        'issued_at' => now(),
        'contact_id' => $contact->id,
        'case_id' => $project->id,
        'pdf_path' => 'invoices/re-2026-0001.pdf',
    ]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100000, 'invoice_id' => $invoice->id]);
    Storage::disk('documents')->put($invoice->pdf_path, 'pdf');

    $importedInvoice = app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        null,
        legacyPdf('Müller Rechnung.pdf'),
    );
    $creditNote = app(ImportCreditNote::class)($importedInvoice, ['number' => 'GS-1', 'issued_on' => '2019-08-02', 'amount' => 5_000], legacyPdf('Müller Gutschrift.pdf'));

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    expect($installment->fresh()?->invoice?->number)->toBe('RE-2026-0001')
        ->and($project->fresh()->name)->toBe('[gelöscht]')
        ->and(Quote::query()->exists())->toBeFalse()
        ->and($importedInvoice->fresh()->file_name)->toBe('dokument.pdf')
        ->and($creditNote->fresh()->file_name)->toBe('dokument.pdf');

    Storage::disk('documents')->assertExists([$invoice->pdf_path, $importedInvoice->file_path, $creditNote->file_path]);
});

it('leaves a shared project intact while erasing only this contact\'s fingerprints, comments, favorites and signups', function () {
    $subject = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test', 'street' => 'Lindenweg 4', 'city' => 'Jena']);
    $partner = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $project = ClientCase::factory()->create();
    $project->attachContact($subject, CaseContactRole::Primary);
    $project->attachContact($partner, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();
    AssetComment::factory()->for($version)->create(['contact_id' => $subject->id, 'body' => 'Bitte in Farbe']);
    AssetFavorite::factory()->for($version)->create(['contact_id' => $subject->id]);
    GalleryPrereleaseSignup::create(['gallery_id' => $gallery->id, 'email' => 'Lena@Example.test']);

    $quote = Quote::factory()->for($project, 'case')->create();
    QuoteAcceptance::create(['quote_id' => $quote->id, 'contact_id' => $subject->id, 'accepted_at' => now(), 'ip' => '203.0.113.7', 'user_agent' => 'TestBrowser/1.0', 'signature_name' => 'Lena Meier', 'quote_number' => 'AN-1', 'revision' => 1, 'via' => 'sign_in']);

    $thread = Thread::factory()->for($project, 'case')->create();
    $ownMessage = Message::factory()->for($thread)->create(['contact_id' => $subject->id, 'author_id' => null]);
    $partnerMessage = Message::factory()->for($thread)->create(['contact_id' => $partner->id, 'author_id' => null]);
    $quote = Quote::factory()->for($project, 'case')->create();
    $form = FormInstance::factory()->for($project, 'case')->create();

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$subject->public_id}/dsgvo/loeschen");

    $acceptance = QuoteAcceptance::query()->sole();
    expect(ClientCase::query()->whereKey($project->id)->exists())->toBeTrue()
        ->and(Gallery::query()->whereKey($gallery->id)->exists())->toBeTrue()
        ->and(Message::query()->whereKey($ownMessage->id)->exists())->toBeFalse()
        ->and(Message::query()->whereKey($partnerMessage->id)->exists())->toBeTrue()
        ->and(AssetComment::query()->exists())->toBeFalse()
        ->and(AssetFavorite::query()->exists())->toBeFalse()
        ->and(GalleryPrereleaseSignup::count())->toBe(0)
        ->and([$acceptance->ip, $acceptance->user_agent, $acceptance->signature_name])->toBe([null, null, null])
        ->and($subject->fresh()->street)->toBeNull()
        ->and($partner->fresh()->name)->toBe('Tom Kowalski');
});

it('deletes client accesses and api tokens, and cannot be run twice', function () {
    $contact = Contact::factory()->create();
    ClientAccess::create(['contact_id' => $contact->id, 'token_hash' => ClientAccess::hash('raw-token'), 'expires_at' => now()->addMinutes(15)]);
    $contact->createToken('guest');

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    expect(ClientAccess::where('contact_id', $contact->id)->exists())->toBeFalse()
        ->and($contact->fresh()->tokens()->exists())->toBeFalse();

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertStatus(409);
});

it('refuses non-owner roles and unauthenticated access', function (StaffRole $role) {
    $contact = Contact::factory()->create();

    $this->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/login');

    $this->actingAs(User::factory()->withMfa()->create(['role' => $role]), 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertForbidden();

    expect($contact->fresh()->dsgvo_erased_at)->toBeNull();
})->with([StaffRole::Manager, StaffRole::Contributor, StaffRole::Reader]);

it('erases inbound mail by contact and sender address, legacy docs and imported quotes including late writes', function () {
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $project = dsgvoErasableProject($contact);

    $row = fn (array $attributes) => InboundMessage::query()->create(['to_address' => 'inbox@studio.test', 'body' => 'Hallo', 'state' => InboundMessageState::Triage, ...$attributes]);
    $row(['from_address' => 'other@example.test', 'contact_id' => $contact->id]);
    $row(['from_address' => 'Lena@Example.test']);
    $keptMail = $row(['from_address' => 'someone@example.test']);

    $mineDoc = LegacyDocument::factory()->create(['type' => LegacyDocumentType::Other, 'contact_id' => $contact->id, 'file_path' => 'legacy-documents/t/mine.pdf']);
    $otherDoc = LegacyDocument::factory()->create(['contact_id' => Contact::factory()->create()->id, 'file_path' => 'legacy-documents/t/other.pdf']);
    Storage::disk('documents')->put($mineDoc->file_path, 'x');
    Storage::disk('documents')->put($otherDoc->file_path, 'x');

    $quote = QuoteImportController::attachFile(
        app(ImportQuote::class)(['number' => 'A-2019-07', 'sent_on' => '2019-06-21', 'status' => 'sent', 'total' => 119_000, 'vat_rate' => 1900], $project, null),
        legacyPdf('Müller Angebot.pdf'),
        null,
    );

    $landed = null;
    DB::listen(function ($query) use ($project, &$landed) {
        if ($landed === null && str_contains($query->sql, 'from "cases"') && str_contains($query->sql, 'for update')) {
            $landed = app(ImportQuote::class)(['number' => 'A-LATE', 'sent_on' => '2019-06-21', 'status' => 'sent', 'total' => 119_000, 'vat_rate' => 1900], $project, legacyPdf('spaet.pdf', 'b'));
        }
    });

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    expect(InboundMessage::query()->pluck('id')->all())->toBe([$keptMail->id])
        ->and(LegacyDocument::pluck('id')->all())->toBe([$otherDoc->id])
        ->and($landed)->not->toBeNull();
    Storage::disk('documents')->assertMissing([$mineDoc->file_path, $quote->file_path, $landed->file_path]);
    Storage::disk('documents')->assertExists($otherDoc->file_path);
});

it('scrubs deleted-gallery exports on shared projects and removes variants on sole-contact projects', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $shared = ClientCase::factory()->create();
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($tom, CaseContactRole::Partner);

    $toms = ['file' => 'x.jpg', 'by' => 'Tom Kowalski', 'contact' => $tom->public_id];
    $sharedExport = deletedGalleryExport('geteilt', $shared->id, [['file' => 'x.jpg', 'by' => 'Lena Meier', 'contact' => $lena->public_id], $toms], title: 'Lena Meier Portraits');

    $sole = dsgvoErasableProject($lena);
    $gallery = Gallery::query()->sole();
    $variants = cachedVariants("galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/a/x.jpg");
    $soleExport = deletedGalleryExport('frueher', $sole->id, [['file' => 'x.jpg', 'by' => 'Lena Meier', 'contact' => $lena->public_id]]);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$lena->public_id}/dsgvo/loeschen");

    expect(json_decode(Storage::disk('documents')->get($sharedExport), true))
        ->toBe(['gallery' => 'geteilt', 'title' => null, 'favorites' => [$toms], 'comments' => []]);
    Storage::disk('documents')->assertMissing($soleExport);
    foreach ($variants as $variant) {
        Storage::disk('media')->assertMissing($variant);
    }
});

function dsgvoSignedContract(ClientCase $project, Contact $contact): ContractSignature
{
    $contract = Contract::factory()->rendered()->for($project, 'case')->create();
    Storage::disk('documents')->put($contract->artifact_path, 'pdf');

    return ContractSignature::factory()->for($contract)->create(['contact_id' => $contact->id]);
}

it('keeps a signed contract of a project without a payment plan', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project = dsgvoErasableProject($contact);
    $signature = dsgvoSignedContract($project, $contact);
    $evidence = ['typed_name', 'ip_address', 'user_agent'];

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertRedirect('/kontakte');

    expect($signature->fresh()?->contract?->case?->name)->toBe('[gelöscht]')
        ->and($signature->fresh()->only($evidence))->toBe($signature->only($evidence))
        ->and(Quote::query()->exists())->toBeFalse()
        ->and($contact->fresh()->dsgvo_erased_at)->not->toBeNull();
    Storage::disk('documents')->assertExists($signature->contract->artifact_path);
});

it('keeps a signed contract of a project with a payment plan', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project = dsgvoErasableProject($contact);
    PaymentPlan::factory()->for(markBooked($project), 'case')->create();
    $signature = dsgvoSignedContract($project, $contact);

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertRedirect('/kontakte');

    expect($signature->fresh()?->contract?->case?->name)->toBe('[gelöscht]')
        ->and($contact->fresh()->dsgvo_erased_at)->not->toBeNull();
    Storage::disk('documents')->assertExists($signature->contract->artifact_path);
});

it('deletes nothing and says so when the erasure fails late', function () {
    Exceptions::fake();
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $project = dsgvoErasableProject($contact);
    Quote::query()->sole()->forceFill(['file_path' => 'quotes/t/angebot.pdf'])->saveQuietly();
    $field = $project->formInstances()->create(['name' => 'Fragebogen'])
        ->fields()->create(['label' => 'Vertrag', 'type' => 'file']);
    $field->files()->create(['path' => 'form-files/x.pdf', 'name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 3]);
    LegacyDocument::factory()->create(['type' => LegacyDocumentType::Other, 'contact_id' => $contact->id, 'file_path' => 'legacy-documents/t/mine.pdf']);
    foreach (['quotes/t/angebot.pdf', 'form-files/x.pdf', 'legacy-documents/t/mine.pdf'] as $path) {
        Storage::disk('documents')->put($path, 'x');
    }

    $snapshot = fn () => collect([
        'contacts', 'cases', 'galleries', 'assets', 'quotes', 'threads', 'messages', 'tasks', 'internal_notes', 'leads',
        'form_instances', 'form_instance_fields', 'form_instance_files', 'legacy_documents', 'audit_logs',
    ])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    $rows = $snapshot();
    $files = [Storage::disk('documents')->allFiles(), Storage::disk('media')->allFiles()];

    // The contact row is scrubbed last, after projects, files and messages.
    Contact::updating(fn () => throw new RuntimeException('late failure'));

    $this->actingAs($this->owner, 'staff')
        ->from("/kontakte/{$contact->public_id}")
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertRedirect("/kontakte/{$contact->public_id}")
        ->assertSessionHasErrors(['erase' => 'Löschen fehlgeschlagen. Es wurde nichts gelöscht.']);

    expect($snapshot())->toBe($rows)
        ->and([Storage::disk('documents')->allFiles(), Storage::disk('media')->allFiles()])->toBe($files);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'late failure');
});

it('finishes an erasure that fails only after its commit', function () {
    Exceptions::fake();
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    LegacyDocument::factory()->create(['type' => LegacyDocumentType::Other, 'contact_id' => $contact->id, 'file_path' => 'legacy-documents/t/mine.pdf']);
    $request = DsgvoRequest::create(['contact_id' => $contact->id, 'kind' => DsgvoRequest::ERASURE]);
    // The purge of the document is queued after the commit.
    Queue::extend('kaputt', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config)
        {
            return new class extends SyncQueue
            {
                protected function executeJob($job, $data = '', $queue = null)
                {
                    throw new RuntimeException('queue down');
                }
            };
        }
    });
    config(['queue.connections.kaputt' => ['driver' => 'kaputt'], 'queue.default' => 'kaputt']);

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertRedirect('/kontakte')
        ->assertSessionHasNoErrors();

    expect($contact->fresh()->isDsgvoErased())->toBeTrue()
        ->and($request->fresh()->handled_at)->not->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'queue down');
});

it('keeps the uploaded contracts of a contact and deletes the other uploads with their files', function () {
    $contact = Contact::factory()->create();
    $project = dsgvoErasableProject($contact);
    $mine = collect([LegacyDocumentType::Contract, LegacyDocumentType::Other])->map(fn ($type) => LegacyDocument::factory()->create([
        'type' => $type, 'contact_id' => $contact->id, 'case_id' => $project->id, 'file_path' => "legacy-documents/t/mine-{$type->value}.pdf",
    ]));
    $other = LegacyDocument::factory()->create(['type' => LegacyDocumentType::Other, 'contact_id' => Contact::factory()->create()->id, 'file_path' => 'legacy-documents/t/other.pdf']);
    foreach ([...$mine, $other] as $document) {
        Storage::disk('documents')->put($document->file_path, 'x');
    }
    $contract = $mine->first();

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    expect(LegacyDocument::orderBy('id')->pluck('id')->all())->toBe([$contract->id, $other->id]);
    expect(Storage::disk('documents')->allFiles())->toEqualCanonicalizing([$contract->file_path, $other->file_path]);
    $this->get("/kontakte/{$contact->public_id}")
        ->assertInertia(fn ($page) => $page->has('uploads', 1)->where('uploads.0.id', $contract->public_id)->where('uploads.0.hasDocument', true));
    $this->get('/vertraege')
        ->assertInertia(fn ($page) => $page->has('uploads', 1)->where('uploads.0.id', $contract->public_id));
});

it('deletes a kept uploaded contract of an erased contact on request', function () {
    $contact = Contact::factory()->create();
    $contract = LegacyDocument::factory()->create(['type' => LegacyDocumentType::Contract, 'contact_id' => $contact->id, 'file_path' => 'legacy-documents/t/mine.pdf']);
    Storage::disk('documents')->put($contract->file_path, 'x');
    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    $this->delete("/vertraege/dokumente/{$contract->public_id}")->assertRedirect();

    expect(LegacyDocument::query()->exists())->toBeFalse();
    Storage::disk('documents')->assertMissing($contract->file_path);
});

// Nachprüfung 3, Fund 2: gallery_email_verifications (inkl. pending_name) werden bei DSGVO-Löschung im eigenen Tenant entfernt
it('deletes gallery email verifications with pending_name for the erased contact email within the own tenant only', function () {
    $contact = Contact::factory()->create(['email' => 'Anna.Meier@Example.Test']);
    $otherProjectGallery = Gallery::factory()->create();
    $otherTenantId = '00000000-0000-4000-8000-000000000099';

    $ownLower = GalleryEmailVerification::create([
        'gallery_id' => $otherProjectGallery->id,
        'email' => 'anna.meier@example.test',
        'pending_name' => 'Anna Meier',
        'token_hash' => GalleryEmailVerification::hash('tok-own-lower'),
        'expires_at' => now()->addMinutes(30),
    ]);

    $ownMixed = GalleryEmailVerification::create([
        'gallery_id' => $otherProjectGallery->id,
        'email' => 'Anna.Meier@Example.Test',
        'pending_name' => 'Anna Alt',
        'token_hash' => GalleryEmailVerification::hash('tok-own-mixed'),
        'expires_at' => now()->addMinutes(30),
    ]);

    $otherEmail = GalleryEmailVerification::create([
        'gallery_id' => $otherProjectGallery->id,
        'email' => 'jemand@example.test',
        'pending_name' => 'Jemand Anders',
        'token_hash' => GalleryEmailVerification::hash('tok-other-email'),
        'expires_at' => now()->addMinutes(30),
    ]);

    $otherTenant = (new GalleryEmailVerification)->forceFill([
        'tenant_id' => $otherTenantId,
        'gallery_id' => $otherProjectGallery->id,
        'email' => 'anna.meier@example.test',
        'pending_name' => 'Anna Fremder Tenant',
        'token_hash' => GalleryEmailVerification::hash('tok-other-tenant'),
        'expires_at' => now()->addMinutes(30),
    ]);
    $otherTenant->save();

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertRedirect('/kontakte');

    expect(GalleryEmailVerification::withoutGlobalScope('tenant')->find($ownLower->id))->toBeNull()
        ->and(GalleryEmailVerification::withoutGlobalScope('tenant')->find($ownMixed->id))->toBeNull()
        ->and(GalleryEmailVerification::withoutGlobalScope('tenant')->find($otherEmail->id))->not->toBeNull()
        ->and(GalleryEmailVerification::withoutGlobalScope('tenant')->find($otherTenant->id))->not->toBeNull();
});

it('F-05: erases projectless threads with staff replies, free InvoiceDrafts without email, and merged gallery guest traces while keeping issued invoices', function () {
    $survivor = Contact::factory()->create([
        'name' => 'Clara Muster',
        'email' => 'clara.neu@example.test',
        'street' => 'Musterweg 1',
        'postcode' => '12345',
        'city' => 'Berlin',
    ]);
    $duplicate = Contact::factory()->create([
        'name' => 'Clara Alt',
        'email' => 'clara.alt@example.test',
    ]);

    // 1. Projectless thread (case_id = null) with subject containing name and a studio staff reply.
    $projectless = Thread::factory()->create(['case_id' => null, 'subject' => 'Anfrage Clara Muster']);
    $projectless->participants()->create(['contact_id' => $survivor->id]);
    $projectless->participants()->create(['user_id' => $this->owner->id]);
    $projectless->messages()->create(['contact_id' => $survivor->id, 'body' => 'Hallo Studio!']);
    $staffReply = $projectless->messages()->create(['author_id' => $this->owner->id, 'body' => 'Hallo Clara Muster, ruf unter +49 170 11122233 an.']);

    // 2. Free InvoiceDraft without contact_id and without email, plus unrelated draft and an issued invoice (must survive!).
    $freeOwnDraft = InvoiceDraft::create([
        'case_id' => null,
        'contact_id' => null,
        'created_by' => $this->owner->id,
        'payload' => [
            'contact' => [
                'name' => 'Clara Muster',
                'email' => null,
                'street' => 'Musterweg 1',
                'postcode' => '12345',
                'city' => 'Berlin',
            ],
            'items' => [['title' => 'Shooting', 'quantity' => 1, 'unit_price' => 50_000]],
        ],
    ]);
    $freeOtherDraft = InvoiceDraft::create([
        'case_id' => null,
        'contact_id' => null,
        'created_by' => $this->owner->id,
        'payload' => [
            'contact' => [
                'name' => 'Max Unbeteiligt',
                'email' => null,
                'street' => 'Fremdweg 9',
                'postcode' => '20095',
                'city' => 'Hamburg',
            ],
        ],
    ]);
    $retainedInvoice = Invoice::create([
        'case_id' => null,
        'contact_id' => $survivor->id,
        'number' => 'RE-F05-KEEP',
        'issued_at' => now(),
    ]);

    // 3. Gallery guest traces on duplicate's old email BEFORE MergeContacts.
    $otherProject = ClientCase::factory()->create(['name' => 'Fremde Hochzeit']);
    $gallery = Gallery::factory()->for($otherProject, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();
    $oldIdentifier = GalleryGuest::identifierFor($gallery, 'clara.alt@example.test');

    $guest = GalleryGuest::create([
        'gallery_id' => $gallery->id,
        'email' => 'clara.alt@example.test',
        'name' => 'Clara Alt',
        'identifier' => $oldIdentifier,
        'confirmed_at' => now(),
    ]);
    $comment = AssetComment::create([
        'gallery_version_id' => $version->id,
        'asset_key' => 'img-1',
        'guest_identifier' => $oldIdentifier,
        'author_name' => 'Clara Alt',
        'body' => 'Tolles Bild von Clara!',
    ]);
    $fav = AssetFavorite::create([
        'gallery_version_id' => $version->id,
        'asset_key' => 'img-1',
        'guest_identifier' => $oldIdentifier,
    ]);
    $verification = GalleryEmailVerification::create([
        'gallery_id' => $gallery->id,
        'email' => 'clara.alt@example.test',
        'pending_name' => 'Clara Alt',
        'token_hash' => GalleryEmailVerification::hash('f05-merge-verif'),
        'expires_at' => now()->addMinutes(30),
    ]);

    app(MergeContacts::class)($survivor, $duplicate, [], $this->owner);

    // Export of survivor after merge MUST find the migrated gallery guest traces.
    $exportJson = json_encode((new ExportContactDsgvoData)($survivor->fresh()), JSON_UNESCAPED_UNICODE);
    expect($exportJson)->toContain('Tolles Bild von Clara!');

    // Erase survivor -> projectless thread + staff reply, free InvoiceDraft, and all merged gallery guest traces MUST be gone; issued invoice & unrelated draft MUST remain.
    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$survivor->public_id}/dsgvo/loeschen")
        ->assertRedirect('/kontakte');

    expect(Thread::find($projectless->id))->toBeNull()
        ->and(Message::find($staffReply->id))->toBeNull()
        ->and(InvoiceDraft::find($freeOwnDraft->id))->toBeNull()
        ->and(InvoiceDraft::find($freeOtherDraft->id))->not->toBeNull()
        ->and(Invoice::find($retainedInvoice->id))->not->toBeNull()
        ->and(GalleryGuest::find($guest->id))->toBeNull()
        ->and(AssetComment::find($comment->id))->toBeNull()
        ->and(AssetFavorite::find($fav->id))->toBeNull()
        ->and(GalleryEmailVerification::find($verification->id))->toBeNull();
});
