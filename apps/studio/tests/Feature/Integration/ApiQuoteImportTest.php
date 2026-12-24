<?php

use App\Crm\Models\ClientCase;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Quotes\Models\Quote;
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
function quoteJson(ClientCase $project, array $override = []): array
{
    return ['number' => 'A-2019-07', 'case_id' => $project->public_id, 'sent_on' => '2019-06-21', 'status' => 'accepted', 'accepted_on' => '2019-06-28', 'total' => 119_000, 'vat_rate' => 1900, ...$override];
}

it('imports as json, hands back a signed url and takes the file there once without a bearer', function () {
    $project = ClientCase::factory()->create();
    $accept = ['Accept' => 'application/json'];

    $created = $this->withHeader('Idempotency-Key', 'qi-1')->postJson('/api/quotes/import', quoteJson($project))
        ->assertCreated()
        ->assertJsonPath('created', true)
        ->assertJsonPath('data.imported', true)
        ->assertJsonPath('data.status', 'accepted')
        ->assertJsonPath('data.fileName', null);
    $url = $created->json('upload.url');
    $id = $created->json('data.id');

    expect($url)->toStartWith(config('services.api.url').'/api/quotes/'.$id.'/upload')
        ->and(integerIdPaths($created->json()))->toBe([]);

    $path = Str::after($url, config('services.api.url'));
    $this->withHeaders(['Authorization' => ''])->post($path, ['file' => legacyPdf()], $accept)
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $id, 'fileName' => 'rechnung.pdf', 'size' => Quote::sole()->file_size]]);

    $this->post($path, ['file' => legacyPdf('b.pdf', 'b')], $accept)->assertStatus(409);
});

it('repeats safely: same figures return the quote, other figures are a 409 with its id', function () {
    $project = ClientCase::factory()->create();

    $first = $this->withHeader('Idempotency-Key', 'qi-2')->postJson('/api/quotes/import', quoteJson($project))->assertCreated()->json('data.id');
    $this->withHeader('Idempotency-Key', 'qi-3')->postJson('/api/quotes/import', quoteJson($project))
        ->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $first);
    $this->withHeader('Idempotency-Key', 'qi-4')->postJson('/api/quotes/import', quoteJson($project, ['total' => 50_000]))
        ->assertStatus(409)->assertJsonPath('id', $first)->assertJsonPath('message', __('quotes.importNumberExists', ['number' => 'A-2019-07']));

    expect(Quote::count())->toBe(1);
});

it('replays one idempotency key to the same answer', function () {
    $project = ClientCase::factory()->create();

    $one = $this->withHeader('Idempotency-Key', 'qi-5')->postJson('/api/quotes/import', quoteJson($project));
    $two = $this->withHeader('Idempotency-Key', 'qi-5')->postJson('/api/quotes/import', quoteJson($project));

    expect($two->status())->toBe($one->status())->and(Quote::count())->toBe(1);
});

it('imports as multipart with the file and no upload link', function () {
    $project = ClientCase::factory()->create();

    $this->withHeader('Idempotency-Key', 'qi-6')->post('/api/quotes/import', [...quoteJson($project), 'file' => legacyPdf()], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('upload', null)
        ->assertJsonPath('data.fileName', 'rechnung.pdf');
});

it('updates and deletes an import and answers 404 for an own quote', function () {
    $project = ClientCase::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'qi-7')->postJson('/api/quotes/import', quoteJson($project))->json('data.id');

    $this->withHeader('Idempotency-Key', 'qi-8')->putJson("/api/quotes/{$id}/import", quoteJson($project, ['total' => 59_500]))
        ->assertOk()->assertJsonPath('data.imported', true);
    expect(Quote::sole()->gross())->toBe(59_500);

    $own = Quote::factory()->create();
    $accept = ['Accept' => 'application/json'];
    $this->withHeader('Idempotency-Key', 'qi-9')->putJson("/api/quotes/{$own->public_id}/import", quoteJson($project))->assertNotFound();
    $this->withHeader('Idempotency-Key', 'qi-10')->deleteJson("/api/quotes/{$own->public_id}/import")->assertNotFound();
    $this->withHeader('Idempotency-Key', 'qi-11')->post("/api/quotes/{$own->public_id}/file", ['file' => legacyPdf()], $accept)->assertNotFound();
    $this->postJson("/api/quotes/{$own->public_id}/upload-link")->assertNotFound();

    $this->withHeader('Idempotency-Key', 'qi-12')->deleteJson("/api/quotes/{$id}/import")->assertNoContent();
    expect(Quote::count())->toBe(1);
});

it('refuses the signed upload for an own quote, an expired, a tampered and a foreign signature', function () {
    $project = ClientCase::factory()->create();
    $first = $this->withHeader('Idempotency-Key', 'qi-13')->postJson('/api/quotes/import', quoteJson($project))->json();
    $second = $this->withHeader('Idempotency-Key', 'qi-14')->postJson('/api/quotes/import', quoteJson($project, ['number' => 'B']))->json();
    $path = Str::after($first['upload']['url'], config('services.api.url'));
    $accept = ['Accept' => 'application/json'];

    $this->post($path.'x', ['file' => legacyPdf()], $accept)->assertForbidden();
    $this->post(str_replace($first['data']['id'], $second['data']['id'], $path), ['file' => legacyPdf()], $accept)->assertForbidden();

    $own = Quote::factory()->create();
    $this->post(URL::temporarySignedRoute('api.quote-uploads.store', now()->addMinutes(5), ['quote' => $own->public_id], absolute: false), ['file' => legacyPdf()], $accept)->assertNotFound();

    $invoiceSigned = URL::temporarySignedRoute('api.invoice-uploads.store', now()->addMinutes(5), ['invoice' => $first['data']['id']], absolute: false);
    $this->post(str_replace('/invoices/', '/quotes/', $invoiceSigned), ['file' => legacyPdf()], $accept)->assertForbidden();

    $this->post($path, ['file' => legacyUpload('<svg onload="x()"/>', 'a.png')], $accept)->assertUnprocessable();
    $this->post($path, ['file' => legacyPdf()], $accept)->assertOk();

    $this->travel(16)->minutes();
    $this->post(Str::after($second['upload']['url'], config('services.api.url')), ['file' => legacyPdf('c.pdf', 'c')], $accept)->assertForbidden();
});

