<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Payments\Enums\CancellationKind;
use App\Payments\Models\Invoice;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    Storage::fake('documents');
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));
});

/** @param  array<string, mixed>  $override */
function importJson(Contact $contact, array $override = []): array
{
    return ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'contact_id' => $contact->public_id, 'total' => 119_000, 'vat_rate' => 1900, ...$override];
}

it('imports as json, hands back a signed url and takes the file there once without a bearer', function () {
    $contact = Contact::factory()->create();
    $accept = ['Accept' => 'application/json'];

    $created = $this->withHeader('Idempotency-Key', 'ii-1')->postJson('/api/invoices/import', importJson($contact, ['paid_on' => '2019-07-02']))
        ->assertCreated()
        ->assertJsonPath('created', true)
        ->assertJsonPath('data.row.imported', true)
        ->assertJsonPath('data.row.status', 'paid')
        ->assertJsonPath('data.row.hasDocument', false)
        ->assertJsonPath('data.gross', 119_000)
        ->assertJsonPath('data.taxLines.0.vat', 19_000);
    $url = $created->json('upload.url');
    $id = $created->json('data.row.id');

    expect($url)->toStartWith(config('services.api.url').'/api/invoices/'.$id.'/upload')
        ->and(integerIdPaths($created->json()))->toBe([]);

    $path = Str::after($url, config('services.api.url'));
    $this->withHeaders(['Authorization' => ''])->post($path, ['file' => legacyPdf()], $accept)
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $id, 'fileName' => 'rechnung.pdf', 'size' => Invoice::sole()->file_size]]);

    $this->post($path, ['file' => legacyPdf('b.pdf', 'b')], $accept)->assertStatus(409);

    $this->getJson("/api/invoices/{$id}")->assertOk()->assertJsonPath('data.row.hasDocument', true)->assertJsonPath('data.row.fileName', 'rechnung.pdf');
});

it('repeats safely: same figures return the invoice, other figures are a 409 with its id', function () {
    $contact = Contact::factory()->create();

    $first = $this->withHeader('Idempotency-Key', 'ii-2')->postJson('/api/invoices/import', importJson($contact))->assertCreated()->json('data.row.id');
    $this->withHeader('Idempotency-Key', 'ii-3')->postJson('/api/invoices/import', importJson($contact))
        ->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.row.id', $first);
    $this->withHeader('Idempotency-Key', 'ii-4')->postJson('/api/invoices/import', importJson($contact, ['total' => 50_000]))
        ->assertStatus(409)->assertJsonPath('id', $first)->assertJsonPath('message', __('payments.importNumberExists', ['number' => '2019-0114']));

    expect(Invoice::count())->toBe(1);
});

it('replays one idempotency key to the same answer', function () {
    $contact = Contact::factory()->create();

    $one = $this->withHeader('Idempotency-Key', 'ii-5')->postJson('/api/invoices/import', importJson($contact));
    $two = $this->withHeader('Idempotency-Key', 'ii-5')->postJson('/api/invoices/import', importJson($contact));

    expect($two->status())->toBe($one->status())->and(Invoice::count())->toBe(1);
});

it('imports as multipart with the file and no upload link', function () {
    $contact = Contact::factory()->create();

    $this->withHeader('Idempotency-Key', 'ii-6')->post('/api/invoices/import', [...importJson($contact), 'file' => legacyPdf()], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('upload', null)
        ->assertJsonPath('data.row.fileName', 'rechnung.pdf');
});

it('updates and deletes an import and answers 404 for an own invoice', function () {
    $contact = Contact::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'ii-7')->postJson('/api/invoices/import', importJson($contact))->json('data.row.id');

    $this->withHeader('Idempotency-Key', 'ii-8')->putJson("/api/invoices/{$id}/import", importJson($contact, ['total' => 59_500, 'paid_on' => '2019-07-02']))
        ->assertOk()->assertJsonPath('data.gross', 59_500)->assertJsonPath('data.row.status', 'paid');

    $own = Invoice::forceCreate(['number' => 'R-1', 'issued_at' => now()]);
    $this->withHeader('Idempotency-Key', 'ii-9')->putJson("/api/invoices/{$own->public_id}/import", importJson($contact))->assertNotFound();
    $this->withHeader('Idempotency-Key', 'ii-10')->deleteJson("/api/invoices/{$own->public_id}/import")->assertNotFound();
    $this->withHeader('Idempotency-Key', 'ii-11')->post("/api/invoices/{$own->public_id}/file", ['file' => legacyPdf()], ['Accept' => 'application/json'])->assertNotFound();
    $this->postJson("/api/invoices/{$own->public_id}/upload-link")->assertNotFound();

    $this->withHeader('Idempotency-Key', 'ii-12')->deleteJson("/api/invoices/{$id}/import")->assertNoContent();
    expect(Invoice::count())->toBe(1);
});

