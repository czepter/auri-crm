<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps the share token off the portal quote page', function () {
    useSurface(Surface::PORTAL);
    $contact = Contact::factory()->create();
    $case = ClientCase::factory()->create(['portal_visible' => true]);
    $case->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
    $this->actingAs($contact, 'portal')->withSession(['portal_session_started_at' => now()->timestamp]);

    $html = $this->get("/projekte/{$case->public_id}/angebot")->assertOk()->getContent();
    $json = $this->withHeader('X-Inertia', 'true')->get("/projekte/{$case->public_id}/angebot")->assertOk()->getContent();

    expect($quote->share_token)->not->toBeEmpty()
        ->and($html)->toContain('data-page')->not->toContain($quote->share_token)
        ->and($json)->toContain('"quote"')->not->toContain($quote->share_token);
});

it('still hands the studio the share link to copy', function () {
    $quote = Quote::factory()->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);

    expect(QuoteData::fromModel($quote->fresh())->portalUrl)->toBe(config('portal.url')."/angebot/{$quote->share_token}/teilen");
});
