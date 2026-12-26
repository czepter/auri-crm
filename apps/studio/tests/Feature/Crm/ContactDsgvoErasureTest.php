<?php

use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSignature;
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
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GalleryVersion;
use App\Media\Models\Asset;
use App\Models\AuditLog;
use App\Models\User;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Portal\Models\ClientAccess;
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
    Storage::fake('media');
    Storage::fake('documents');
});

/** A sole-contact project with a gallery asset, a quote, a thread and a note — the ordinary case. */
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

it('erases a sole-contact project outright, including its storage objects', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test', 'social_profiles' => [['platform' => 'instagram', 'value' => '@lena']]]);
    $project = dsgvoErasableProject($contact);
    $asset = Asset::query()->sole();

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertRedirect('/kontakte');

    expect(ClientCase::query()->whereKey($project->id)->exists())->toBeFalse()
        ->and(Gallery::query()->exists())->toBeFalse()
        ->and(Quote::query()->exists())->toBeFalse()
        ->and(Thread::query()->exists())->toBeFalse()
        ->and(Message::query()->exists())->toBeFalse()
        ->and(Task::query()->exists())->toBeFalse()
        ->and(InternalNote::query()->exists())->toBeFalse()
        ->and(Lead::query()->exists())->toBeFalse();

    Storage::disk('media')->assertMissing($asset->key);

    $contact->refresh();
    expect($contact->name)->not->toBe('Lena Meier')
        ->and($contact->email)->toBeNull()
        ->and($contact->phone)->toBeNull()
        ->and($contact->social_profiles)->toBeNull()
        ->and($contact->dsgvo_erased_at)->not->toBeNull()
        // The row survives — never dropped outright, see EraseContactDsgvo's
        // own doc comment on why.
        ->and(Contact::query()->whereKey($contact->id)->exists())->toBeTrue();
});

it('keeps the payment plan, its issued invoices and their PDFs when erasing a booked project', function () {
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

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    expect($installment->fresh()?->invoice?->number)->toBe('RE-2026-0001')
        ->and($project->fresh()->name)->toBe('[gelöscht]')
        ->and(Quote::query()->exists())->toBeFalse();

    Storage::disk('documents')->assertExists($invoice->pdf_path);
});

it('exports and erases the address, comments and favorites of a contact on a shared project', function () {
    $contact = Contact::factory()->create(['street' => 'Lindenweg 4', 'postcode' => '07743', 'city' => 'Jena']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Partner);
    $version = GalleryVersion::factory()->for(Gallery::factory()->for($project, 'case'))->create();
    AssetComment::factory()->for($version)->create(['contact_id' => $contact->id, 'body' => 'Bitte in Farbe']);
    AssetFavorite::factory()->for($version)->create(['contact_id' => $contact->id]);
    $quote = Quote::factory()->for($project, 'case')->create();
    QuoteAcceptance::create(['quote_id' => $quote->id, 'contact_id' => $contact->id, 'accepted_at' => now(), 'ip' => '203.0.113.7', 'user_agent' => 'TestBrowser/1.0', 'signature_name' => 'Lena Meier', 'quote_number' => 'AN-1', 'revision' => 1, 'via' => 'sign_in']);

    $data = json_decode(
        $this->actingAs($this->owner, 'staff')->get("/kontakte/{$contact->public_id}/dsgvo/export")->getContent(),
        true
    );

    expect($data['contact']['city'])->toBe('Jena')
        ->and($data['projects'][0]['type'])->toBe($project->type->key)
        ->and($data['asset_comments'][0]['body'])->toBe('Bitte in Farbe')
        ->and($data['asset_favorites'])->toHaveCount(1)
        ->and($data['quote_acceptances'][0])->toMatchArray(['quote_number' => 'AN-1', 'signature_name' => 'Lena Meier', 'ip' => '203.0.113.7']);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    $contact->refresh();
    expect($contact->street)->toBeNull()
        ->and($contact->postcode)->toBeNull()
        ->and($contact->city)->toBeNull()
        ->and(AssetComment::query()->exists())->toBeFalse()
        ->and(AssetFavorite::query()->exists())->toBeFalse();

    $acceptance = QuoteAcceptance::query()->sole();
    expect([$acceptance->ip, $acceptance->user_agent, $acceptance->signature_name])->toBe([null, null, null])
        ->and($acceptance->quote_number)->toBe('AN-1');
});

it('records one audit event naming only the opaque public_id, never PII', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    dsgvoErasableProject($contact);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    $row = AuditLog::where('event', 'contact.dsgvo_erased')->sole();

    expect($row->subject)->toBe($contact->public_id)
        ->and($row->actor_id)->toBe($this->owner->id)
        ->and(json_encode($row->context))->not->toContain('Lena Meier');
});