it('refuses the signed upload for an own invoice, an expired, a tampered and a foreign signature', function () {
    $contact = Contact::factory()->create();
    $first = $this->withHeader('Idempotency-Key', 'ii-13')->postJson('/api/invoices/import', importJson($contact))->json();
    $second = $this->withHeader('Idempotency-Key', 'ii-14')->postJson('/api/invoices/import', importJson($contact, ['number' => 'B']))->json();
    $path = Str::after($first['upload']['url'], config('services.api.url'));
    $accept = ['Accept' => 'application/json'];

    $this->post($path.'x', ['file' => legacyPdf()], $accept)->assertForbidden();
    $this->post(str_replace($first['data']['row']['id'], $second['data']['row']['id'], $path), ['file' => legacyPdf()], $accept)->assertForbidden();

    $own = Invoice::forceCreate(['number' => 'R-1', 'issued_at' => now()]);
    $this->post(Str::after(URL::temporarySignedRoute('api.invoice-uploads.store', now()->addMinutes(5), ['invoice' => $own->public_id], absolute: false), ''), ['file' => legacyPdf()], $accept)->assertNotFound();

    $this->post($path, ['file' => legacyUpload('<svg onload="x()"/>', 'a.png')], $accept)->assertUnprocessable();
    $this->post($path, ['file' => legacyPdf()], $accept)->assertOk();

    $this->travel(16)->minutes();
    $this->post(Str::after($second['upload']['url'], config('services.api.url')), ['file' => legacyPdf('c.pdf', 'c')], $accept)->assertForbidden();
});

it('mints a fresh link on every call and refuses one for an invoice that has a file', function () {
    $contact = Contact::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'ii-15')->postJson('/api/invoices/import', importJson($contact))->json('data.row.id');

    $first = $this->withHeader('Idempotency-Key', 'same')->postJson("/api/invoices/{$id}/upload-link")->assertOk()->json('upload.url');
    $this->travel(2)->seconds();
    $second = $this->withHeader('Idempotency-Key', 'same')->postJson("/api/invoices/{$id}/upload-link")->assertOk()->json('upload.url');

    expect($second)->not->toBe($first);

    $this->post(Str::after($second, config('services.api.url')), ['file' => legacyPdf()], ['Accept' => 'application/json'])->assertOk();
    $this->postJson("/api/invoices/{$id}/upload-link")->assertStatus(409);
});

it('attaches a file under the bearer and refuses a second one', function () {
    $contact = Contact::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'ii-16')->postJson('/api/invoices/import', importJson($contact))->json('data.row.id');
    $accept = ['Accept' => 'application/json'];

    $this->withHeader('Idempotency-Key', 'ii-17')->post("/api/invoices/{$id}/file", ['file' => legacyPdf()], $accept)->assertOk()->assertJsonPath('data.row.hasDocument', true);
    $this->withHeader('Idempotency-Key', 'ii-18')->post("/api/invoices/{$id}/file", ['file' => legacyPdf('b.pdf', 'b')], $accept)->assertStatus(409);
});

