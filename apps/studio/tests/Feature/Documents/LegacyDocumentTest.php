<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Numbering\Models\NumberCounter;
use App\Payments\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');
    $this->admin = staffMember(StaffRole::Admin);
    $this->actingAs($this->admin, 'staff');
});

function legacyBody(Contact $contact, array $override = []): array
{
    return [
        'type' => 'invoice',
        'number' => '2019-0114',
        'issued_on' => '2019-06-21',
        'amount' => 185000,
        'contact_id' => $contact->public_id,
        ...$override,
    ];
}

it('files a document with its file under a contact', function () {
    $contact = Contact::factory()->create();
    $file = legacyPdf('Rechnung 2019.pdf');

    $this->post('/altdokumente', legacyBody($contact, ['file' => $file]))->assertRedirect();

    $document = LegacyDocument::sole();

    expect($document->contact_id)->toBe($contact->id)
        ->and($document->number)->toBe('2019-0114')
        ->and($document->amount)->toBe(185000)
        ->and($document->file_name)->toBe('Rechnung 2019.pdf')
        ->and($document->file_mime)->toBe('application/pdf')
        ->and($document->file_path)->toBe("legacy-documents/{$document->tenant_id}/{$document->public_id}.pdf")
        ->and($document->file_sha256)->toBe(hash_file('sha256', $file->getRealPath()))
        ->and($document->created_by)->toBe($this->admin->id);
    Storage::disk('s3')->assertExists($document->file_path);
    expect(AuditLog::where('event', 'legacy_document.created')->count())->toBe(1)
        ->and(AuditLog::where('event', 'legacy_document.file_attached')->count())->toBe(0)
        ->and(json_encode(AuditLog::where('event', 'legacy_document.created')->first()->context))->not->toContain('2019-0114');
});

it('files on a project under its primary contact', function () {
    $project = bookedContactProject();

    $this->post('/altdokumente', ['type' => 'quote', 'number' => 'A-1', 'issued_on' => '2018-01-02', 'case_id' => $project->public_id])->assertRedirect();

    expect(LegacyDocument::sole())
        ->case_id->toBe($project->id)
        ->contact_id->toBe($project->primaryContact()->id);
});

it('stores without a file, attaches one later and refuses a second', function () {
    $contact = Contact::factory()->create();
    $this->post('/altdokumente', legacyBody($contact))->assertRedirect();
    $document = LegacyDocument::sole();

    expect($document->hasFile())->toBeFalse();

    $this->post("/altdokumente/{$document->public_id}/datei", ['file' => legacyPng()])->assertRedirect();

    expect($document->fresh())->file_mime->toBe('image/png')->file_name->toBe('scan.png');
    expect(AuditLog::where('event', 'legacy_document.file_attached')->count())->toBe(1);

    $this->post("/altdokumente/{$document->public_id}/datei", ['file' => legacyPdf()])->assertStatus(409);
    expect($document->fresh()->file_mime)->toBe('image/png');
});

