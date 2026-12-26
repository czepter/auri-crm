<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\Voucher;
use App\Crm\Notifications\QuestionnaireShared;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Portal\Notifications\DeepLinkRenewed;
use App\Quotes\Actions\SendQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Notifications\QuoteSent;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

/** A hidden project with a quote and a shared questionnaire, and the contact's two mail links. */
function hiddenLinks(): array
{
    Storage::fake('documents');
    Notification::fake();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);

    [$contact, $case] = linkedCase(['portal_visible' => false]);
    $quote = linkedQuote($case, ['showcase_paths' => ['catalog/s.jpg']]);
    $item = QuoteItem::factory()->for($quote)->create(['image_path' => 'catalog/i.jpg']);
    Storage::disk('documents')->put('catalog/s.jpg', 'jpg');
    Storage::disk('documents')->put('catalog/i.jpg', 'jpg');

    $form = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);
    $field = FormInstanceField::factory()->for($form)->create(['type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5]]);
    $file = $field->attachFile(UploadedFile::fake()->create('plan.pdf', 5, 'application/pdf'));

    $issue = app(IssueClientDeepLink::class);
    $urls = [
        'quote' => $issue($contact, $case, DeepLinkTarget::Quote)->url,
        'form' => $issue($contact, $case, DeepLinkTarget::Questionnaire, $form->public_id)->url,
    ];
    $path = fn (DeepLinkTarget $target) => '/link/'.ClientDeepLink::query()->where('target', $target)->sole()->public_id;

    return [
        'contact' => $contact, 'case' => $case, 'quote' => $quote, 'form' => $form, 'field' => $field, 'urls' => $urls,
        'angebot' => $path(DeepLinkTarget::Quote).'/angebot',
        'fragebogen' => $path(DeepLinkTarget::Questionnaire).'/fragebogen',
        'item' => $item->public_id,
        'file' => $file->public_id,
    ];
}

/** Every route a mail link has on a hidden project, as [method, path, payload]. */
function linkedRoutes(array $links): array
{
    ['angebot' => $quote, 'fragebogen' => $form, 'item' => $item, 'file' => $file, 'field' => $field] = $links;

    return [
        ['get', $quote, []],
        ['get', "{$quote}/bild/{$item}", []],
        ['get', "{$quote}/schaufenster/0", []],
        ['post', "{$quote}/annehmen", ['signature' => 'Anna Beispiel']],
        ['get', $form, []],
        ['patch', $form, ['answers' => []]],
        ['post', "{$form}/datei", ['field' => $field->public_id, 'file' => UploadedFile::fake()->create('neu.pdf', 5, 'application/pdf')]],
        ['get', "{$form}/datei/{$file}", []],
        ['delete', "{$form}/datei/{$file}", []],
    ];
}

it('opens and accepts a quote through its link while the portal hides the project', function () {
    $links = hiddenLinks();

    openLink($links['urls']['quote'])->assertHeader('X-Inertia-Location', $links['angebot']);

    $this->flushHeaders();
    $this->get($links['angebot'])->assertOk()->assertViewHas('page', fn (array $page) => $page['component'] === 'Quotes/Show'
        && $page['props']['canAccept'] === true
        && $page['props']['acceptUrl'] === "{$links['angebot']}/annehmen"
        && $page['props']['imageUrlBase'] === $links['angebot']);
    $this->get("{$links['angebot']}/bild/{$links['item']}")->assertOk();
    $this->get("{$links['angebot']}/schaufenster/0")->assertOk();
    $this->from($links['angebot'])->post("{$links['angebot']}/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertRedirect($links['angebot'])->assertSessionHasNoErrors();

    expect($links['quote']->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($links['quote']->acceptances()->sole()->via)->toBe('deep_link');
});

it('opens and submits a questionnaire through its link while the portal hides the project', function () {
    $links = hiddenLinks();

    openLink($links['urls']['form'])->assertHeader('X-Inertia-Location', $links['fragebogen']);

    $this->flushHeaders();
    $this->get($links['fragebogen'])->assertOk()->assertViewHas('page', fn (array $page) => $page['component'] === 'Questionnaire'
        && $page['props']['baseUrl'] === $links['fragebogen']);
    $this->get("{$links['fragebogen']}/datei/{$links['file']}")->assertOk();
    $this->patch($links['fragebogen'], ['answers' => []])->assertRedirect()->assertSessionHasNoErrors();

    expect($links['form']->fresh()->submitted_at)->not->toBeNull();
});

it('refuses every link route once the contact may not have it, with the session still open', function (string $reason) {
    $links = hiddenLinks();
    ['contact' => $contact, 'case' => $case] = $links;
    $this->actingAs($contact, 'portal')->withSession(['portal_session_started_at' => now()->timestamp]);

    match ($reason) {
        'removed' => $case->contacts()->detach($contact->id),
        'recipient only' => $case->contacts()->updateExistingPivot($contact->id, ['role' => Voucher::RECIPIENT_ROLE]),
        'links revoked' => ClientDeepLink::query()->update(['revoked_at' => now()]),
    };

    foreach (linkedRoutes($links) as [$method, $path, $payload]) {
        $this->{$method}($path, ...($method === 'get' ? [] : [$payload]))->assertNotFound();
    }

    expect(auth('portal')->check())->toBeTrue()
        ->and($links['quote']->fresh()->status)->toBe(QuoteStatus::Sent);
})->with(['removed', 'recipient only', 'links revoked']);

it('shows nothing through a link after portal access is revoked', function () {
    $links = hiddenLinks();
    openLink($links['urls']['quote']);
    $links['contact']->forceFill(['portal_access_revoked_at' => now()])->save();

    foreach (linkedRoutes($links) as [$method, $path, $payload]) {
        $response = $this->{$method}($path, ...($method === 'get' ? [] : [$payload]));

        expect($response->status())->toBeIn([302, 303, 404]);
        $this->assertGuest('portal');
    }

    expect($links['quote']->fresh()->status)->toBe(QuoteStatus::Sent);
});

it('lets a recipient with a second role through their link', function () {
    $links = hiddenLinks();
    $links['case']->attachContact($links['contact'], Voucher::RECIPIENT_ROLE);
    openLink($links['urls']['quote']);

    $this->get($links['angebot'])->assertOk();
});

it('never puts a share token on a link page', function () {
    $links = hiddenLinks();
    $tokens = [$links['quote']->share_token, $links['form']->share_token];
    $seen = '';

    foreach (['quote', 'form'] as $kind) {
        $seen .= openLink($links['urls'][$kind])->headers->get('X-Inertia-Location');
    }

    foreach (linkedRoutes($links) as [$method, $path, $payload]) {
        $response = $this->from($path)->{$method}($path, ...($method === 'get' ? [] : [$payload]));
        $seen .= $response->headers->get('Location').($response->baseResponse instanceof StreamedResponse ? '' : $response->getContent());
    }

    foreach ([$links['angebot'], $links['fragebogen']] as $path) {
        $seen .= $this->get($path)->assertOk()->getContent();
        $seen .= $this->withHeader('X-Inertia', 'true')->get($path)->assertOk()->getContent();
    }

    expect($tokens[0])->not->toBeEmpty()
        ->and($tokens[1])->not->toBeEmpty()
        ->and($seen)->not->toContain($tokens[0])
        ->and($seen)->not->toContain($tokens[1]);
});

it('keeps a quote link session to that quote', function () {
    $links = hiddenLinks();
    openLink($links['urls']['quote']);
    [$other, $otherCase] = linkedCase(['portal_visible' => false], ['email' => 'ben@beispiel.de']);
    linkedQuote($otherCase);
    app(IssueClientDeepLink::class)($other, $otherCase, DeepLinkTarget::Quote);
    $foreign = '/link/'.ClientDeepLink::query()->where('contact_id', $other->id)->sole()->public_id;

    $this->get(str_replace('/angebot', '/fragebogen', $links['angebot']))->assertNotFound();
    $this->get(str_replace('/fragebogen', '/angebot', $links['fragebogen']))->assertNotFound();
    $this->get("{$foreign}/angebot")->assertNotFound();
    $this->get("/projekte/{$links['case']->public_id}")->assertNotFound();
    $this->get("/projekte/{$links['case']->public_id}/angebot")->assertNotFound();
});

it('keeps a gallery or invoice session away from the link pages', function (string $scope) {
    $links = hiddenLinks();
    openLink($links['urls']['quote']);

    $this->withSession([$scope => 'x'])->get($links['angebot'])->assertRedirect();
    $this->assertGuest('portal');
})->with(['portal_scope_gallery', 'portal_scope_invoice']);

it('keeps a link mailed before the update working without the share token', function (DeepLinkTarget $target) {
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
    Notification::fake();
    [$contact, $case] = linkedCase(['portal_visible' => false]);
    $quote = linkedQuote($case);
    $form = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);
    $token = str_repeat('a', 64);

    // The row exactly as the mails already sent have it.
    $link = ClientDeepLink::query()->create([
        'contact_id' => $contact->id, 'case_id' => $case->id, 'target' => $target,
        'target_id' => $target === DeepLinkTarget::Questionnaire ? $form->public_id : null,
        'token_hash' => ClientDeepLink::hash($token), 'email_hash' => ClientDeepLink::emailHash($contact->email),
        'expires_at' => now()->addDays(10),
    ]);
    [$path, $shareToken] = $target === DeepLinkTarget::Quote
        ? ["/link/{$link->public_id}/angebot", $quote->share_token]
        : ["/link/{$link->public_id}/fragebogen", $form->share_token];

    $location = openLink("/link#{$token}")->assertStatus(409)->headers->get('X-Inertia-Location');
    $this->flushHeaders();
    $html = $this->get($path)->assertOk()->getContent();

    expect($location)->toBe($path)
        ->and($shareToken)->not->toBeEmpty()
        ->and($html)->toContain('data-page')
        ->and($html)->not->toContain($shareToken);

    $response = $target === DeepLinkTarget::Quote
        ? $this->from($path)->post("{$path}/annehmen", ['signature' => 'Anna Beispiel'])
        : $this->from($path)->patch($path, ['answers' => []]);
    $response->assertRedirect($path)->assertSessionHasNoErrors();

    expect($target === DeepLinkTarget::Quote ? $quote->fresh()->status === QuoteStatus::Accepted : $form->fresh()->submitted_at !== null)->toBeTrue();
})->with(['quote' => DeepLinkTarget::Quote, 'questionnaire' => DeepLinkTarget::Questionnaire]);

it('keeps the remaining contact\'s mail links working after somebody else was removed', function () {
    $links = hiddenLinks();
    $second = Contact::factory()->create(['email' => 'ben@beispiel.de']);
    $links['case']->attachContact($second, 'Trauzeuge');

    app(RemoveCaseContact::class)($links['case'], $second);

    foreach (['quote' => 'angebot', 'form' => 'fragebogen'] as $kind => $page) {
        openLink($links['urls'][$kind])->assertHeader('X-Inertia-Location', $links[$page]);
        $this->flushHeaders();
        $this->get($links[$page])->assertOk();
    }
});

it('sends an expired link to the renewal page on every route', function () {
    $links = hiddenLinks();
    openLink($links['urls']['quote']);
    $this->flushHeaders();
    $this->travel(70)->days();
    $this->withSession(['portal_session_started_at' => now()->timestamp]);

    foreach (linkedRoutes($links) as [$method, $path, $payload]) {
        $this->{$method}($path, ...($method === 'get' ? [] : [$payload]))->assertRedirect('/link/abgelaufen');

        $link = ClientDeepLink::query()->where('public_id', explode('/', $path)[2])->sole();
        expect(session('portal_renew_link'))->toBe($link->id);
    }

    $this->withHeader('X-Inertia', 'true')->post("{$links['angebot']}/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertStatus(409)->assertHeader('X-Inertia-Location', '/link/abgelaufen');

    expect($links['quote']->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($links['form']->fresh()->submitted_at)->toBeNull();

    $links['case']->contacts()->detach($links['contact']->id);
    $this->flushHeaders();
    $this->flushSession();
    $this->actingAs($links['contact'], 'portal')->withSession(['portal_session_started_at' => now()->timestamp])
        ->get($links['angebot'])->assertNotFound();
});

/** @return array{Contact, ClientCase, Quote, Quote, string} A accepted with its rates, one paid; B sent with stages of its own, opened by its mail link */
function twoQuotesWithRates(): array
{
    Notification::fake();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
    [$contact, $case] = linkedCase(['portal_visible' => false]);
    markBooked($case);
    $a = auric444cQuote($case, 100_000, 1900, 'A', ['sent_at' => now()->subDays(10)], [30, 70]);
    app(CreatePaymentPlan::class)($case, $a->gross(), ['2026-09-01', '2026-10-01']);
    PaymentInstallment::query()->where('quote_id', $a->id)->orderBy('sort_order')->first()->update(['status' => PaymentInstallmentStatus::Paid]);
    $b = auric444cQuote($case, 50_000, 1900, 'B', ['sent_at' => now()], [50, 50]);
    // Past the model: an accepted quote refuses the edit, and B has to be open.
    Quote::query()->whereKey($b->id)->toBase()->update(['status' => QuoteStatus::Sent, 'accepted_at' => null]);

    return [$contact, $case, $a, $b, app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url];
}

function ratesOf(Quote $quote): array
{
    return PaymentInstallment::query()->where('quote_id', $quote->id)->orderBy('sort_order')->get()
        ->map(fn (PaymentInstallment $rate) => $rate->only(['id', 'amount', 'due_on', 'status', 'sort_order']))->all();
}

it('adds no rates on accepting a further quote through its mail link, the studio adds them for that quote alone', function () {
    [, $case, $a, $b, $url] = twoQuotesWithRates();
    $plan = $case->paymentPlan()->sole();
    [$rates, $total] = [ratesOf($a), $plan->total];
    $path = '/link/'.ClientDeepLink::query()->sole()->public_id.'/angebot';

    openLink($url)->assertHeader('X-Inertia-Location', $path);
    $this->flushHeaders();
    $this->from($path)->post("{$path}/annehmen", ['signature' => 'Lena Meier'])->assertRedirect($path)->assertSessionHasNoErrors();

    expect($b->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and(ratesOf($b))->toBe([])
        ->and(PaymentInstallment::query()->count())->toBe(count($rates))
        ->and(ratesOf($a))->toEqual($rates)
        ->and($plan->fresh()->total)->toBe($total)
        ->and(PaymentPlanData::fromModel($plan->fresh(), hints: true)->toArray()['hints'])
        ->toBe([['quoteId' => $b->public_id, 'number' => $b->number, 'amount' => $b->gross(), 'timeByHand' => false]]);

    useSurface(Surface::ADMIN);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->post("/auftraege/{$case->public_id}/angebote/{$b->public_id}/raten")->assertRedirect('/')->assertSessionHasNoErrors();

    expect(ratesOf($b))->not->toBe([])
        ->and(PaymentInstallment::query()->count())->toBe(count($rates) + count(ratesOf($b)))
        ->and(ratesOf($a))->toEqual($rates);
});

it('sends the accept of an expired mail link to the renewal page and creates no rates', function () {
    Notification::fake();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
    [$contact, $case] = linkedCase(['portal_visible' => false]);
    $quote = auric444cQuote($case, 100_000, 1900, 'Position', ['sent_at' => now()], [30, 70]);
    Quote::query()->whereKey($quote->id)->toBase()->update(['status' => QuoteStatus::Sent, 'accepted_at' => null]);
    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;
    $path = '/link/'.ClientDeepLink::query()->sole()->public_id.'/angebot';
    openLink($url);
    $this->flushHeaders();
    $this->travel(70)->days();
    $this->withSession(['portal_session_started_at' => now()->timestamp]);

    $this->post("{$path}/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect('/link/abgelaufen');

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($quote->acceptances()->exists())->toBeFalse()
        ->and(PaymentPlan::query()->where('case_id', $case->id)->exists())->toBeFalse()
        ->and(PaymentInstallment::query()->exists())->toBeFalse();
});
