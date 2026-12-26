<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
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
use App\Quotes\Actions\ImportQuote;
use App\Quotes\Http\Controllers\QuoteImportController;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteAcceptance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    $mineDoc = LegacyDocument::factory()->create(['type' => LegacyDocumentType::Contract, 'contact_id' => $contact->id, 'file_path' => 'legacy-documents/t/mine.pdf']);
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