it('validates number, date, owner and file', function () {
    $contact = Contact::factory()->create();

    $this->post('/altdokumente', legacyBody($contact, ['number' => null]))->assertSessionHasErrors('number');
    $this->post('/altdokumente', legacyBody($contact, ['number' => null, 'type' => 'other']))->assertSessionHasNoErrors();
    $this->post('/altdokumente', legacyBody($contact, ['issued_on' => now()->addDay()->format('Y-m-d')]))->assertSessionHasErrors('issued_on');
    $this->post('/altdokumente', legacyBody($contact, ['contact_id' => null]))->assertSessionHasErrors('contact_id');
    $this->post('/altdokumente', legacyBody($contact, ['file' => legacyUpload('<html><script>alert(1)</script></html>', 'x.pdf')]))->assertSessionHasErrors('file');
    $this->post('/altdokumente', legacyBody($contact, ['file' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')]))->assertSessionHasErrors('file');

    expect(LegacyDocument::count())->toBe(1);
});

it('refuses the same file twice and leaves no row or object behind', function () {
    $contact = Contact::factory()->create();
    $this->post('/altdokumente', legacyBody($contact, ['file' => legacyPdf()]))->assertRedirect();

    $this->post('/altdokumente', legacyBody($contact, ['number' => 'X', 'file' => legacyPdf('copy.pdf')]))
        ->assertSessionHasErrors(['file' => 'Diese Datei liegt schon im Archiv.']);

    expect(LegacyDocument::count())->toBe(1)
        ->and(Storage::disk('s3')->allFiles('legacy-documents'))->toHaveCount(1);
    $this->post('/altdokumente', legacyBody($contact, ['number' => 'Y', 'file' => legacyPdf('other.pdf', 'b')]))->assertSessionHasNoErrors();
});

it('leaves no row when the disk fails', function () {
    Storage::shouldReceive('disk')->with('s3')->andReturn(new class
    {
        public function putFileAs(): bool
        {
            return false;
        }
    });
    $contact = Contact::factory()->create();

    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/altdokumente', legacyBody($contact, ['file' => legacyPdf()])))->toThrow(RuntimeException::class);
    expect(LegacyDocument::count())->toBe(0);
});

it('names the stored file by detected type and strips path parts and quotes', function () {
    $contact = Contact::factory()->create();

    $this->post('/altdokumente', legacyBody($contact, ['file' => legacyPdf('..\\..\\evil/"Größe".exe')]))->assertRedirect();

    expect(LegacyDocument::sole())->file_name->toBe('Größe.pdf')->file_mime->toBe('application/pdf');
});

it('downloads the bytes under the original name with hardened headers', function () {
    $contact = Contact::factory()->create();
    $file = legacyPdf('Rechnung Müller "final".pdf');
    $this->post('/altdokumente', legacyBody($contact, ['file' => $file]))->assertRedirect();
    $document = LegacyDocument::sole();

    $response = $this->get("/altdokumente/{$document->public_id}/datei")->assertOk();

    expect($response->streamedContent())->toBe(file_get_contents($file->getRealPath()))
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->headers->get('Content-Disposition'))->toContain('filename=')
        ->and($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('answers 404 for a download without a file', function () {
    $document = LegacyDocument::factory()->create();

    $this->get("/altdokumente/{$document->public_id}/datei")->assertNotFound();
});

it('deletes the row and its object', function () {
    $contact = Contact::factory()->create();
    $this->post('/altdokumente', legacyBody($contact, ['file' => legacyPdf()]))->assertRedirect();
    $document = LegacyDocument::sole();

    $this->delete("/altdokumente/{$document->public_id}")->assertRedirect();

    expect(LegacyDocument::count())->toBe(0)->and(Storage::disk('s3')->allFiles())->toBe([]);
    expect(AuditLog::where('event', 'legacy_document.deleted')->count())->toBe(1);
});

it('refuses every route to a contributor', function () {
    $document = LegacyDocument::factory()->create();
    $this->actingAs(staffMember(StaffRole::Contributor), 'staff');

    $this->post('/altdokumente', legacyBody(Contact::factory()->create()))->assertForbidden();
    $this->post("/altdokumente/{$document->public_id}/datei", ['file' => legacyPdf()])->assertForbidden();
    $this->get("/altdokumente/{$document->public_id}/datei")->assertForbidden();
    $this->delete("/altdokumente/{$document->public_id}")->assertForbidden();
});

it('hides archived quotes from a contributor on /angebote', function () {
    $contact = Contact::factory()->create();
    LegacyDocument::factory()->create(['contact_id' => $contact->id, 'type' => LegacyDocumentType::Quote]);

    $this->get("/kontakte/{$contact->public_id}")->assertInertia(fn ($page) => $page->has('archive', 1));
    $this->get('/angebote')->assertInertia(fn ($page) => $page->has('archive', 1));

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff');

    $this->get('/angebote')->assertInertia(fn ($page) => $page->has('archive', 0));
});

it('treats another tenant as absent', function () {
    $foreign = LegacyDocument::factory()->create();
    DB::table('legacy_documents')->update(['tenant_id' => (string) Str::uuid()]);

    $this->get("/altdokumente/{$foreign->public_id}/datei")->assertNotFound();
    $this->post("/altdokumente/{$foreign->public_id}/datei", ['file' => legacyPdf()])->assertNotFound();
    $this->delete("/altdokumente/{$foreign->public_id}")->assertNotFound();

    $contact = Contact::factory()->create();
    DB::table('contacts')->update(['tenant_id' => (string) Str::uuid()]);
    $this->post('/altdokumente', legacyBody($contact))->assertNotFound();
});

it('lists archived rows on /rechnungen and /angebote by type, without ids and without touching numbering', function () {
    $contact = Contact::factory()->create();
    LegacyDocument::factory()->create(['contact_id' => $contact->id, 'type' => LegacyDocumentType::Invoice]);
    LegacyDocument::factory()->create(['contact_id' => $contact->id, 'type' => LegacyDocumentType::CreditNote]);
    LegacyDocument::factory()->create(['contact_id' => $contact->id, 'type' => LegacyDocumentType::Quote]);
    LegacyDocument::factory()->create(['contact_id' => $contact->id, 'type' => LegacyDocumentType::Other]);

    $invoices = $this->get('/rechnungen')->assertOk()->viewData('page')['props'];
    $quotes = $this->get('/angebote')->assertOk()->viewData('page')['props'];

    expect(collect($invoices['archive'])->pluck('type')->sort()->values()->all())->toBe(['credit_note', 'invoice'])
        ->and(collect($quotes['archive'])->pluck('type')->all())->toBe(['quote'])
        ->and(integerIdPaths($invoices['archive']))->toBe([])
        ->and(integerIdPaths($quotes['archive']))->toBe([]);
    expect(Invoice::count())->toBe(0)->and(NumberCounter::count())->toBe(0);
});

it('shows a project its own archive', function () {
    $project = ClientCase::factory()->booked()->create();
    LegacyDocument::factory()->create(['case_id' => $project->id]);
    LegacyDocument::factory()->create();

    $this->get("/auftraege/{$project->public_id}/rechnungen")->assertInertia(fn ($page) => $page->has('archive', 1));
});
