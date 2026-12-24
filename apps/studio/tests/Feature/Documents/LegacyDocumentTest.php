<?php

use App\Crm\Models\Contact;
use App\Documents\Actions\AttachOriginalFile;
use App\Documents\Actions\DeleteLegacyDocument;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    $this->admin = staffMember(StaffRole::Admin);
    $this->actingAs($this->admin, 'staff');
});

function legacyBody(Contact $contact, array $override = []): array
{
    return [
        'number' => 'V-2019-1',
        'issued_on' => '2019-06-21',
        'amount' => 185000,
        'contact_id' => $contact->public_id,
        'file' => legacyPdf(),
        ...$override,
    ];
}

it('files a contract with its file under a contact', function () {
    $contact = Contact::factory()->create();
    $file = legacyPdf('Vertrag 2019.pdf');

    $this->post('/vertraege/dokumente', legacyBody($contact, ['file' => $file]))->assertRedirect();

    $document = LegacyDocument::sole();

    expect($document->type)->toBe(LegacyDocumentType::Contract)
        ->and($document->contact_id)->toBe($contact->id)
        ->and($document->number)->toBe('V-2019-1')
        ->and($document->amount)->toBe(185000)
        ->and($document->file_name)->toBe('Vertrag 2019.pdf')
        ->and($document->file_mime)->toBe('application/pdf')
        ->and($document->file_path)->toBe("legacy-documents/{$document->tenant_id}/{$document->public_id}-".substr($document->file_sha256, 0, 8).'.pdf')
        ->and($document->file_sha256)->toBe(hash_file('sha256', $file->getRealPath()))
        ->and($document->created_by)->toBe($this->admin->id);
    Storage::disk('documents')->assertExists($document->file_path);
    expect(AuditLog::where('event', 'legacy_document.created')->count())->toBe(1)
        ->and(json_encode(AuditLog::where('event', 'legacy_document.created')->first()->context))->not->toContain('V-2019-1');
});

it('files each section as its own type and refuses a mismatch', function () {
    $contact = Contact::factory()->create();

    $this->post('/kontakte/dokumente', legacyBody($contact))->assertRedirect();
    $this->post('/vertraege/dokumente', legacyBody($contact, ['file' => legacyPdf('b.pdf', 'b')]))->assertRedirect();
    $this->post('/rechnungen/dokumente', legacyBody($contact))->assertMethodNotAllowed();

    expect(LegacyDocument::orderBy('id')->pluck('type')->all())->toBe([LegacyDocumentType::Other, LegacyDocumentType::Contract]);

    $contract = LegacyDocument::where('type', 'contract')->sole();
    $this->get("/kontakte/dokumente/{$contract->public_id}/datei")->assertNotFound();
    $this->delete("/kontakte/dokumente/{$contract->public_id}")->assertNotFound();
    $this->delete("/vertraege/dokumente/{$contract->public_id}")->assertRedirect();
    expect(LegacyDocument::count())->toBe(1);
});

it('files on a project under its primary contact', function () {
    $project = bookedContactProject();

    $this->post('/vertraege/dokumente', ['issued_on' => '2018-01-02', 'case_id' => $project->public_id, 'file' => legacyPdf()])->assertRedirect();

    expect(LegacyDocument::sole())
        ->case_id->toBe($project->id)
        ->contact_id->toBe($project->primaryContact()->id);
});

it('requires a file on create and attaches one to a row without, once', function () {
    $contact = Contact::factory()->create();
    $this->post('/vertraege/dokumente', legacyBody($contact, ['file' => null]))->assertSessionHasErrors('file');

    $document = LegacyDocument::factory()->create(['contact_id' => $contact->id]);
    $this->post("/vertraege/dokumente/{$document->public_id}/datei", ['file' => legacyPng()])->assertRedirect();

    expect($document->fresh())->file_mime->toBe('image/png')->file_name->toBe('scan.png');
    expect(AuditLog::where('event', 'legacy_document.file_attached')->count())->toBe(1);

    $this->post("/vertraege/dokumente/{$document->public_id}/datei", ['file' => legacyPdf()])->assertStatus(409);
    expect($document->fresh()->file_mime)->toBe('image/png');
});

