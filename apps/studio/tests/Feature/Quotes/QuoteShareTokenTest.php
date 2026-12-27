<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Voucher;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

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

it('invalidates associated share links when portal access is revoked', function () {
    $contact = Contact::factory()->create(['email' => 'anna@beispiel.de']);
    $case = ClientCase::factory()->create(['portal_visible' => true]);
    $case->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'recipient_contact_id' => $contact->id,
    ]);
    $recipientOnlyCase = ClientCase::factory()->create();
    $recipientOnlyQuote = Quote::factory()->for($recipientOnlyCase, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'recipient_contact_id' => $contact->id,
    ]);
    $form = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);
    $imported = Quote::factory()->for($case, 'case')->create([
        'imported_at' => now(),
        'tax_lines' => [],
        'number' => 'ALT-2',
        'status' => QuoteStatus::Sent,
    ]);
    $otherQuote = Quote::factory()->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
    $otherForm = FormInstance::factory()->create(['shared_at' => now()]);

    $oldQuoteToken = $quote->share_token;
    $oldRecipientToken = $recipientOnlyQuote->share_token;
    $oldFormToken = $form->share_token;
    $otherQuoteToken = $otherQuote->share_token;
    $otherFormToken = $otherForm->share_token;

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post("/kontakte/{$contact->public_id}/portal-zugang/widerruf")
        ->assertRedirect();

    expect($quote->fresh()->share_token)->toHaveLength(40)->not->toBe($oldQuoteToken)
        ->and($recipientOnlyQuote->fresh()->share_token)->toHaveLength(40)->not->toBe($oldRecipientToken)
        ->and($form->fresh()->share_token)->toHaveLength(40)->not->toBe($oldFormToken)
        ->and($imported->fresh()->share_token)->toBeNull()
        ->and($otherQuote->fresh()->share_token)->toBe($otherQuoteToken)
        ->and($otherForm->fresh()->share_token)->toBe($otherFormToken);

    useSurface(Surface::PORTAL);

    foreach ([
        "/angebot/{$oldQuoteToken}/teilen",
        "/angebot/{$oldRecipientToken}/teilen",
        "/fragebogen/{$oldFormToken}",
    ] as $old) {
        $this->get($old)->assertNotFound()
            ->assertViewHas('page', fn (array $page) => $page['component'] === 'Error' && $page['props']['status'] === 404);
    }

    $this->post("/angebot/{$oldQuoteToken}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertNotFound();
    $this->post("/angebot/{$oldQuoteToken}/teilen/gesehen")->assertNotFound();
    $this->patch("/fragebogen/{$oldFormToken}", ['answers' => []])->assertNotFound();
    $this->post("/fragebogen/{$oldFormToken}/datei")->assertNotFound();
    $this->delete("/fragebogen/{$oldFormToken}/datei/x")->assertNotFound();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($form->fresh()->submitted_at)->toBeNull();

    // Unrelated case links stay untouched.
    $this->get("/angebot/{$otherQuoteToken}/teilen")->assertOk();
    $this->get("/fragebogen/{$otherFormToken}")->assertOk();
});

it('keeps studio-issued share links working after portal revocation', function () {
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
    Notification::fake();

    $contact = Contact::factory()->create(['email' => 'anna@beispiel.de']);
    $case = ClientCase::factory()->create(['portal_visible' => true]);
    $case->attachContact($contact, CaseContactRole::Primary);

    $existingQuote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'recipient_contact_id' => $contact->id,
    ]);
    $existingForm = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post("/kontakte/{$contact->public_id}/portal-zugang/widerruf")
        ->assertRedirect();

    $freshQuote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'recipient_contact_id' => $contact->id,
    ]);
    $freshForm = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);

    useSurface(Surface::PORTAL);

    // Rotated link handed out by the studio afterwards works.
    $this->get("/angebot/{$existingQuote->fresh()->share_token}/teilen")->assertOk();
    $this->get("/fragebogen/{$existingForm->fresh()->share_token}")->assertOk();

    // Newly created links work including acceptance and saving.
    $this->get("/angebot/{$freshQuote->share_token}/teilen")->assertOk();
    $this->post("/angebot/{$freshQuote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($freshQuote->fresh()->status)->toBe(QuoteStatus::Accepted);

    $this->get("/fragebogen/{$freshForm->share_token}")->assertOk();
    $this->patch("/fragebogen/{$freshForm->share_token}", ['answers' => []])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($freshForm->fresh()->submitted_at)->not->toBeNull();
});

it('does not rotate a buyer case share links when a voucher recipient is revoked', function () {
    $buyer = Contact::factory()->create(['email' => 'kaeufer@beispiel.de']);
    $recipient = Contact::factory()->create(['email' => 'beschenkt@beispiel.de']);
    $case = ClientCase::factory()->create(['portal_visible' => true]);
    $case->attachContact($buyer, CaseContactRole::Primary);
    $case->attachContact($recipient, Voucher::RECIPIENT_ROLE);

    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'recipient_contact_id' => $buyer->id,
    ]);
    $form = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);

    $buyerQuoteToken = $quote->share_token;
    $buyerFormToken = $form->share_token;

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post("/kontakte/{$recipient->public_id}/portal-zugang/widerruf")
        ->assertRedirect();

    expect($quote->fresh()->share_token)->toBe($buyerQuoteToken)
        ->and($form->fresh()->share_token)->toBe($buyerFormToken);

    useSurface(Surface::PORTAL);
    $this->get("/angebot/{$buyerQuoteToken}/teilen")->assertOk();
    $this->get("/fragebogen/{$buyerFormToken}")->assertOk();
});
