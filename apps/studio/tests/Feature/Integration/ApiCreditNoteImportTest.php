<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
function gsInvoice(array $override = [], ?ClientCase $project = null): Invoice
{
    return app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 238_000, 'vat_rate' => 1900, 'paid_on' => '2019-07-02', ...$override],
        Contact::factory()->create(),
        $project,
        null,
    );
}

/** @param  array<string, mixed>  $override */
function gsJson(array $override = []): array
{
    return ['number' => 'GS-2019-007', 'issued_on' => '2019-08-02', 'amount' => 23_800, 'reason' => 'Album entfällt', ...$override];
}

it('imports as json, hands back a signed url and takes the file there once without a bearer', function () {
    $invoice = gsInvoice();
    $accept = ['Accept' => 'application/json'];

    $created = $this->withHeader('Idempotency-Key', 'gs-1')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())
        ->assertCreated()
        ->assertJsonPath('created', true)
        ->assertJsonPath('data.imported', true)
        ->assertJsonPath('data.hasDocument', false)
        ->assertJsonPath('data.fileName', null)
        ->assertJsonPath('data.invoiceId', $invoice->public_id)
        ->assertJsonPath('data.reason', 'Album entfällt');
    $id = $created->json('data.id');
    $url = $created->json('upload.url');

    expect($url)->toStartWith(config('services.api.url').'/api/credit-notes/'.$id.'/upload')
        ->and(integerIdPaths($created->json()))->toBe([]);

    $path = Str::after($url, config('services.api.url'));
    $this->withHeaders(['Authorization' => ''])->post($path, ['file' => legacyPdf()], $accept)
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $id, 'fileName' => 'rechnung.pdf', 'size' => CreditNote::sole()->file_size]]);
    $this->post($path, ['file' => legacyPdf('b.pdf', 'b')], $accept)->assertStatus(409);

    $this->getJson('/api/credit-notes')->assertOk()->assertJsonPath('data.0.hasDocument', true)->assertJsonPath('data.0.imported', true);
});

it('imports as multipart with the file and no upload link', function () {
    $invoice = gsInvoice();

    $this->withHeader('Idempotency-Key', 'gs-2')->post("/api/invoices/{$invoice->public_id}/credit-notes/import", [...gsJson(), 'file' => legacyPdf()], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('upload', null)
        ->assertJsonPath('data.fileName', 'rechnung.pdf');
});

it('repeats safely: same figures return the credit note, other figures are a 409 with its id', function () {
    $invoice = gsInvoice();

    $first = $this->withHeader('Idempotency-Key', 'gs-3')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())->assertCreated()->json('data.id');
    $this->withHeader('Idempotency-Key', 'gs-4')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())
        ->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $first);
    $this->withHeader('Idempotency-Key', 'gs-5')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson(['amount' => 100]))
        ->assertStatus(409)->assertJsonPath('id', $first)->assertJsonPath('message', __('payments.importCreditNoteNumberExists', ['number' => 'GS-2019-007']));

    expect(CreditNote::count())->toBe(1);
});

it('updates and deletes an import and answers 404 for an own invoice and an own credit note', function () {
    $invoice = gsInvoice();
    $id = $this->withHeader('Idempotency-Key', 'gs-6')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())->json('data.id');

    $this->withHeader('Idempotency-Key', 'gs-7')->putJson("/api/credit-notes/{$id}/import", gsJson(['amount' => 5_000, 'reason' => null]))
        ->assertOk()->assertJsonPath('data.amount', 5_000)->assertJsonPath('data.reason', '');

    $this->withHeader('Idempotency-Key', 'gs-8')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson(['number' => 'B', 'amount' => 999_999]))->assertUnprocessable();

    $own = Invoice::forceCreate(['number' => 'R-1', 'issued_at' => now()]);
    $this->withHeader('Idempotency-Key', 'gs-9')->postJson("/api/invoices/{$own->public_id}/credit-notes/import", gsJson(['number' => 'C']))->assertNotFound();

    $ownNote = app(IssueCreditNote::class)($invoice, 1_000, 'Nachlass');
    $this->withHeader('Idempotency-Key', 'gs-10')->putJson("/api/credit-notes/{$ownNote->public_id}/import", gsJson())->assertNotFound();
    $this->withHeader('Idempotency-Key', 'gs-11')->deleteJson("/api/credit-notes/{$ownNote->public_id}/import")->assertNotFound();
    $this->withHeader('Idempotency-Key', 'gs-12')->post("/api/credit-notes/{$ownNote->public_id}/file", ['file' => legacyPdf()], ['Accept' => 'application/json'])->assertNotFound();
    $this->postJson("/api/credit-notes/{$ownNote->public_id}/upload-link")->assertNotFound();

    $this->withHeader('Idempotency-Key', 'gs-13')->deleteJson("/api/credit-notes/{$id}/import")->assertNoContent();
    expect(CreditNote::count())->toBe(1);
});

