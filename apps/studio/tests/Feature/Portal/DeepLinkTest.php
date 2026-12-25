<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Voucher;
use App\Crm\Notifications\QuestionnaireShared;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Portal\Notifications\DeepLinkRenewed;
use App\Quotes\Actions\SendQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteSent;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

function linkedCase(array $case = ['portal_visible' => true], array $contact = ['email' => 'anna@beispiel.de']): array
{
    $contact = Contact::factory()->create($contact);
    $case = ClientCase::factory()->create($case);
    $case->attachContact($contact, CaseContactRole::Primary);

    return [$contact, $case];
}

function linkedQuote(ClientCase $case, array $attributes = []): Quote
{
    return Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now(), ...$attributes]);
}

function linkToken(string $url): string
{
    return substr(strstr($url, '#'), 1);
}

/** What the page's own script does: the token in a POST body, answered with a full-visit location. */
function openLink(string $url)
{
    return test()->withHeader('X-Inertia', 'true')->post('/link', ['token' => linkToken($url)]);
}

it('stores only the hash and keeps the token in the fragment', function () {
    [$contact, $case] = linkedCase();

    $issued = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote);
    $token = linkToken($issued->url);

    expect(parse_url($issued->url, PHP_URL_PATH))->toBe('/link')
        ->and(parse_url($issued->url, PHP_URL_QUERY))->toBeNull()
        ->and($token)->toHaveLength(64)
        ->and(ClientDeepLink::query()->where('token_hash', $token)->exists())->toBeFalse()
        ->and(ClientDeepLink::query()->where('token_hash', ClientDeepLink::hash($token))->exists())->toBeTrue()
        ->and(AuditLog::query()->where('context', 'like', "%{$token}%")->exists())->toBeFalse();
});

it('answers the landing page with no referrer and no cache', function () {
    $response = $this->get('/link')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('signs the contact in on every visit and lands on the quote', function () {
    [$contact, $case] = linkedCase();
    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;

    foreach ([0, 0, 10] as $days) {
        $this->travel($days)->days();
        $this->flushSession();
        app('auth')->forgetGuards();

        openLink($url)->assertStatus(409)
            ->assertHeader('X-Inertia-Location', "/projekte/{$case->public_id}/angebot")
            ->assertHeader('Referrer-Policy', 'no-referrer');

        expect(auth('portal')->id())->toBe($contact->id)
            ->and(session('portal_scope_case'))->toBe($case->public_id)
            ->and(session('portal_session_via'))->toBe('deep_link');
    }
});

it('opens the newest quote through the same old link', function () {
    [$contact, $case] = linkedCase();
    linkedQuote($case, ['sent_at' => now()->subDay(), 'number' => 'A-1']);
    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;
    linkedQuote($case, ['sent_at' => now(), 'number' => 'A-2']);

    openLink($url)->assertStatus(409)->assertHeader('X-Inertia-Location', "/projekte/{$case->public_id}/angebot");

    $this->withHeader('X-Inertia', 'true')->get("/projekte/{$case->public_id}/angebot")->assertOk()
        ->assertJsonPath('props.quote.number', 'A-2');
});

it('lets a quote link outlive the quote by a week, within sixty days', function (?int $validInDays, int $expectedDays) {
    [$contact, $case] = linkedCase();
    linkedQuote($case, ['valid_until' => $validInDays === null ? null : now()->addDays($validInDays)->toDateString()]);

    $issued = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote);

    $expected = $validInDays !== null && $validInDays < 53
        ? now()->addDays($validInDays)->endOfDay()->addDays(7)
        : now()->addDays($expectedDays);

    expect($issued->expiresAt->diffInSeconds($expected, true))->toBeLessThan(5);
})->with([[5, 12], [90, 60], [null, 30]]);

it('gives every other target thirty days', function () {
    [$contact, $case] = linkedCase();
    linkedQuote($case, ['valid_until' => now()->addDays(5)->toDateString()]);

    $issued = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Message);

    expect($issued->expiresAt->diffInSeconds(now()->addDays(30), true))->toBeLessThan(5);
});

/** The link in the one DeepLinkRenewed mail sent so far. */
function renewedUrl(Contact $contact): string
{
    $url = null;

    Notification::assertSentTo($contact, DeepLinkRenewed::class, function (DeepLinkRenewed $mail) use ($contact, &$url) {
        $url = $mail->toMail($contact)->actionUrl;

        return true;
    });

    return $url;
}