it('mints a fresh link on every call and refuses one for a quote that has a file', function () {
    $project = ClientCase::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'qi-15')->postJson('/api/quotes/import', quoteJson($project))->json('data.id');

    $first = $this->postJson("/api/quotes/{$id}/upload-link")->assertOk()->json('upload.url');
    $this->travel(2)->seconds();
    $second = $this->postJson("/api/quotes/{$id}/upload-link")->assertOk()->json('upload.url');

    expect($second)->not->toBe($first);

    $this->post(Str::after($second, config('services.api.url')), ['file' => legacyPdf()], ['Accept' => 'application/json'])->assertOk();
    $this->postJson("/api/quotes/{$id}/upload-link")->assertStatus(409);
});

it('attaches a file under the bearer and refuses a second one', function () {
    $project = ClientCase::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'qi-16')->postJson('/api/quotes/import', quoteJson($project))->json('data.id');
    $accept = ['Accept' => 'application/json'];

    $this->withHeader('Idempotency-Key', 'qi-17')->post("/api/quotes/{$id}/file", ['file' => legacyPdf()], $accept)->assertOk()->assertJsonPath('data.fileName', 'rechnung.pdf');
    $this->withHeader('Idempotency-Key', 'qi-18')->post("/api/quotes/{$id}/file", ['file' => legacyPdf('b.pdf', 'b')], $accept)->assertStatus(409);
});

it('refuses a token without the scope and treats a foreign project or quote as absent', function () {
    $project = ClientCase::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'qi-19')->postJson('/api/quotes/import', quoteJson($project))->json('data.id');

    auth()->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContacts)->create()))
        ->withHeader('Idempotency-Key', 'qi-20')->postJson('/api/quotes/import', quoteJson($project, ['number' => 'B']))->assertForbidden();

    auth()->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));
    DB::table('cases')->update(['tenant_id' => (string) Str::uuid()]);
    DB::table('quotes')->update(['tenant_id' => (string) Str::uuid()]);

    $this->withHeader('Idempotency-Key', 'qi-21')->postJson('/api/quotes/import', quoteJson($project, ['number' => 'C']))->assertNotFound();
    $this->withHeader('Idempotency-Key', 'qi-22')->deleteJson("/api/quotes/{$id}/import")->assertNotFound();
});

it('keeps a staff token to the projects it may manage and hides the id of a quote it may not see', function () {
    $project = ClientCase::factory()->create();
    $hidden = ClientCase::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'qi-23')->postJson('/api/quotes/import', quoteJson($hidden))->json('data.id');

    auth()->forgetGuards();
    $admin = staffMember(StaffRole::Admin);
    $this->withHeader('Authorization', 'Bearer '.$admin->createToken('t', [Capability::ManageContracts->value])->plainTextToken);
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'manageContracts' && ($arguments[0] ?? null)?->is($hidden) ? false : null);

    $this->withHeader('Idempotency-Key', 'qi-24')->postJson('/api/quotes/import', quoteJson($hidden, ['number' => 'B']))->assertForbidden();
    $this->withHeader('Idempotency-Key', 'qi-25')->deleteJson("/api/quotes/{$id}/import")->assertForbidden();
    $this->withHeader('Idempotency-Key', 'qi-26')->putJson("/api/quotes/{$id}/import", quoteJson($project))->assertForbidden();

    $this->withHeader('Idempotency-Key', 'qi-27')->postJson('/api/quotes/import', quoteJson($project, ['number' => 'C']))->assertCreated();
});

it('answers 404 on every own-quote route for an import', function (string $method, string $path) {
    $project = ClientCase::factory()->create();
    $id = $this->withHeader('Idempotency-Key', 'qi-30')->postJson('/api/quotes/import', quoteJson($project))->json('data.id');

    auth()->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageQuotes)->create()));
    $this->withHeader('Idempotency-Key', 'qi-31')->json($method, str_replace('{id}', $id, $path), ['lines' => [], 'title' => 'x'])->assertNotFound();
    expect(Quote::sole()->isImported())->toBeTrue();
})->with([
    'patch' => ['PATCH', '/api/quotes/{id}'],
    'send' => ['POST', '/api/quotes/{id}/send'],
    'revise' => ['POST', '/api/quotes/{id}/revise'],
    'accept' => ['POST', '/api/quotes/{id}/accept'],
    'addendum' => ['POST', '/api/quotes/{id}/addendum'],
    'duplicate' => ['POST', '/api/quotes/{id}/duplicate'],
    'delete' => ['DELETE', '/api/quotes/{id}'],
    'mark-sent' => ['POST', '/api/quotes/{id}/mark-sent'],
    'adopt-recipient' => ['POST', '/api/quotes/{id}/adopt-recipient'],
    'save-as-package' => ['POST', '/api/quotes/{id}/save-as-package'],
]);
