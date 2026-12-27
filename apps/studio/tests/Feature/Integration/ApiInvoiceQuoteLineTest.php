<?php

use App\Enums\Capability;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Http\Controllers\InvoiceController;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

// AURIC-409: eine abgewählte oder schon berechnete Angebotsposition über die API.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);

    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);
    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'hourly_rate' => 20_000,
        'min_hours' => 4,
        'max_hours' => 10,
        'hours' => 4,
        'items' => [
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 5_000],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 40_000, 'selectable' => true],
            ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 25_000, 'selectable' => true, 'selected' => true],
        ],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    $album = $quote->items()->where('title', 'Album')->value('public_id');
    $quote = app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1', hours: 6, selectedItemIds: [$album])->fresh('items');

    $anfahrt = $quote->items->firstWhere('title', 'Anfahrt');
    app(IssueInvoice::class)->positions($project->primaryContact(), $project, InvoiceController::positions(['case_id' => $project->public_id, 'items' => [
        ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 5_000, 'quote_item_id' => $anfahrt->public_id],
    ]], strict: true), '2026-12-01');

    $this->lines = ['abgewählt' => $quote->items->firstWhere('title', 'Fotobuch'), 'schon berechnet' => $anfahrt];
    $this->body = fn (string $case) => [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => [['title' => $this->lines[$case]->title, 'quantity' => 1, 'unit_price' => (int) $this->lines[$case]->unit_price, 'quote_item_id' => $this->lines[$case]->public_id]],
    ];

    useSurface(Surface::API);
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));
});

dataset('auric409 refused lines', ['abgewählt', 'schon berechnet']);

it('refuses the line when a draft is created', function (string $case) {
    $this->withHeader('Idempotency-Key', "draft-{$case}")
        ->postJson('/api/invoice-drafts', ($this->body)($case))
        ->assertStatus(422);

    expect(InvoiceDraft::count())->toBe(0);
})->with('auric409 refused lines');

it('refuses the line when a draft is changed', function (string $case) {
    $draft = InvoiceDraft::create(['payload' => ['items' => [['title' => 'Vorher']]]]);

    $this->withHeader('Idempotency-Key', "update-{$case}")
        ->putJson("/api/invoice-drafts/{$draft->public_id}", ($this->body)($case))
        ->assertStatus(422);

    expect($draft->fresh()->payload)->toBe(['items' => [['title' => 'Vorher']]]);
})->with('auric409 refused lines');

it('refuses the line when an invoice is issued', function (string $case) {
    $this->withHeader('Idempotency-Key', "issue-{$case}")
        ->postJson('/api/invoices', ($this->body)($case))
        ->assertStatus(422);

    expect(Invoice::count())->toBe(1);
})->with('auric409 refused lines');

it('refuses the line when a stored draft is issued', function (string $case) {
    $draft = InvoiceDraft::create(['payload' => ($this->body)($case)]);

    $this->withHeader('Idempotency-Key', "issue-draft-{$case}")
        ->postJson("/api/invoice-drafts/{$draft->public_id}/issue")
        ->assertStatus(422);

    expect(Invoice::count())->toBe(1)
        ->and($draft->fresh())->not->toBeNull();
})->with('auric409 refused lines');