it('offers an expired link a new one to the masked address and lands on the same place', function () {
    Notification::fake();
    [$contact, $case] = linkedCase();
    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;

    $this->travel(31)->days();
    openLink($url)->assertStatus(409)->assertHeader('X-Inertia-Location', '/link/abgelaufen');
    expect(auth('portal')->check())->toBeFalse();

    $this->withHeader('X-Inertia', 'true')->get('/link/abgelaufen')
        ->assertJsonPath('props.maskedEmail', 'an…@beispiel.de')
        ->assertJsonPath('props.address', 'sie');

    $this->post('/link/neu')->assertRedirect('/link/abgelaufen')->assertSessionHas('status');
    Notification::assertSentTimes(DeepLinkRenewed::class, 1);

    openLink(renewedUrl($contact))->assertStatus(409)->assertHeader('X-Inertia-Location', "/projekte/{$case->public_id}/angebot");
});

it('sends one renewal a minute and five an hour per address', function () {
    Notification::fake();
    [$contact, $case] = linkedCase();

    foreach (range(1, 6) as $round) {
        $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Message)->url;
        ClientDeepLink::query()->update(['expires_at' => now()->subMinute()]);
        openLink($url);

        $this->post('/link/neu');
        $this->post('/link/neu')->assertSessionHasErrors('link');

        $this->travel(61)->seconds();
    }

    Notification::assertSentTimes(DeepLinkRenewed::class, 5);
});

it('does not renew a link whose address has changed', function () {
    Notification::fake();
    [$contact, $case] = linkedCase();
    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;

    $contact->forceFill(['email' => 'neu@beispiel.de'])->save();
    ClientDeepLink::query()->update(['expires_at' => now()->subMinute()]);

    openLink($url)->assertHeader('X-Inertia-Location', '/link/abgelaufen');
    $this->withHeader('X-Inertia', 'true')->get('/link/abgelaufen')->assertJsonPath('props.maskedEmail', null);
    $this->post('/link/neu')->assertRedirect('/link/abgelaufen');

    Notification::assertNothingSent();
});

it('keeps a deep-link session on its own project', function () {
    [$contact, $case] = linkedCase();
    $other = ClientCase::factory()->create(['portal_visible' => true]);
    $other->attachContact($contact, CaseContactRole::Primary);
    openLink(app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url);

    $this->get("/projekte/{$other->public_id}")->assertNotFound();
    $this->get("/projekte/{$case->public_id}")->assertOk();
    $this->get('/')->assertRedirect("/projekte/{$case->public_id}");

    $this->get('/e-mail-bestaetigen/unbekannt');
    expect(auth('portal')->check())->toBeTrue();

    $this->get('/einstellungen')->assertRedirect('/anmelden?ziel='.rawurlencode('/einstellungen'));
    expect(auth('portal')->check())->toBeFalse();
});

it('leaves a full sign-in alone when a link opens', function () {
    [$contact, $case] = linkedCase();
    $this->actingAs($contact, 'portal')->withSession(['portal_session_started_at' => now()->timestamp]);

    openLink(app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url);

    expect(session('portal_scope_case'))->toBeNull();
    $this->get('/einstellungen')->assertOk();
});

it('ends an open deep-link session on the next click when the address changes or the studio revokes', function (string $reason) {
    [$contact, $case] = linkedCase();
    openLink(app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url);
    $this->get("/projekte/{$case->public_id}")->assertOk();

    match ($reason) {
        'address changed' => $contact->forceFill(['email' => 'neu@beispiel.de'])->save(),
        'links revoked' => ClientDeepLink::query()->update(['revoked_at' => now()]),
    };

    $this->get("/projekte/{$case->public_id}")->assertRedirect();
    expect(auth('portal')->check())->toBeFalse();
})->with(['address changed', 'links revoked']);

it('lets an expired link end nothing that is already open', function () {
    [$contact, $case] = linkedCase();
    openLink(app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url);

    $this->travel(40)->days();

    $this->get("/projekte/{$case->public_id}")->assertOk();
});

it('mails a quote with a deep link whose date is the stored one', function () {
    Notification::fake();
    [$contact, $case] = linkedCase();
    $quote = Quote::factory()->for($case, 'case')->create(['valid_until' => now()->addDays(5)->toDateString()]);

    app(SendQuote::class)($quote);

    $mail = null;
    Notification::assertSentTo($contact, QuoteSent::class, function (QuoteSent $sent) use ($contact, &$mail) {
        $mail = $sent->toMail($contact);

        return true;
    });

    $link = ClientDeepLink::query()->sole();
    $body = (string) $mail->render();

    expect($mail->actionUrl)->toContain('/link#')
        ->and($body)->toContain("Der Link gilt bis {$link->expires_at->format('d.m.Y')}.")
        ->and($body)->toContain('Das Angebot ist gültig bis '.now()->addDays(5)->format('d.m.Y'))
        ->and(AuditLog::query()->where('context', 'like', '%'.linkToken($mail->actionUrl).'%')->exists())->toBeFalse();
});