it('refuses the signed upload for an own credit note, an expired, a tampered and an invoice signature', function () {
    $invoice = gsInvoice();
    $first = $this->withHeader('Idempotency-Key', 'gs-14')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())->json();
    $second = $this->withHeader('Idempotency-Key', 'gs-15')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson(['number' => 'B', 'amount' => 1_000]))->json();
    $path = Str::after($first['upload']['url'], config('services.api.url'));
    $accept = ['Accept' => 'application/json'];

    $this->post($path.'x', ['file' => legacyPdf()], $accept)->assertForbidden();
    $this->post(str_replace($first['data']['id'], $second['data']['id'], $path), ['file' => legacyPdf()], $accept)->assertForbidden();

    $invoiceSignature = URL::temporarySignedRoute('api.invoice-uploads.store', now()->addMinutes(5), ['invoice' => $invoice->public_id], absolute: false);
    $this->post(str_replace("/invoices/{$invoice->public_id}/", "/credit-notes/{$first['data']['id']}/", $invoiceSignature), ['file' => legacyPdf()], $accept)->assertForbidden();
    $creditSignature = URL::temporarySignedRoute('api.credit-note-uploads.store', now()->addMinutes(5), ['creditNote' => $first['data']['id']], absolute: false);
    $this->post(str_replace("/credit-notes/{$first['data']['id']}/", "/invoices/{$invoice->public_id}/", $creditSignature), ['file' => legacyPdf()], $accept)->assertForbidden();

    $ownNote = app(IssueCreditNote::class)($invoice, 1_000, 'Nachlass');
    $this->post(URL::temporarySignedRoute('api.credit-note-uploads.store', now()->addMinutes(5), ['creditNote' => $ownNote->public_id], absolute: false), ['file' => legacyPdf()], $accept)->assertNotFound();

    $this->post($path, ['file' => legacyUpload('<svg onload="x()"/>', 'a.png')], $accept)->assertUnprocessable();
    $this->post($path, ['file' => legacyPdf()], $accept)->assertOk();

    $this->travel(16)->minutes();
    $this->post(Str::after($second['upload']['url'], config('services.api.url')), ['file' => legacyPdf('c.pdf', 'c')], $accept)->assertForbidden();
});

it('mints a fresh link, refuses one for a credit note with a file and attaches a file under the bearer once', function () {
    $invoice = gsInvoice();
    $id = $this->withHeader('Idempotency-Key', 'gs-16')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())->json('data.id');
    $accept = ['Accept' => 'application/json'];

    $first = $this->postJson("/api/credit-notes/{$id}/upload-link")->assertOk()->json('upload.url');
    $this->travel(2)->seconds();
    expect($this->postJson("/api/credit-notes/{$id}/upload-link")->json('upload.url'))->not->toBe($first);

    $this->withHeader('Idempotency-Key', 'gs-17')->post("/api/credit-notes/{$id}/file", ['file' => legacyPdf()], $accept)->assertOk()->assertJsonPath('data.hasDocument', true);
    $this->withHeader('Idempotency-Key', 'gs-18')->post("/api/credit-notes/{$id}/file", ['file' => legacyPdf('b.pdf', 'b')], $accept)->assertStatus(409);
    $this->postJson("/api/credit-notes/{$id}/upload-link")->assertStatus(409);
});

it('refuses a token without the scope', function () {
    $invoice = gsInvoice();

    auth()->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContacts)->create()))
        ->withHeader('Idempotency-Key', 'gs-19')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())->assertForbidden();
});

it('keeps a staff token to the projects it can view on every bound credit note route', function () {
    $hidden = ClientCase::factory()->create();
    $invoice = gsInvoice([], $hidden);
    $id = $this->withHeader('Idempotency-Key', 'gs-20')->postJson("/api/invoices/{$invoice->public_id}/credit-notes/import", gsJson())->assertCreated()->json('data.id');

    auth()->forgetGuards();
    $admin = staffMember(StaffRole::Admin);
    $this->withHeader('Authorization', 'Bearer '.$admin->createToken('t', [Capability::ManageContracts->value])->plainTextToken);
    // Only the token middleware asks for view; the controller asks for managePaymentPlan, which stays allowed here.
    Gate::before(fn ($user, $ability, $arguments) => match (true) {
        $ability === 'managePaymentPlan' => true,
        $ability === 'view' && ($arguments[0] ?? null)?->is($hidden) => false,
        default => null,
    });

    $this->withHeader('Idempotency-Key', 'gs-22')->putJson("/api/credit-notes/{$id}/import", gsJson())->assertForbidden();
    $this->withHeader('Idempotency-Key', 'gs-23')->deleteJson("/api/credit-notes/{$id}/import")->assertForbidden();
    $this->withHeader('Idempotency-Key', 'gs-24')->post("/api/credit-notes/{$id}/file", ['file' => legacyPdf()], ['Accept' => 'application/json'])->assertForbidden();
    $this->postJson("/api/credit-notes/{$id}/upload-link")->assertForbidden();
    expect(CreditNote::count())->toBe(1);
});

it('withholds the id of a clashing credit note whose invoice the caller may not manage', function () {
    $hidden = ClientCase::factory()->create();
    $this->withHeader('Idempotency-Key', 'gs-30')->postJson('/api/invoices/'.gsInvoice([], $hidden)->public_id.'/credit-notes/import', gsJson())->assertCreated();
    $visible = gsInvoice(['number' => '2019-0200']);

    auth()->forgetGuards();
    $admin = staffMember(StaffRole::Admin);
    $this->withHeader('Authorization', 'Bearer '.$admin->createToken('t', [Capability::ManageContracts->value])->plainTextToken);
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'managePaymentPlan' && ($arguments[0] ?? null)?->is($hidden) ? false : null);

    $response = $this->withHeader('Idempotency-Key', 'gs-31')->postJson("/api/invoices/{$visible->public_id}/credit-notes/import", gsJson(['amount' => 100]))
        ->assertStatus(409)
        ->assertJsonPath('message', __('payments.importCreditNoteNumberExists', ['number' => 'GS-2019-007']));
    expect($response->json())->not->toHaveKey('id');
});