it("leaves a project shared with another contact alone, beyond this contact's own fingerprints", function () {
    $subject = Contact::factory()->create();
    $partner = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $project = ClientCase::factory()->create();
    $project->attachContact($subject, CaseContactRole::Primary);
    $project->attachContact($partner, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    $thread = Thread::factory()->for($project, 'case')->create();
    $ownMessage = Message::factory()->for($thread)->create(['contact_id' => $subject->id, 'author_id' => null]);
    $partnerMessage = Message::factory()->for($thread)->create(['contact_id' => $partner->id, 'author_id' => null]);
    $quote = Quote::factory()->for($project, 'case')->create();
    $form = FormInstance::factory()->for($project, 'case')->create();

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$subject->public_id}/dsgvo/loeschen");

    expect(ClientCase::query()->whereKey($project->id)->exists())->toBeTrue()
        ->and(Gallery::query()->whereKey($gallery->id)->exists())->toBeTrue()
        ->and(Message::query()->whereKey($ownMessage->id)->exists())->toBeFalse()
        ->and(Message::query()->whereKey($partnerMessage->id)->exists())->toBeTrue()
        ->and($project->fresh()->contacts()->whereKey($subject->id)->exists())->toBeFalse()
        ->and($project->fresh()->contacts()->whereKey($partner->id)->exists())->toBeTrue()
        ->and($partner->fresh()->name)->toBe('Tom Kowalski')
        ->and($quote->fresh()->share_token)->not->toBe($quote->share_token)
        ->and($form->fresh()->share_token)->not->toBe($form->share_token);
});