it('validates date, owner and file', function () {
    $contact = Contact::factory()->create();

    $this->post('/vertraege/dokumente', legacyBody($contact, ['issued_on' => now()->addDay()->format('Y-m-d')]))->assertSessionHasErrors('issued_on');
    $this->post('/vertraege/dokumente', legacyBody($contact, ['contact_id' => null]))->assertSessionHasErrors('contact_id');
    $this->post('/vertraege/dokumente', legacyBody($contact, ['file' => legacyUpload('<html><script>alert(1)</script></html>', 'x.pdf')]))->assertSessionHasErrors('file');
    $this->post('/vertraege/dokumente', legacyBody($contact, ['file' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')]))->assertSessionHasErrors('file');
    $this->post('/vertraege/dokumente', legacyBody($contact, ['type' => 'invoice']))->assertSessionHasNoErrors();

    expect(LegacyDocument::sole()->type)->toBe(LegacyDocumentType::Contract);
});

it('refuses the same file twice and leaves no row or object behind', function () {
    $contact = Contact::factory()->create();
    $this->post('/vertraege/dokumente', legacyBody($contact))->assertRedirect();

    $this->post('/vertraege/dokumente', legacyBody($contact, ['number' => 'X', 'file' => legacyPdf('copy.pdf')]))
        ->assertSessionHasErrors(['file' => 'Diese Datei ist schon hochgeladen.']);

    expect(LegacyDocument::count())->toBe(1)
        ->and(Storage::disk('documents')->allFiles('legacy-documents'))->toHaveCount(1);
    $this->post('/vertraege/dokumente', legacyBody($contact, ['number' => 'Y', 'file' => legacyPdf('other.pdf', 'b')]))->assertSessionHasNoErrors();
});

it('leaves no row when the disk fails', function () {
    Storage::shouldReceive('disk')->with('documents')->andReturn(new class
    {
        public function putFileAs(): bool
        {
            return false;
        }
    });
    $contact = Contact::factory()->create();

    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/vertraege/dokumente', legacyBody($contact)))->toThrow(RuntimeException::class);
    expect(LegacyDocument::count())->toBe(0);
});

it('names the stored file by detected type and strips path parts and quotes', function () {
    $contact = Contact::factory()->create();

    $this->post('/vertraege/dokumente', legacyBody($contact, ['file' => legacyPdf('..\\..\\evil/"Größe".exe')]))->assertRedirect();

    expect(LegacyDocument::sole())->file_name->toBe('Größe.pdf')->file_mime->toBe('application/pdf');
});

it('downloads the bytes under the original name with hardened headers', function () {
    $contact = Contact::factory()->create();
    $file = legacyPdf('Vertrag Müller "final".pdf');
    $this->post('/vertraege/dokumente', legacyBody($contact, ['file' => $file]))->assertRedirect();
    $document = LegacyDocument::sole();

    $response = $this->get("/vertraege/dokumente/{$document->public_id}/datei")->assertOk();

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

    $this->get("/vertraege/dokumente/{$document->public_id}/datei")->assertNotFound();
});

it('deletes the row and its object', function () {
    $contact = Contact::factory()->create();
    $this->post('/vertraege/dokumente', legacyBody($contact))->assertRedirect();
    $document = LegacyDocument::sole();

    $this->delete("/vertraege/dokumente/{$document->public_id}")->assertRedirect();

    expect(LegacyDocument::count())->toBe(0)->and(Storage::disk('documents')->allFiles())->toBe([]);
    expect(AuditLog::where('event', 'legacy_document.deleted')->count())->toBe(1);
});

it('refuses every route to a contributor', function () {
    $document = LegacyDocument::factory()->create();
    $this->actingAs(staffMember(StaffRole::Contributor), 'staff');

    $this->post('/vertraege/dokumente', legacyBody(Contact::factory()->create()))->assertForbidden();
    $this->post("/vertraege/dokumente/{$document->public_id}/datei", ['file' => legacyPdf()])->assertForbidden();
    $this->get("/vertraege/dokumente/{$document->public_id}/datei")->assertForbidden();
    $this->delete("/vertraege/dokumente/{$document->public_id}")->assertForbidden();
});

it('lists the uploads on /vertraege and on the contact', function () {
    $contact = Contact::factory()->create();
    LegacyDocument::factory()->create(['contact_id' => $contact->id]);
    LegacyDocument::factory()->create(['contact_id' => $contact->id, 'type' => LegacyDocumentType::Other]);

    $contracts = $this->get('/vertraege')->assertOk()->viewData('page')['props'];
    $this->get("/kontakte/{$contact->public_id}")->assertInertia(fn ($page) => $page->has('uploads', 2));

    expect($contracts['uploads'])->toHaveCount(1)
        ->and(integerIdPaths($contracts['uploads']))->toBe([]);
});

it('treats another tenant as absent', function () {
    $foreign = LegacyDocument::factory()->create();
    DB::table('legacy_documents')->update(['tenant_id' => (string) Str::uuid()]);

    $this->get("/vertraege/dokumente/{$foreign->public_id}/datei")->assertNotFound();
    $this->post("/vertraege/dokumente/{$foreign->public_id}/datei", ['file' => legacyPdf()])->assertNotFound();
    $this->delete("/vertraege/dokumente/{$foreign->public_id}")->assertNotFound();

    $contact = Contact::factory()->create();
    DB::table('contacts')->update(['tenant_id' => (string) Str::uuid()]);
    $this->post('/vertraege/dokumente', legacyBody($contact))->assertNotFound();
});

it('refuses a type outside contract and other in the database', function () {
    expect(fn () => DB::table('legacy_documents')->insert([
        'tenant_id' => config('tenancy.tenant_id'), 'public_id' => 'x', 'type' => 'invoice', 'issued_on' => '2019-01-01', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('removes the object when the delete starts from a stale read', function () {
    $document = LegacyDocument::factory()->create(['contact_id' => Contact::factory()->create()->id]);
    $stale = LegacyDocument::find($document->id);

    app(AttachOriginalFile::class)(LegacyDocument::find($document->id), legacyPdf());
    $path = LegacyDocument::find($document->id)->file_path;
    Storage::disk('documents')->assertExists($path);

    app(DeleteLegacyDocument::class)($stale);

    Storage::disk('documents')->assertMissing($path);
});

it('files an original in the documents area', function () {
    Storage::fake('media');

    $this->post('/vertraege/dokumente', legacyBody(Contact::factory()->create()))->assertRedirect();

    $path = LegacyDocument::sole()->file_path;
    Storage::disk('documents')->assertExists($path);
    Storage::disk('media')->assertMissing($path);
});
