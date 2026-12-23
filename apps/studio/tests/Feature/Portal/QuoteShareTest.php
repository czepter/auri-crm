<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
});

function sharedSentQuote(array $attributes = []): Quote
{
    $project = ClientCase::factory()->create(['portal_visible' => false]);
    $contact = Contact::factory()->create();

    return Quote::factory()->for($project, 'case')->create(array_merge([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'valid_until' => now()->addDays(14),
        'recipient_contact_id' => $contact->id,
    ], $attributes));
}

it('shows a quote through its share link with no session and portal_visible off', function () {
    $quote = sharedSentQuote();

    $props = $this->get("/angebot/{$quote->share_token}/teilen")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['quote']['id'])->toBe($quote->public_id);
});

it('404s the share link for an unknown token', function () {
    sharedSentQuote();

    $this->get('/angebot/does-not-exist/teilen')->assertNotFound();
});

it('accepts a quote through its share link, crediting the recipient contact', function () {
    $quote = sharedSentQuote();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    $quote->refresh();

    expect($quote->status)->toBe(QuoteStatus::Accepted)
        ->and($quote->accepted_by_contact_id)->toBe($quote->recipientContact->id);

    expect(AuditLog::where('event', 'quote.accepted')->where('subject', $quote->public_id)->exists())->toBeTrue();
});

it('404s an accept attempt for a quote with no recipient contact set', function () {
    $quote = sharedSentQuote(['recipient_contact_id' => null]);

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertNotFound();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
});

it('404s an accept attempt while the studio has accept_quotes switched off', function () {
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => false]);
    $quote = sharedSentQuote();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertNotFound();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
});

it('offers the accept button exactly when the share link accepts', function (bool $studio, ?bool $contact, bool $recipient, bool $expected) {
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => $studio]);
    $quote = sharedSentQuote(['recipient_contact_id' => $recipient
        ? Contact::factory()->create(['portal_overrides' => $contact === null ? [] : ['accept_quotes' => $contact]])->id
        : null]);

    $canAccept = $this->get("/angebot/{$quote->share_token}/teilen")->viewData('page')['props']['canAccept'];
    $status = $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->status();

    expect($canAccept)->toBe($expected)
        ->and($status)->toBe($expected ? 302 : 404)
        ->and($quote->fresh()->status)->toBe($expected ? QuoteStatus::Accepted : QuoteStatus::Sent);
})->with([
    'studio on, contact on' => [true, true, true, true],
    'studio on, contact off' => [true, false, true, false],
    'studio on, contact inherits' => [true, null, true, true],
    'studio off, contact on' => [false, true, true, true],
    'studio off, contact off' => [false, false, true, false],
    'studio off, contact inherits' => [false, null, true, false],
    'studio on, no recipient' => [true, null, false, false],
    'studio off, no recipient' => [false, null, false, false],
]);
