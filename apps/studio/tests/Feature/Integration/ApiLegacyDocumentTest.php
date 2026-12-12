<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Models\LegacyDocument;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    Storage::fake('s3');
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));
});

function legacyJson(Contact $contact, array $override = []): array
{
    return ['type' => 'invoice', 'number' => '2019-0114', 'issued_on' => '2019-06-21', 'amount' => 185000, 'contact_id' => $contact->public_id, ...$override];
}

/** The signed path, without the host the url carries. */
function legacyUploadPath(string $url): string
{
    return Str::after($url, config('services.api.url'));
}

it('creates as json, hands back a signed upload url and takes the file there without a bearer', function () {
    $contact = Contact::factory()->create();

    $created = $this->withHeader('Idempotency-Key', 'ld-1')->postJson('/api/documents/archive', legacyJson($contact))
        ->assertCreated()
        ->assertJsonPath('data.hasDocument', false)
        ->assertJsonPath('data.contact', $contact->name);
    $url = $created->json('upload.url');
    $id = $created->json('data.id');

    expect($url)->toStartWith(config('services.api.url').'/api/documents/archive/'.$id.'/upload')
        ->and(integerIdPaths($created->json()))->toBe([]);

    $this->withHeaders(['Authorization' => ''])
        ->post(legacyUploadPath($url), ['file' => legacyPdf()], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.hasDocument', true);

    $this->post(legacyUploadPath($url), ['file' => legacyPdf('b.pdf', 'b')], ['Accept' => 'application/json'])->assertStatus(409);
    expect(LegacyDocument::sole()->file_name)->toBe('rechnung.pdf');
});

it('creates as multipart with the file and returns no upload', function () {
    $contact = Contact::factory()->create();

    $this->withHeader('Idempotency-Key', 'ld-2')->post('/api/documents/archive', [...legacyJson($contact), 'file' => legacyPng()], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('upload', null)
        ->assertJsonPath('data.fileName', 'scan.png');
});

it('lists with filters and a cursor, shows, attaches and deletes', function () {
    $contact = Contact::factory()->create();
    $other = Contact::factory()->create();
    $project = ClientCase::factory()->create();
    $mine = LegacyDocument::factory()->count(3)->create(['contact_id' => $contact->id]);
    LegacyDocument::factory()->create(['contact_id' => $other->id, 'case_id' => $project->id, 'type' => 'quote']);

    $this->getJson('/api/documents/archive')->assertOk()->assertJsonCount(4, 'data');
    $this->getJson('/api/documents/archive?contact_id='.$contact->public_id)->assertJsonCount(3, 'data');
    $this->getJson('/api/documents/archive?type=quote')->assertJsonCount(1, 'data');
    $this->getJson('/api/documents/archive?case_id='.$project->public_id)->assertJsonCount(1, 'data');
    $this->getJson('/api/documents/archive?contact_id=unknown')->assertNotFound();

    $page = $this->getJson('/api/documents/archive?per_page=2')->assertJsonCount(2, 'data');
    $this->getJson('/api/documents/archive?per_page=2&cursor='.$page->json('meta.next_cursor'))->assertJsonCount(2, 'data');

    $id = $mine->first()->public_id;
    $this->getJson("/api/documents/archive/{$id}")->assertOk()->assertJsonPath('data.id', $id);

    $this->withHeader('Idempotency-Key', 'ld-3')->post("/api/documents/archive/{$id}/file", ['file' => legacyPdf()], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.hasDocument', true);
    $this->withHeader('Idempotency-Key', 'ld-4')->post("/api/documents/archive/{$id}/file", ['file' => legacyPdf('b.pdf', 'b')], ['Accept' => 'application/json'])
        ->assertStatus(409);

    $this->withHeader('Idempotency-Key', 'ld-5')->deleteJson("/api/documents/archive/{$id}")->assertNoContent();
    expect(LegacyDocument::count())->toBe(3)->and(Storage::disk('s3')->allFiles())->toBe([]);
});

it('refuses a token without the scope and a contributor token', function () {
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContacts)->create()))
        ->getJson('/api/documents/archive')->assertForbidden();

    $user = staffMember(StaffRole::Contributor);
    $this->withHeader('Authorization', 'Bearer '.$user->createToken('t', [Capability::ManageContracts->value])->plainTextToken)
        ->getJson('/api/documents/archive')->assertForbidden();
});

