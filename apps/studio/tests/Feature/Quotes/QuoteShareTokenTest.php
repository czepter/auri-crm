<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Models\User;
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

it('ends the old share addresses once a contact is removed in the studio', function () {
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $planner = Contact::factory()->create();
    $case->attachContact($planner, 'Planung');
    $quote = Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
    $form = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);
    $imported = Quote::factory()->for($case, 'case')->create(['imported_at' => now(), 'tax_lines' => [], 'number' => 'ALT-1', 'status' => QuoteStatus::Sent]);
    $other = Quote::factory()->create();
    $untouched = $other->share_token;

    $this->actingAs(User::factory()->withMfa()->create(), 'staff')
        ->delete("/anfragen/{$case->public_id}/kontakte/{$planner->public_id}")->assertRedirect();

    expect($quote->fresh()->share_token)->toHaveLength(40)->not->toBe($quote->share_token)
        ->and($form->fresh()->share_token)->toHaveLength(40)->not->toBe($form->share_token)
        ->and($imported->fresh()->share_token)->toBeNull()
        ->and($other->fresh()->share_token)->toBe($untouched);

    useSurface(Surface::PORTAL);

    foreach (["/angebot/{$quote->share_token}/teilen", "/fragebogen/{$form->share_token}"] as $old) {
        $this->get($old)->assertNotFound()
            ->assertViewHas('page', fn (array $page) => $page['component'] === 'Error' && $page['props']['status'] === 404);
    }

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertNotFound();
    $this->patch("/fragebogen/{$form->share_token}", ['answers' => []])->assertNotFound();
    $this->post("/fragebogen/{$form->share_token}/datei")->assertNotFound();
    $this->delete("/fragebogen/{$form->share_token}/datei/x")->assertNotFound();
    $this->get("/angebot/{$quote->fresh()->share_token}/teilen")->assertOk();
});