it('mails a shared questionnaire once, with a deep link to it', function () {
    Notification::fake();
    [$contact, $case] = linkedCase();
    useSurface(Surface::ADMIN);
    $form = FormInstance::factory()->for($case, 'case')->create();
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $this->actingAs($staff, 'staff')->post("/frageboegen/{$form->public_id}/freigeben", ['shared' => true]);
    $this->actingAs($staff, 'staff')->post("/frageboegen/{$form->public_id}/freigeben", ['shared' => true]);

    Notification::assertSentToTimes($contact, QuestionnaireShared::class, 1);
    expect(ClientDeepLink::query()->sole()->target_id)->toBe($form->public_id);
});

it('lets the studio block a contact\'s mail links, ending their open session', function () {
    [$contact, $case] = linkedCase();
    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;
    openLink($url);
    $this->get("/projekte/{$case->public_id}")->assertOk();

    useSurface(Surface::ADMIN);
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $this->actingAs($staff, 'staff')->post("/kontakte/{$contact->public_id}/mail-links/sperren")->assertRedirect();
    useSurface(Surface::PORTAL);

    expect(AuditLog::query()->where('event', 'portal.deep_links_revoked')->sole()->context['count'])->toBe(1);

    $this->get("/projekte/{$case->public_id}")->assertRedirect();
    expect(auth('portal')->check())->toBeFalse();

    app('auth')->forgetGuards();
    $this->flushSession();
    openLink($url)->assertHeader('X-Inertia-Location', '/link/abgelaufen');
    expect(auth('portal')->check())->toBeFalse();
});

/** @return array{0: Contact, 1: ClientCase, 2: string} a second contact on the case and their quote link */
function secondContactLink(): array
{
    [, $case] = linkedCase();
    $second = Contact::factory()->create(['email' => 'ben@beispiel.de']);
    $case->attachContact($second, 'Trauzeuge');

    return [$second, $case, app(IssueClientDeepLink::class)($second, $case, DeepLinkTarget::Quote)->url];
}

it('refuses the link of a contact no longer on the case, and keeps the others', function (bool $portalVisible) {
    Notification::fake();
    [$primary, $case] = linkedCase(['portal_visible' => $portalVisible]);
    linkedQuote($case);
    $form = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);
    $second = Contact::factory()->create(['email' => 'ben@beispiel.de']);
    $case->attachContact($second, 'Trauzeuge');

    $issue = app(IssueClientDeepLink::class);
    $targets = [[DeepLinkTarget::Quote, null], [DeepLinkTarget::Questionnaire, $form->public_id], [DeepLinkTarget::Message, null]];
    $links = array_map(fn (array $target) => [$issue($second, $case, ...$target)->url, $issue($primary, $case, ...$target)->url], $targets);

    $case->contacts()->detach($second->id);

    foreach ($links as [$removed, $remaining]) {
        app('auth')->forgetGuards();
        $this->flushSession();
        openLink($removed)->assertHeader('X-Inertia-Location', '/link/abgelaufen');
        $this->assertGuest('portal');
        $this->post('/link/neu')->assertRedirect('/link/abgelaufen');

        app('auth')->forgetGuards();
        $this->flushSession();
        expect(openLink($remaining)->headers->get('X-Inertia-Location'))->not->toBe('/link/abgelaufen')
            ->and(auth('portal')->id())->toBe($primary->id);
    }

    Notification::assertNothingSent();
})->with(['portal shown' => true, 'portal hidden' => false]);

it('ends an open deep-link session on the next click once the contact leaves the case', function () {
    [$second, $case, $url] = secondContactLink();
    openLink($url);
    $this->get("/projekte/{$case->public_id}")->assertOk();

    $case->contacts()->detach($second->id);

    $this->get("/projekte/{$case->public_id}")->assertRedirect();
    $this->assertGuest('portal');
});

it('accepts the old link again once the contact is back on the case', function () {
    [$second, $case, $url] = secondContactLink();
    $case->contacts()->detach($second->id);
    openLink($url)->assertHeader('X-Inertia-Location', '/link/abgelaufen');

    app('auth')->forgetGuards();
    $this->flushSession();
    $case->attachContact($second, 'Trauzeuge');

    openLink($url)->assertHeader('X-Inertia-Location', "/projekte/{$case->public_id}/angebot");
    expect(auth('portal')->id())->toBe($second->id);
});

it('accepts the link of a voucher recipient on the case', function () {
    [, $case] = linkedCase();
    $recipient = Contact::factory()->create(['email' => 'carla@beispiel.de']);
    $case->attachContact($recipient, Voucher::RECIPIENT_ROLE);

    $link = ClientDeepLink::forToken(linkToken(app(IssueClientDeepLink::class)($recipient, $case, DeepLinkTarget::Message)->url));

    expect($link->isUsable())->toBeTrue();

    $case->contacts()->detach($recipient->id);

    expect($link->fresh()->isUsable())->toBeFalse();
});