it('treats a foreign contact or document as absent', function () {
    $contact = Contact::factory()->create();
    $document = LegacyDocument::factory()->create();
    DB::table('contacts')->update(['tenant_id' => (string) Str::uuid()]);
    DB::table('legacy_documents')->update(['tenant_id' => (string) Str::uuid()]);

    $this->withHeader('Idempotency-Key', 'ld-6')->postJson('/api/documents/archive', legacyJson($contact))->assertNotFound();
    $this->getJson("/api/documents/archive/{$document->public_id}")->assertNotFound();
});

it('refuses the signed upload when expired, tampered or signed for another document', function () {
    $contact = Contact::factory()->create();
    $first = $this->withHeader('Idempotency-Key', 'ld-7')->postJson('/api/documents/archive', legacyJson($contact))->json();
    $second = $this->withHeader('Idempotency-Key', 'ld-8')->postJson('/api/documents/archive', legacyJson($contact, ['number' => 'B']))->json();
    $path = legacyUploadPath($first['upload']['url']);
    $accept = ['Accept' => 'application/json'];

    $this->post($path.'x', ['file' => legacyPdf()], $accept)->assertForbidden();
    $this->post(str_replace($first['data']['id'], $second['data']['id'], $path), ['file' => legacyPdf()], $accept)->assertForbidden();

    $this->travel(16)->minutes();
    $this->post($path, ['file' => legacyPdf()], $accept)->assertForbidden();
    expect(LegacyDocument::whereNotNull('file_path')->count())->toBe(0);
});

it('keeps the signed url usable after a refused file and gone after a delete', function () {
    $contact = Contact::factory()->create();
    $created = $this->withHeader('Idempotency-Key', 'ld-9')->postJson('/api/documents/archive', legacyJson($contact))->json();
    $path = legacyUploadPath($created['upload']['url']);
    $accept = ['Accept' => 'application/json'];

    $this->post($path, ['file' => legacyUpload('<svg onload="x()"/>', 'a.png')], $accept)->assertUnprocessable();
    $this->post($path, ['file' => legacyPdf()], $accept)->assertOk();

    $other = $this->withHeader('Idempotency-Key', 'ld-10')->postJson('/api/documents/archive', legacyJson($contact, ['number' => 'C']))->json();
    $this->withHeader('Idempotency-Key', 'ld-11')->deleteJson('/api/documents/archive/'.$other['data']['id'])->assertNoContent();
    $this->post(legacyUploadPath($other['upload']['url']), ['file' => legacyPdf('c.pdf', 'c')], $accept)->assertNotFound();
});

it('mints a fresh upload link on every call, also under one idempotency key', function () {
    $document = LegacyDocument::factory()->create();

    $first = $this->withHeader('Idempotency-Key', 'same')->postJson("/api/documents/archive/{$document->public_id}/upload-link")->assertOk()->json('upload.url');
    $this->travel(2)->seconds();
    $second = $this->withHeader('Idempotency-Key', 'same')->postJson("/api/documents/archive/{$document->public_id}/upload-link")->assertOk()->json('upload.url');

    expect($second)->not->toBe($first);

    $this->post(legacyUploadPath($second), ['file' => legacyPdf()], ['Accept' => 'application/json'])->assertOk();
    $this->postJson("/api/documents/archive/{$document->public_id}/upload-link")->assertStatus(409);
});

it('answers 422 for an upload the server rejected before it reached php', function () {
    $contact = Contact::factory()->create();
    $tooBig = new UploadedFile('', 'scan.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);

    $this->withHeader('Idempotency-Key', 'ld-ini')->post('/api/documents/archive', [...legacyJson($contact), 'file' => $tooBig], ['Accept' => 'application/json'])
        ->assertStatus(422);
});
