<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\FormTemplate;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\TimelineEntry;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Engagement\Actions\StartThread;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Actions\ReviseQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\AuditLogger;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

it('exposes the signed-in user as a public id without integer ids or mfa secret', function () {
    $user = User::factory()->withMfa()->create();

    $props = $this->actingAs($user, 'staff')->get('/')->assertOk()->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([])
        ->and($props['auth']['user']['id'])->toBe($user->public_id)
        ->and($props['auth']['user'])->not->toHaveKey('mfa_secret');
});

it('never puts an integer identifier into a populated project page', function (string $suffix) {
    $user = User::factory()->withMfa()->create();
    $project = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($project, 'case')->primary()->create();
    CrewAssignment::factory()->for($shoot)->create();
    TimelineEntry::factory()->for($shoot)->create();
    InternalNote::factory()->for($project, 'case')->create();
    markBooked($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 200]);
    PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 200, 'sort_order' => 0]);

    $props = $this->actingAs($user, 'staff')
        ->get("/auftraege/{$project->public_id}{$suffix}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([]);
})->with(['', '/shootings']);

it('never puts an integer identifier into a project\'s quotes page once revised', function () {
    $user = User::factory()->withMfa()->create();
    $project = ClientCase::factory()->create();
    $predecessor = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'number' => 'AN-2026-1']);
    QuoteItem::factory()->for($predecessor)->create();
    app(ReviseQuote::class)($predecessor);

    $props = $this->actingAs($user, 'staff')
        ->get("/auftraege/{$project->public_id}/angebote")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([]);
});

it('detects an integer id when one is present', function () {
    expect(integerIdPaths(['data' => ['id' => 7, 'name' => 'x']]))->toBe(['$.data.id']);
    expect(integerIdPaths(['data' => ['id' => 'abc', 'name' => 'x']]))->toBe([]);
    expect(integerIdPaths(['caseId' => 1, 'case_id' => 2, 'tagIds' => 3, 'counts' => ['l5knf8w4r6lbnlluj6zzeqid' => 4]]))->toBe(['$.caseId', '$.case_id', '$.tagIds']);

    $leakingId = (new Cursor(['id' => 42]))->encode();
    $leakingQualified = (new Cursor(['leads.id' => 42]))->encode();
    $publicCursor = (new Cursor(['public_id' => 'l5knf8w4r6lbnlluj6zzeqid']))->encode();

    expect(integerIdPaths([
        'meta' => [
            'next_cursor' => $leakingId,
            'prev_cursor' => $leakingQualified,
            'next_page_url' => "http://localhost/api/contacts?cursor={$leakingId}",
        ],
        'nextCursor' => $leakingId,
    ]))->toBe([
        '$.meta.next_cursor.id',
        '$.meta.prev_cursor.leads.id',
        '$.meta.next_page_url.cursor.id',
        '$.nextCursor.id',
    ]);

    expect(integerIdPaths([
        'meta' => [
            'next_cursor' => $publicCursor,
            'next_page_url' => "http://localhost/api/contacts?cursor={$publicCursor}",
        ],
        'nextCursor' => $publicCursor,
    ]))->toBe([]);
});

it('never leaks internal ids in cursor-paginated api endpoints', function () {
    useSurface(Surface::API);

    $token = ApiToken::factory()->withScopes(...Capability::cases())->create();
    $headers = ['Authorization' => 'Bearer '.bearerToken($token)];

    Contact::factory()->count(2)->create();
    $cases = ClientCase::factory()->booked()->count(2)->create();
    foreach ($cases as $case) {
        Lead::factory()->for($case, 'case')->create();
        Shoot::factory()->for($case, 'case')->create();
        $invoice = Invoice::query()->create(['number' => 'RE-'.$case->public_id, 'case_id' => $case->id, 'issued_at' => now()]);
        CreditNote::query()->create(['invoice_id' => $invoice->id, 'number' => 'GS-'.$case->public_id, 'issued_at' => now(), 'amount' => 100, 'reason' => 'Korrektur']);
        InvoiceDraft::query()->create(['case_id' => $case->id, 'payload' => []]);
        LegacyDocument::factory()->for($case, 'case')->create(['type' => LegacyDocumentType::Other]);
    }
    FormTemplate::factory()->count(2)->create();

    foreach (['/api/contacts', '/api/projects', '/api/leads', '/api/shoots', '/api/invoices', '/api/invoice-drafts', '/api/credit-notes', '/api/documents', '/api/form-templates'] as $endpoint) {
        $first = $this->withHeaders($headers)->getJson("{$endpoint}?per_page=1")->assertOk()->json();
        expect($first['meta']['next_cursor'])->not->toBeNull()
            ->and(integerIdPaths($first))->toBe([]);

        $second = $this->withHeaders($headers)->getJson("{$endpoint}?per_page=1&cursor=".urlencode($first['meta']['next_cursor']))->assertOk()->json();
        expect($second['meta']['prev_cursor'])->not->toBeNull()
            ->and(integerIdPaths($second))->toBe([])
            ->and($second['data'][0]['id'])->not->toBe($first['data'][0]['id']);
    }

    Gallery::factory()->count(26)->create();
    $firstGalleries = $this->withHeaders($headers)->getJson('/api/galleries')->assertOk()->json();
    expect($firstGalleries['meta']['next_cursor'])->not->toBeNull()
        ->and(integerIdPaths($firstGalleries))->toBe([]);

    $secondGalleries = $this->withHeaders($headers)->getJson('/api/galleries?cursor='.urlencode($firstGalleries['meta']['next_cursor']))->assertOk()->json();
    expect(integerIdPaths($secondGalleries))->toBe([])
        ->and($secondGalleries['data'])->toHaveCount(1);
});

it('never leaks internal ids in the admin audit log cursor', function () {
    $owner = staffMember(StaffRole::Admin);

    AuditLog::query()->delete();
    for ($i = 0; $i < 52; $i++) {
        AuditLogger::record('quote.sent', $owner);
    }

    $first = $this->actingAs($owner, 'staff')
        ->get('/einstellungen/protokoll')
        ->assertOk()
        ->viewData('page')['props'];

    expect($first['nextCursor'])->not->toBeNull()
        ->and(integerIdPaths($first))->toBe([]);

    $second = $this->actingAs($owner, 'staff')
        ->get('/einstellungen/protokoll?cursor='.urlencode($first['nextCursor']))
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($second))->toBe([])
        ->and($second['entries'])->toHaveCount(2);
});

it('never puts an integer identifier into portal project, messages, or accepted quote screens', function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update([
        'portal_messaging_mode' => 'any',
        'portal_accept_quotes_enabled' => true,
    ]);

    $contact = Contact::factory()->create();
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    Shoot::factory()->for($project, 'case')->primary()->create();
    app(StartThread::class)($project, $contact, 'Thema', 'Nachricht.');

    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'number' => 'AN-2026-1',
        'sent_at' => now(),
    ]);
    QuoteItem::factory()->for($quote)->create();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertRedirect();

    foreach (["/projekte/{$project->public_id}", '/nachrichten', "/projekte/{$project->public_id}/angebot"] as $path) {
        $props = $this->actingAs($contact, 'portal')->get($path)->assertOk()->viewData('page')['props'];
        expect(integerIdPaths($props))->toBe([]);
    }
});
