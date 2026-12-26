<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Models\AuditLog;
use App\Quotes\Actions\FollowUpQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteFollowUp;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('fasst ein versendetes Angebot nach', function () {
    Notification::fake();

    [$user, $project] = studioWithProject();
    $contact = Contact::factory()->create(['email' => 'kunde@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDays(5)]);

    DocumentTemplate::factory()->create([
        'type' => DocumentTemplateType::Mail,
        'name' => 'Nachfassen',
        'body' => '<p>Das Angebot {{ quote.number }} liegt seit {{ quote.sentOn }} bei Ihnen.</p>',
    ]);

    $this->actingAs($user, 'staff')->get("/angebote/{$quote->public_id}/nachfassen")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('mailTemplates', 1, fn ($template) => $template
            ->where('name', 'Nachfassen')
            ->where('body', "Das Angebot {$quote->number} liegt seit {$quote->sent_at->format('d.m.Y')} bei Ihnen.")
            ->etc()));

    $this->actingAs($user, 'staff')
        ->post("/angebote/{$quote->public_id}/nachfassen", ['subject' => 'Ihr Angebot', 'message' => "Hallo\n\nGibt es Fragen?"])
        ->assertRedirect()
        ->assertSessionHas('status', __('quotes.followed_up'));

    Notification::assertSentTo($contact, QuoteFollowUp::class);
});

it('fasst nur versendete Angebote nach', function () {
    [$user, $project] = studioWithProject();
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft]);

    $this->actingAs($user, 'staff')->get("/angebote/{$quote->public_id}/nachfassen")->assertNotFound();
});

it('zeigt das Nachfassen als nächsten Schritt und danach den Verlauf, neueste zuerst', function () {
    Notification::fake();

    [$user, $project] = studioWithProject();
    $project->attachContact(Contact::factory()->create(['email' => 'kunde@example.test']), CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'created_at' => now()->subDays(6), 'sent_at' => now()->subDays(5), 'sent_channel' => 'mail']);

    $kinds = fn () => collect($this->actingAs($user, 'staff')->get("/angebote/{$quote->public_id}")
        ->assertOk()->viewData('page')['props']['timeline']);

    expect($kinds()->pluck('kind')->all())->toBe(['followUp', 'sent', 'created'])
        ->and($kinds()->first())->toMatchArray(['next' => true, 'href' => "/angebote/{$quote->public_id}/nachfassen"])
        ->and($kinds()->firstWhere('kind', 'sent')['detail'])->toBe('per E-Mail');

    $this->actingAs($user, 'staff')
        ->post("/angebote/{$quote->public_id}/nachfassen", ['subject' => 'Ihr Angebot', 'message' => 'Hallo'])
        ->assertRedirect();

    expect($kinds()->pluck('kind')->all())->toBe(['followUp', 'followedUp', 'sent', 'created']);
});

it('weist das Nachfassen eines angenommenen Angebots ab, auch im gebuchten Projekt', function () {
    Notification::fake();

    [$user, $project] = studioWithProject();
    markBooked($project);
    $contact = Contact::factory()->create(['email' => 'kunde@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Accepted, 'accepted_at' => now()]);

    $this->actingAs($user, 'staff')->get("/angebote/{$quote->public_id}/nachfassen")->assertNotFound();
    $this->actingAs($user, 'staff')
        ->post("/angebote/{$quote->public_id}/nachfassen", ['subject' => 'Ihr Angebot', 'message' => 'Hallo'])
        ->assertNotFound();

    expect(fn () => app(FollowUpQuote::class)($quote, $user, 'Ihr Angebot', 'Hallo'))->toThrow(DomainException::class);
    Notification::assertNothingSent();
});

it('fasst ein versendetes Angebot im gebuchten Projekt nach', function () {
    Notification::fake();

    [$user, $project] = studioWithProject();
    markBooked($project);
    $contact = Contact::factory()->create(['email' => 'kunde@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDays(5)]);

    $this->actingAs($user, 'staff')
        ->post("/angebote/{$quote->public_id}/nachfassen", ['subject' => 'Ihr Angebot', 'message' => 'Hallo'])
        ->assertRedirect();

    Notification::assertSentTo($contact, QuoteFollowUp::class);
});

it('fasst nicht nach, wenn der Portal-Zugang widerrufen ist, und wieder, sobald er frei ist', function () {
    Notification::fake();

    [$user, $project] = studioWithProject();
    $contact = Contact::factory()->create(['name' => 'Lena', 'email' => 'kunde@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDays(5)]);
    $contact->revokePortalAccess();
    $blocker = __('quotes.noFollowUpLink', ['name' => 'Lena']);
    $this->actingAs($user, 'staff');

    expect($this->get("/angebote/{$quote->public_id}/nachfassen")->viewData('page')['props']['blocker'])->toBe($blocker);

    $this->post("/angebote/{$quote->public_id}/nachfassen", ['subject' => 'Ihr Angebot', 'message' => 'Hallo'])
        ->assertSessionHasErrors(['quote' => $blocker]);

    expect(AuditLog::where('event', 'quote.followed_up')->exists())->toBeFalse()
        ->and(ClientDeepLink::query()->exists())->toBeFalse();
    Notification::assertNothingSent();

    $contact->forceFill(['portal_access_revoked_at' => null])->save();

    expect($this->get("/angebote/{$quote->public_id}/nachfassen")->viewData('page')['props']['blocker'])->toBeNull();

    $this->post("/angebote/{$quote->public_id}/nachfassen", ['subject' => 'Ihr Angebot', 'message' => 'Hallo'])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($contact, QuoteFollowUp::class);
    expect(AuditLog::where('event', 'quote.followed_up')->count())->toBe(1);
});

it('fasst bei ausgeschaltetem Portal mit einem Link nach, der das Angebot öffnet', function () {
    Notification::fake();

    [$user, $project] = studioWithProject();
    $project->update(['portal_visible' => false]);
    $contact = Contact::factory()->create(['email' => 'kunde@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDays(5)]);

    $this->actingAs($user, 'staff');

    expect($this->get("/angebote/{$quote->public_id}/nachfassen")->viewData('page')['props']['mailHtml'])->toContain(config('portal.url').'/link');

    $this->post("/angebote/{$quote->public_id}/nachfassen", ['subject' => 'Ihr Angebot', 'message' => 'Hallo'])
        ->assertSessionHasNoErrors();

    $url = null;
    Notification::assertSentTo($contact, function (QuoteFollowUp $mail) use ($contact, &$url) {
        $url = $mail->toMail($contact)->actionUrl;

        return true;
    });

    useSurface(Surface::PORTAL);

    $this->withHeader('X-Inertia', 'true')->post('/link', ['token' => substr(strstr($url, '#'), 1)])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/link/'.ClientDeepLink::query()->sole()->public_id.'/angebot');
});