it('deletes client accesses and api tokens, and cannot be run twice', function () {
    $contact = Contact::factory()->create();
    ClientAccess::create([
        'contact_id' => $contact->id,
        'token_hash' => ClientAccess::hash('raw-token'),
        'expires_at' => now()->addMinutes(15),
    ]);
    $contact->createToken('guest');

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    expect(ClientAccess::where('contact_id', $contact->id)->exists())->toBeFalse()
        ->and($contact->fresh()->tokens()->exists())->toBeFalse();

    $this->actingAs($this->owner, 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertStatus(409);
});

// Personal-data fix round 1: GalleryPrereleaseSignup carries no contact_id
// (same reason ClientAccess above does not need to be the model here),
// matched by address instead — including on a gallery under a *shared*
// project, the gap detaching from it alone would have left open.
it('deletes a pre-release signup by address, even on a gallery shared with another contact', function () {
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $partner = Contact::factory()->create();
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $project->attachContact($partner, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    GalleryPrereleaseSignup::create(['gallery_id' => $gallery->id, 'email' => 'Lena@Example.test']);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    expect(GalleryPrereleaseSignup::count())->toBe(0)
        // The shared gallery itself is untouched — only the signup goes.
        ->and(Gallery::query()->whereKey($gallery->id)->exists())->toBeTrue();
});

it("shows a contact's own pre-release signups in the DSGVO export, matched by address", function () {
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $gallery = Gallery::factory()->create(['title' => 'Vorab-Galerie']);
    $gallery->forceFill(['prerelease_at' => now()])->save();
    GalleryPrereleaseSignup::create(['gallery_id' => $gallery->id, 'email' => 'Lena@Example.test']);

    $response = $this->actingAs($this->owner, 'staff')->get("/kontakte/{$contact->public_id}/dsgvo/export");

    $body = json_decode($response->getContent(), true);
    expect($body['gallery_prerelease_signups'])->toHaveCount(1)
        ->and($body['gallery_prerelease_signups'][0]['gallery'])->toBe($gallery->public_id);
});

it('refuses every role but the owner', function (StaffRole $role) {
    $contact = Contact::factory()->create();

    $this->actingAs(User::factory()->withMfa()->create(['role' => $role]), 'staff')
        ->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")
        ->assertForbidden();

    expect($contact->fresh()->dsgvo_erased_at)->toBeNull();
})->with([StaffRole::Manager, StaffRole::Contributor, StaffRole::Contributor, StaffRole::Contributor]);

it('rejects unauthenticated access', function () {
    $contact = Contact::factory()->create();

    $this->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/login');
});

it('erases inbound mail by contact and by sender address', function () {
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $row = fn (array $attributes) => InboundMessage::query()->create([
        'to_address' => 'inbox@studio.test',
        'body' => 'Hallo',
        'state' => InboundMessageState::Triage,
        ...$attributes,
    ]);
    $row(['from_address' => 'other@example.test', 'contact_id' => $contact->id]);
    $row(['from_address' => 'Lena@Example.test']);
    $kept = $row(['from_address' => 'someone@example.test']);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    expect(InboundMessage::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('deletes uploaded form files from the disk', function () {
    $contact = Contact::factory()->create();
    $project = dsgvoErasableProject($contact);
    $field = $project->formInstances()->create(['name' => 'Fragebogen'])
        ->fields()->create(['label' => 'Vertrag', 'type' => 'file']);
    $field->files()->create(['path' => 'form-files/x.pdf', 'name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 3]);
    Storage::disk('documents')->put('form-files/x.pdf', 'pdf');

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    Storage::disk('documents')->assertMissing('form-files/x.pdf');
    expect(FormInstanceFile::query()->exists())->toBeFalse();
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

it('keeps the original of an imported invoice and drops the name it carries', function () {
    $contact = Contact::factory()->create();
    $invoice = app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        null,
        legacyPdf('Müller Rechnung.pdf'),
    );

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    expect($invoice->fresh()->file_name)->toBe('dokument.pdf');
    Storage::disk('documents')->assertExists($invoice->file_path);
});

it('keeps the original of an imported credit note and drops the name it carries', function () {
    $contact = Contact::factory()->create();
    $invoice = app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        null,
        null,
    );
    $note = app(ImportCreditNote::class)($invoice, ['number' => 'GS-1', 'issued_on' => '2019-08-02', 'amount' => 5_000], legacyPdf('Müller Gutschrift.pdf'));

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    expect($note->fresh()->file_name)->toBe('dokument.pdf');
    Storage::disk('documents')->assertExists($note->file_path);
});

it('exports the file name of an imported quote and deletes its original with the project', function () {
    $contact = Contact::factory()->create();
    $project = dsgvoErasableProject($contact);
    $quote = app(ImportQuote::class)(
        ['number' => 'A-2019-07', 'sent_on' => '2019-06-21', 'status' => 'sent', 'total' => 119_000, 'vat_rate' => 1900],
        $project,
        null,
    );
    $quote = QuoteImportController::attachFile($quote, legacyPdf('Müller Angebot.pdf'), null);
    Storage::disk('documents')->assertExists($quote->file_path);

    $data = json_decode($this->actingAs($this->owner, 'staff')->get("/kontakte/{$contact->public_id}/dsgvo/export")->getContent(), true);
    expect(collect($data['projects'])->pluck('quotes')->flatten(1)->pluck('file_name')->all())->toContain('Müller Angebot.pdf');

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    Storage::disk('documents')->assertMissing($quote->file_path);
    expect(Quote::query()->whereKey($quote->id)->exists())->toBeFalse();
});

it('deletes the original of an import that lands in the project after the first read', function () {
    $contact = Contact::factory()->create();
    $project = dsgvoErasableProject($contact);
    $landed = null;

    DB::listen(function ($query) use ($project, &$landed) {
        if ($landed === null && str_contains($query->sql, 'from "cases"') && str_contains($query->sql, 'for update')) {
            $landed = app(ImportQuote::class)(
                ['number' => 'A-LATE', 'sent_on' => '2019-06-21', 'status' => 'sent', 'total' => 119_000, 'vat_rate' => 1900],
                $project,
                legacyPdf('spaet.pdf'),
            );
        }
    });

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    expect($landed)->not->toBeNull();
    Storage::disk('documents')->assertMissing($landed->file_path);
    expect(Quote::query()->exists())->toBeFalse();
});

it('removes the variants and the favorite files of deleted galleries with a sole-contact project', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project = dsgvoErasableProject($contact);
    $gallery = Gallery::query()->sole();
    $variants = cachedVariants("galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/a/x.jpg");
    $export = deletedGalleryExport('frueher', $project->id, [['file' => 'x.jpg', 'by' => 'Lena Meier', 'contact' => $contact->public_id]]);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$contact->public_id}/dsgvo/loeschen");

    foreach ($variants as $variant) {
        Storage::disk('media')->assertMissing($variant);
    }
    Storage::disk('documents')->assertMissing($export);
});

it('takes only this contact out of the favorite files of a shared project and of galleries without one', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $project = ClientCase::factory()->create();
    $project->attachContact($lena, CaseContactRole::Primary);
    $project->attachContact($tom, CaseContactRole::Partner);
    $gallery = Gallery::factory()->for($project, 'case')->create();
    $asset = Asset::factory()->for($gallery)->create(['key' => "galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/a/x.jpg"]);
    Storage::disk('media')->put($asset->key, 'bytes');
    $variants = cachedVariants($asset->key);

    $toms = ['file' => 'x.jpg', 'by' => 'Tom Kowalski', 'contact' => $tom->public_id];
    $shared = deletedGalleryExport('geteilt', $project->id,
        [['file' => 'x.jpg', 'by' => 'Lena Meier', 'contact' => $lena->public_id], $toms, ['file' => 'y.jpg', 'by' => 'Lena Meier']],
        [['file' => 'x.jpg', 'by' => 'Lena Meier', 'contact' => $lena->public_id, 'body' => 'Bitte in Farbe']],
    );
    $loose = deletedGalleryExport('ohne-projekt', null, [['file' => 'z.jpg', 'by' => 'Lena Meier']]);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$lena->public_id}/dsgvo/loeschen");

    $read = fn (string $path) => json_decode(Storage::disk('documents')->get($path), true);
    expect($read($shared)['favorites'])->toBe([$toms])
        ->and($read($shared)['comments'])->toBe([])
        ->and($read($loose)['favorites'])->toBe([])
        ->and(Gallery::query()->whereKey($gallery->id)->exists())->toBeTrue();
    Storage::disk('media')->assertExists([$asset->key, ...$variants]);
});

it('keeps an old favorite whose name another contact shares', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier']);
    Contact::factory()->create(['name' => 'Lena Meier']);
    $path = deletedGalleryExport('alt', null, [['file' => 'z.jpg', 'by' => 'Lena Meier']]);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$lena->public_id}/dsgvo/loeschen");

    expect(json_decode(Storage::disk('documents')->get($path), true)['favorites'])->toBe([['file' => 'z.jpg', 'by' => 'Lena Meier']]);
});

/** Lena and Tom on one project; the export as the job should leave it, with $favorites left over. */
function lenaAndTom(): array
{
    $lena = Contact::factory()->create(['name' => 'Lena Meier']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $project = ClientCase::factory()->create();
    $project->attachContact($lena, CaseContactRole::Primary);
    $project->attachContact($tom, CaseContactRole::Partner);

    return [$lena, $tom, $project];
}

it('takes the gallery title out of the files of deleted galleries in a shared project', function () {
    [$lena, $tom, $project] = lenaAndTom();
    $toms = ['file' => 'x.jpg', 'by' => 'Tom Kowalski', 'contact' => $tom->public_id];
    $path = deletedGalleryExport('geteilt', $project->id, [['file' => 'x.jpg', 'by' => 'Lena Meier', 'contact' => $lena->public_id], $toms], title: 'Lena Meier Portraits');

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$lena->public_id}/dsgvo/loeschen");

    expect(json_decode(Storage::disk('documents')->get($path), true))
        ->toBe(['gallery' => 'geteilt', 'title' => null, 'favorites' => [$toms], 'comments' => []]);
});

it('takes the gallery title out of an old file without contact ids on erasure', function () {
    [$lena, , $project] = lenaAndTom();
    $toms = ['file' => 'z.jpg', 'by' => 'Tom Kowalski'];
    $path = deletedGalleryExport('alt', $project->id, [['file' => 'y.jpg', 'by' => 'Lena Meier'], $toms], [['file' => 'z.jpg', 'by' => 'Tom Kowalski', 'body' => 'Schön']], 'Lena Meier Portraits');

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$lena->public_id}/dsgvo/loeschen");

    expect(json_decode(Storage::disk('documents')->get($path), true))
        ->toBe(['gallery' => 'alt', 'title' => null, 'favorites' => [$toms], 'comments' => [['file' => 'z.jpg', 'by' => 'Tom Kowalski', 'body' => 'Schön']]]);
});

it('leaves the files of other projects and of galleries without one unchanged', function () {
    [$lena, $tom] = lenaAndTom();
    $other = ClientCase::factory()->create();
    $other->attachContact($tom, CaseContactRole::Primary);
    $paths = [
        deletedGalleryExport('anderes', $other->id, [['file' => 'x.jpg', 'by' => 'Tom Kowalski', 'contact' => $tom->public_id]], title: 'Lena Meier Portraits'),
        deletedGalleryExport('ohne-projekt', null, [['file' => 'z.jpg', 'by' => 'Tom Kowalski']], title: 'Lena Meier Portraits'),
    ];
    $before = array_map(fn (string $path) => Storage::disk('documents')->get($path), $paths);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$lena->public_id}/dsgvo/loeschen");

    expect(array_map(fn (string $path) => Storage::disk('documents')->get($path), $paths))->toBe($before);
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