it('refuses a token without the scope and treats a foreign contact or invoice as absent', function () {
    $contact = Contact::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'ii-19')->postJson('/api/invoices/import', importJson($contact))->json('data.row.id');

    auth()->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContacts)->create()))
        ->withHeader('Idempotency-Key', 'ii-20')->postJson('/api/invoices/import', importJson($contact, ['number' => 'B']))->assertForbidden();

    auth()->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));
    DB::table('contacts')->update(['tenant_id' => (string) Str::uuid()]);
    DB::table('invoices')->update(['tenant_id' => (string) Str::uuid()]);

    $this->withHeader('Idempotency-Key', 'ii-21')->postJson('/api/invoices/import', importJson($contact, ['number' => 'C']))->assertNotFound();
    $this->withHeader('Idempotency-Key', 'ii-22')->deleteJson("/api/invoices/{$id}/import")->assertNotFound();
});

it('keeps a staff token to the projects it may manage and hides the id of an invoice it may not see', function () {
    $contact = Contact::factory()->create();
    $project = ClientCase::factory()->create();
    $hidden = ClientCase::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'ii-23')->postJson('/api/invoices/import', importJson($contact, ['case_id' => $hidden->public_id]))->json('data.row.id');

    auth()->forgetGuards();
    $admin = staffMember(StaffRole::Admin);
    $this->withHeader('Authorization', 'Bearer '.$admin->createToken('t', [Capability::ManageContracts->value])->plainTextToken);
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'managePaymentPlan' && ($arguments[0] ?? null)?->is($hidden) ? false : null);

    $this->withHeader('Idempotency-Key', 'ii-24')->postJson('/api/invoices/import', importJson($contact, ['number' => 'B', 'case_id' => $hidden->public_id]))->assertForbidden();
    $this->withHeader('Idempotency-Key', 'ii-25')->deleteJson("/api/invoices/{$id}/import")->assertForbidden();
    $this->withHeader('Idempotency-Key', 'ii-26')->putJson("/api/invoices/{$id}/import", importJson($contact, ['case_id' => $project->public_id]))->assertForbidden();

    $conflict = $this->withHeader('Idempotency-Key', 'ii-27')->postJson('/api/invoices/import', importJson($contact, ['total' => 50_000]))->assertStatus(409);
    expect($conflict->json())->not->toHaveKey('id');
    $this->withHeader('Idempotency-Key', 'ii-28')->postJson('/api/invoices/import', importJson($contact))->assertStatus(409)->assertJsonMissingPath('id');
});

it('marks the rate of an import paid and refuses to invoice it', function () {
    $contact = Contact::factory()->create();
    $this->withHeader('Idempotency-Key', 'ii-30')->postJson('/api/invoices/import', importJson($contact, ['due_on' => '2019-07-05']))->assertCreated();
    $rate = Invoice::sole()->installments()->sole();

    $this->withHeader('Idempotency-Key', 'ii-31')->postJson("/api/payment-installments/{$rate->public_id}/paid", ['paid_on' => '2019-07-02', 'method' => 'transfer'])
        ->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.paidAmount', 119_000);

    $this->withHeader('Idempotency-Key', 'ii-32')->postJson("/api/payment-installments/{$rate->public_id}/invoice")->assertUnprocessable();
});

it('keeps a cancellation unless the body names cancelled_on', function () {
    $contact = Contact::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'ii-40')->postJson('/api/invoices/import', importJson($contact, ['cancelled_on' => '2019-08-01']))->json('data.row.id');
    Invoice::sole()->forceFill(['cancellation_kind' => CancellationKind::Correction, 'cancellation_reason' => 'Doppelt'])->save();

    $this->withHeader('Idempotency-Key', 'ii-41')->putJson("/api/invoices/{$id}/import", importJson($contact, ['due_on' => '2019-07-05']))
        ->assertOk()->assertJsonPath('data.row.status', 'cancelled');
    $invoice = Invoice::sole();
    expect($invoice->cancelled_at->format('Y-m-d'))->toBe('2019-08-01')
        ->and($invoice->cancellation_kind)->toBe(CancellationKind::Correction)
        ->and($invoice->cancellation_reason)->toBe('Doppelt');

    $this->withHeader('Idempotency-Key', 'ii-42')->putJson("/api/invoices/{$id}/import", importJson($contact, ['cancelled_on' => null]))
        ->assertOk()->assertJsonPath('data.row.status', 'overdue');
    expect(Invoice::sole()->cancelled_at)->toBeNull();
});
