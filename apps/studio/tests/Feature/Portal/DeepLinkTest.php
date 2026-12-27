<?php

use App\Catalog\Models\Package;
use App\Contracts\Models\ContractSignature;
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
use App\Crm\Models\FormInstanceFile;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Voucher;
use App\Engagement\Actions\StartThread;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\PrivateAsset;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Portal\Notifications\DeepLinkRenewed;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Stripe\ApiRequestor;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));
afterEach(fn () => ApiRequestor::setHttpClient(null));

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

/** A shown project with an open quote and a shared questionnaire, opened through a mail link. */
function shownLinks(): array
{
    Storage::fake('documents');
    Notification::fake();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true, 'portal_sign_contracts_enabled' => true]);
    Cache::store('redis')->flush();

    [$contact, $case] = linkedCase(['portal_visible' => true]);
    renderedContract($case);
    $quote = linkedQuote($case);
    $form = FormInstance::factory()->for($case, 'case')->create(['shared_at' => now()]);
    $text = FormInstanceField::factory()->for($form)->create(['type' => FormFieldType::ShortText]);
    $upload = FormInstanceField::factory()->for($form)->create(['type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => true]]);
    $file = $upload->attachFile(UploadedFile::fake()->create('plan.pdf', 5, 'application/pdf'));

    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;
    $base = "/projekte/{$case->public_id}";

    return [
        'contact' => $contact, 'case' => $case, 'quote' => $quote, 'form' => $form, 'text' => $text, 'url' => $url,
        'writes' => [
            ['post', "{$base}/angebot/annehmen", ['signature' => 'Anna Beispiel']],
            ['patch', "{$base}/fragebogen/{$form->public_id}", ['answers' => [$text->public_id => 'Oma']]],
            ['post', "{$base}/fragebogen/{$form->public_id}/datei", ['field' => $upload->public_id, 'file' => UploadedFile::fake()->create('neu.pdf', 5, 'application/pdf')]],
            ['delete', "{$base}/fragebogen/{$form->public_id}/datei/{$file->public_id}", []],
            ['post', "{$base}/vertrag/unterschreiben", ['typedName' => 'Anna Beispiel', 'consent' => true]],
        ],
    ];
}

function untouched(array $links): void
{
    expect($links['quote']->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($links['text']->answers()->count())->toBe(0)
        ->and($links['form']->fresh()->submitted_at)->toBeNull()
        ->and(ContractSignature::query()->count())->toBe(0)
        ->and(FormInstanceFile::query()->pluck('name')->all())->toBe(['plan.pdf']);
}

it('writes nothing on a shown project once the link ran out under the open page', function () {
    $links = shownLinks();
    openLink($links['url']);
    $this->flushHeaders();
    $this->travel(70)->days();

    foreach ($links['writes'] as [$method, $path, $payload]) {
        $this->{$method}($path, $payload)->assertRedirect('/link/abgelaufen');
    }

    expect(session('portal_renew_link'))->toBe(ClientDeepLink::query()->sole()->id);
    $this->withHeader('X-Inertia', 'true')->post($links['writes'][0][1], $links['writes'][0][2])
        ->assertStatus(409)->assertHeader('X-Inertia-Location', '/link/abgelaufen');
    untouched($links);
});

it('writes again once the renewed link was opened in the same browser', function () {
    $links = shownLinks();
    openLink($links['url']);
    $this->travel(70)->days();
    $this->flushHeaders();
    $this->post($links['writes'][0][1], $links['writes'][0][2])->assertRedirect('/link/abgelaufen');
    $this->post('/link/neu')->assertRedirect('/link/abgelaufen');

    openLink(renewedUrl($links['contact']));
    $this->flushHeaders();
    $this->patch($links['writes'][1][1], $links['writes'][1][2])->assertRedirect()->assertSessionHasNoErrors();

    expect($links['text']->answers()->count())->toBe(1);
});

it('does not hold an expired link against somebody signed in themselves', function () {
    $links = shownLinks();
    $this->actingAs($links['contact'], 'portal')->withSession(['portal_session_started_at' => now()->timestamp]);
    openLink($links['url']);
    $this->flushHeaders();
    $this->travel(70)->days();

    $this->patch($links['writes'][1][1], $links['writes'][1][2])->assertSessionHasNoErrors();
    $this->post($links['writes'][0][1], $links['writes'][0][2])->assertSessionHasNoErrors();

    expect($links['quote']->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($links['text']->answers()->count())->toBe(1);
});

it('accepts and saves through a valid link on a shown project', function () {
    $links = shownLinks();
    openLink($links['url']);
    $this->flushHeaders();

    $this->patch($links['writes'][1][1], $links['writes'][1][2])->assertSessionHasNoErrors();
    $this->post($links['writes'][0][1], $links['writes'][0][2])->assertSessionHasNoErrors();
    $this->post($links['writes'][4][1], $links['writes'][4][2])->assertSessionHasNoErrors();

    expect($links['quote']->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($links['text']->answers()->sole()->value)->toBe('Oma')
        ->and(ContractSignature::query()->count())->toBe(1);
});

it('writes nothing on a shown project for somebody removed or revoked', function (string $reason) {
    $links = shownLinks();
    openLink($links['url']);
    $this->flushHeaders();

    match ($reason) {
        'removed' => $links['case']->contacts()->detach($links['contact']->id),
        'links revoked' => ClientDeepLink::query()->update(['revoked_at' => now()]),
        'access revoked' => $links['contact']->forceFill(['portal_access_revoked_at' => now()])->save(),
    };

    foreach ($links['writes'] as [$method, $path, $payload]) {
        expect($this->{$method}($path, $payload)->status())->toBeIn([302, 303, 401, 404]);
    }

    untouched($links);
})->with(['removed', 'links revoked', 'access revoked']);

it('does not revive an expired project session through a gallery or invoice link', function (string $narrowKind) {
    Bus::fake();
    $links = shownLinks();
    StudioSettings::query()->first()->update(['portal_payment_status_enabled' => true, 'tax_number' => '22/123/45678']);
    Cache::store('redis')->flush();

    $gallery = Gallery::factory()->for($links['case'], 'case')->create();
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => GallerySet::where('gallery_id', $gallery->id)->first()->id,
        'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg',
    ]);
    $gallery->fresh()->publish();

    $plan = PaymentPlan::factory()->for($links['case'], 'case')->create(['total' => 100_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100_000, 'due_on' => now()->addDays(90)->toDateString()]);
    $invoice = app(IssueInvoice::class)($installment)->fresh();

    openLink($links['url']);
    $expiredLink = ClientDeepLink::query()->sole();
    $this->flushHeaders();
    $this->travel(70)->days();

    $narrowUrl = $narrowKind === 'gallery'
        ? app(IssueClientDeepLink::class)($links['contact'], $links['case'], DeepLinkTarget::Gallery, $gallery->public_id)->url
        : app(IssueClientDeepLink::class)($links['contact'], $links['case'], DeepLinkTarget::Invoice, $invoice->public_id)->url;
    $narrowPath = $narrowKind === 'gallery'
        ? "/galerien/{$gallery->public_id}"
        : "/projekte/{$links['case']->public_id}/zahlungen/{$invoice->public_id}";

    openLink($narrowUrl)->assertStatus(409)->assertHeader('X-Inertia-Location', $narrowPath);
    $this->flushHeaders();

    $this->get($narrowPath)->assertOk();

    if ($narrowKind === 'gallery') {
        $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/a.jpg'])->assertRedirect();
        expect(GalleryList::query()->where('contact_id', $links['contact']->id)->count())->toBe(1);
    } else {
        $this->get("/projekte/{$links['case']->public_id}/zahlungen")->assertOk();
    }

    foreach ($links['writes'] as [$method, $path, $payload]) {
        $this->{$method}($path, $payload)->assertRedirect('/link/abgelaufen');
    }

    expect(session('portal_renew_link'))->toBe($expiredLink->id);

    $this->withHeader('X-Inertia', 'true')
        ->post($links['writes'][4][1], $links['writes'][4][2])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/link/abgelaufen');

    $this->withHeader('X-Inertia', 'true')->get('/link/abgelaufen')
        ->assertOk()
        ->assertJsonPath('component', 'DeepLinkExpired')
        ->assertJsonPath('props.maskedEmail', 'an…@beispiel.de');

    untouched($links);
})->with(['gallery', 'invoice']);

/** Full portal action setup for testing every write/binding endpoint reachable from a mail link. */
function fullPortalActions(bool $portalVisible = true, bool $booked = false): array
{
    Storage::fake('documents');
    Notification::fake();
    Bus::fake();
    StudioSettings::query()->first()->update([
        'portal_accept_quotes_enabled' => true,
        'portal_sign_contracts_enabled' => true,
        'portal_offers_enabled' => true,
        'portal_messaging_mode' => 'any',
        'portal_payment_status_enabled' => true,
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
        'tax_number' => '22/123/45678',
    ]);
    Cache::store('redis')->flush();

    [$contact, $case] = linkedCase(
        ['portal_visible' => $portalVisible],
        ['email' => 'anna@beispiel.de', 'street' => 'Gartenweg 4', 'postcode' => '22765', 'city' => 'Hamburg'],
    );
    $shoot = Shoot::factory()->for($case, 'case')->create([
        'date' => '2026-08-10',
        'venue_name' => 'Alter Ort',
        'venue_city' => 'Hamburg',
        'is_primary' => true,
    ]);
    $lead = Lead::factory()->for($case, 'case')->create(['inquiry_text' => 'Alter Text']);
    if ($booked) {
        markBooked($case);
    }

    $package = Package::factory()->create([
        'portal_offered' => true,
        'portal_requires_date' => false,
        'project_type_key' => $case->type->key,
    ]);
    $thread = app(StartThread::class)($case, $contact, 'Frage', 'Hallo');
    Notification::fake();

    $plan = PaymentPlan::factory()->for($case, 'case')->create(['total' => 100_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 100_000,
        'due_on' => now()->addDays(90)->toDateString(),
    ]);
    $invoice = app(IssueInvoice::class)($installment)->fresh();
    Bus::fake();

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'lists_enabled' => true,
        'comments_enabled' => true,
    ]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => GallerySet::where('gallery_id', $gallery->id)->first()->id,
        'key' => 'galleries/g/pic.jpg',
        'filename' => 'pic.jpg',
    ]);
    $gallery->fresh()->publish();
    $list = GalleryList::create(['gallery_id' => $gallery->id, 'contact_id' => $contact->id, 'name' => 'Eltern']);

    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;

    return compact('contact', 'case', 'shoot', 'lead', 'package', 'thread', 'plan', 'installment', 'invoice', 'gallery', 'list', 'url');
}

it('rejects every writing and binding action on a visible portal after the mail link expires', function () {
    $ctx = fullPortalActions(portalVisible: true);
    $stripe = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]);
    ApiRequestor::setHttpClient($stripe);

    openLink($ctx['url']);
    $link = ClientDeepLink::query()->sole();
    $this->flushHeaders();
    $this->travel(70)->days();

    $caseId = $ctx['case']->public_id;
    $galleryId = $ctx['gallery']->public_id;
    $listId = $ctx['list']->public_id;

    $inertiaWrites = [
        ['patch', "/projekte/{$caseId}/angaben", ['date' => '2026-09-01', 'venue_name' => 'Neu', 'venue_city' => 'Berlin', 'inquiry_text' => 'Neu']],
        ['post', "/leistungen/{$ctx['package']->public_id}/anfragen", ['text' => 'Bitte']],
        ['post', '/nachrichten', ['subject' => 'Neu', 'body' => 'Hallo', 'project' => $caseId]],
        ['post', "/nachrichten/{$ctx['thread']->public_id}", ['body' => 'Antwort']],
        ['post', "/projekte/{$caseId}/zahlungen/{$ctx['installment']->public_id}/jetzt-zahlen", []],
        ['post', "/galerien/{$galleryId}/eure-auswahl/listen", ['name' => 'Neu']],
        ['patch', "/galerien/{$galleryId}/eure-auswahl/listen/{$listId}", ['name' => 'Geaendert']],
        ['delete', "/galerien/{$galleryId}/eure-auswahl/listen/{$listId}", []],
        ['post', "/galerien/{$galleryId}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/pic.jpg']],
        ['post', "/galerien/{$galleryId}/eure-auswahl/listen/album/senden", []],
        ['post', "/galerien/{$galleryId}/download/pin", ['pin' => '1234']],
        ['post', "/galerien/{$galleryId}/download/vorbereiten", ['size' => 'web']],
        ['post', "/galerien/{$galleryId}/download/email", ['email' => 'anna@beispiel.de']],
    ];

    foreach ($inertiaWrites as [$method, $path, $payload]) {
        $this->withHeader('X-Inertia', 'true')->{$method}($path, $payload)
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', '/link/abgelaufen');
    }

    $this->flushHeaders();

    $jsonWrites = [
        ["/galerien/{$galleryId}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/pic.jpg', 'on' => true]],
        ["/galerien/{$galleryId}/favorit", ['key' => 'galleries/g/pic.jpg']],
        ["/galerien/{$galleryId}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Schoen']],
        ["/galerien/{$galleryId}/ausblenden", ['key' => 'galleries/g/pic.jpg']],
        ["/galerien/{$galleryId}/privat", ['keys' => ['galleries/g/pic.jpg'], 'private' => true]],
    ];

    foreach ($jsonWrites as [$path, $payload]) {
        $this->postJson($path, $payload)
            ->assertStatus(403)
            ->assertExactJson([
                'message' => __('portal.link_dead'),
                'redirect' => '/link/abgelaufen',
            ]);
    }

    expect(session('portal_renew_link'))->toBe($link->id)
        ->and($ctx['shoot']->fresh()->venue_name)->toBe('Alter Ort')
        ->and($ctx['lead']->fresh()->inquiry_text)->toBe('Alter Text')
        ->and(ClientCase::count())->toBe(1)
        ->and(Thread::count())->toBe(1)
        ->and(Message::count())->toBe(1)
        ->and($stripe->requests)->toBe([])
        ->and(GalleryList::count())->toBe(1)
        ->and($ctx['list']->fresh()->name)->toBe('Eltern')
        ->and(AssetFavorite::count())->toBe(0)
        ->and(AssetComment::count())->toBe(0)
        ->and(AssetHide::count())->toBe(0)
        ->and(PrivateAsset::count())->toBe(0)
        ->and(ZipBuild::count())->toBe(0)
        ->and(GalleryGuest::count())->toBe(0);

    Notification::assertNothingSent();
    Bus::assertNothingDispatched();
});

it('rejects service requests, thread replies and gallery writes after expiry on a hidden portal too', function () {
    $ctx = fullPortalActions(portalVisible: false);
    linkedQuote($ctx['case']);
    $link = ClientDeepLink::query()->sole();

    openLink($ctx['url']);
    $this->flushHeaders();
    $this->travel(70)->days();

    $this->withHeader('X-Inertia', 'true')
        ->post("/leistungen/{$ctx['package']->public_id}/anfragen", ['text' => 'Bitte'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/link/abgelaufen');

    $this->withHeader('X-Inertia', 'true')
        ->post("/nachrichten/{$ctx['thread']->public_id}", ['body' => 'Antwort'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/link/abgelaufen');

    $this->flushHeaders();

    $this->postJson("/link/{$link->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertStatus(403)
        ->assertExactJson(['message' => __('portal.link_dead'), 'redirect' => '/link/abgelaufen']);

    $this->postJson("/galerien/{$ctx['gallery']->public_id}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Hi'])
        ->assertStatus(403)
        ->assertExactJson(['message' => __('portal.link_dead'), 'redirect' => '/link/abgelaufen']);

    expect(ClientCase::count())->toBe(1)
        ->and(Message::count())->toBe(1)
        ->and(AssetComment::count())->toBe(0);
    Notification::assertNothingSent();
});

it('rejects expired narrow gallery and invoice links and old invoice links past age limit', function () {
    $ctx = fullPortalActions(portalVisible: true);
    $stripe = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]);
    ApiRequestor::setHttpClient($stripe);

    $galleryUrl = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Gallery, $ctx['gallery']->public_id)->url;
    openLink($galleryUrl);
    $this->flushHeaders();
    $this->travel(40)->days();

    $this->postJson("/galerien/{$ctx['gallery']->public_id}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Spaet'])
        ->assertStatus(403)
        ->assertJsonPath('redirect', '/link/abgelaufen');
    $this->get("/galerien/{$ctx['gallery']->public_id}")->assertOk();
    expect(AssetComment::count())->toBe(0);

    // Invoice link past studio age limit (portal_invoice_link_days = 7) but before expires_at (30 days).
    $this->flushSession();
    app('auth')->forgetGuards();
    $invoiceUrl = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Invoice, $ctx['invoice']->public_id)->url;
    openLink($invoiceUrl);
    $this->flushHeaders();
    $this->travel(8)->days();

    $invoicePath = "/projekte/{$ctx['case']->public_id}/zahlungen/{$ctx['invoice']->public_id}";
    $this->get($invoicePath)->assertOk();
    $this->withHeader('X-Inertia', 'true')
        ->post("/projekte/{$ctx['case']->public_id}/zahlungen/{$ctx['installment']->public_id}/jetzt-zahlen")
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/anmelden?ziel='.rawurlencode($invoicePath));
    $this->assertGuest('portal');
    expect($stripe->requests)->toBe([]);
});

it('does not lock out a self-authenticated contact across details, services, messages, gallery and checkout', function () {
    $ctx = fullPortalActions(portalVisible: true);
    $stripe = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]);
    ApiRequestor::setHttpClient($stripe);

    $this->actingAs($ctx['contact'], 'portal')->withSession(['portal_session_started_at' => now()->timestamp]);
    openLink($ctx['url']);
    $this->flushHeaders();
    $this->travel(70)->days();

    $caseId = $ctx['case']->public_id;
    $galleryId = $ctx['gallery']->public_id;

    $this->patch("/projekte/{$caseId}/angaben", ['date' => '2026-09-01', 'venue_name' => 'Neu', 'venue_city' => 'Berlin', 'inquiry_text' => 'Neu'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->post("/leistungen/{$ctx['package']->public_id}/anfragen", ['text' => 'Gerne'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->post("/nachrichten/{$ctx['thread']->public_id}", ['body' => 'Antwort'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->postJson("/galerien/{$galleryId}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Super'])
        ->assertCreated();
    $this->post("/projekte/{$caseId}/zahlungen/{$ctx['installment']->public_id}/jetzt-zahlen")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

    expect($ctx['shoot']->fresh()->venue_name)->toBe('Neu')
        ->and(ClientCase::count())->toBe(2)
        ->and(AssetComment::count())->toBe(1)
        ->and(count($stripe->requests))->toBe(1);
});

it('keeps valid mail links working for details, services, messages, gallery and checkout', function () {
    $ctx = fullPortalActions(portalVisible: true);
    $stripe = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_2', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_2', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]);
    ApiRequestor::setHttpClient($stripe);

    openLink($ctx['url']);
    $this->flushHeaders();

    $caseId = $ctx['case']->public_id;
    $galleryId = $ctx['gallery']->public_id;

    $this->patch("/projekte/{$caseId}/angaben", ['date' => '2026-09-01', 'venue_name' => 'Neu', 'venue_city' => 'Berlin', 'inquiry_text' => 'Neu'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->post("/leistungen/{$ctx['package']->public_id}/anfragen", ['text' => 'Gerne'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->post("/nachrichten/{$ctx['thread']->public_id}", ['body' => 'Antwort'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->postJson("/galerien/{$galleryId}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Super'])
        ->assertCreated();
    $this->post("/projekte/{$caseId}/zahlungen/{$ctx['installment']->public_id}/jetzt-zahlen")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_2');

    expect($ctx['shoot']->fresh()->venue_name)->toBe('Neu')
        ->and(ClientCase::count())->toBe(2)
        ->and(AssetComment::count())->toBe(1)
        ->and(count($stripe->requests))->toBe(1);
});

it('blocks all writes including passwordless gallery actions when a person is removed or revoked', function (string $reason) {
    $ctx = fullPortalActions(portalVisible: true);
    $stripe = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_3', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_3', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]);
    ApiRequestor::setHttpClient($stripe);

    $galleryId = $ctx['gallery']->public_id;
    $caseId = $ctx['case']->public_id;

    $actions = [
        ['patch', "/projekte/{$caseId}/angaben", ['date' => '2026-09-01', 'venue_name' => 'Neu', 'venue_city' => 'Berlin', 'inquiry_text' => 'Neu'], false],
        ['post', "/leistungen/{$ctx['package']->public_id}/anfragen", ['text' => 'Bitte'], false],
        ['post', "/nachrichten/{$ctx['thread']->public_id}", ['body' => 'Antwort'], false],
        ['post', "/projekte/{$caseId}/zahlungen/{$ctx['installment']->public_id}/jetzt-zahlen", [], false],
        ['post', "/galerien/{$galleryId}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Kommentar'], true],
        ['post', "/galerien/{$galleryId}/favorit", ['key' => 'galleries/g/pic.jpg'], true],
        ['post', "/galerien/{$galleryId}/ausblenden", ['key' => 'galleries/g/pic.jpg'], true],
        ['post', "/galerien/{$galleryId}/privat", ['keys' => ['galleries/g/pic.jpg'], 'private' => true], true],
        ['post', "/galerien/{$galleryId}/download/vorbereiten", ['size' => 'web'], false],
    ];

    foreach ($actions as [$method, $path, $payload, $json]) {
        // Re-open fresh session before each trigger, then apply removal/revocation so every route is tested against an active session.
        if (! $ctx['case']->contacts()->whereKey($ctx['contact']->id)->exists()) {
            $ctx['case']->attachContact($ctx['contact'], CaseContactRole::Primary);
        }
        $ctx['contact']->forceFill(['portal_access_revoked_at' => null])->save();
        ClientDeepLink::query()->update(['revoked_at' => null]);

        openLink($ctx['url']);
        $this->flushHeaders();

        match ($reason) {
            'removed' => $ctx['case']->contacts()->detach($ctx['contact']->id),
            'links revoked' => ClientDeepLink::query()->update(['revoked_at' => now()]),
            'access revoked' => $ctx['contact']->revokePortalAccess(),
        };

        $response = $json ? $this->postJson($path, $payload) : $this->{$method}($path, $payload);
        expect($response->status())->toBeIn([302, 401, 404, 409]);
        $this->assertGuest('portal');
    }

    expect($ctx['shoot']->fresh()->venue_name)->toBe('Alter Ort')
        ->and(ClientCase::count())->toBe(1)
        ->and(Message::count())->toBe(1)
        ->and($stripe->requests)->toBe([])
        ->and(AssetComment::count())->toBe(0)
        ->and(AssetFavorite::count())->toBe(0)
        ->and(AssetHide::count())->toBe(0)
        ->and(PrivateAsset::count())->toBe(0)
        ->and(ZipBuild::count())->toBe(0);
    Notification::assertNothingSent();
    Bus::assertNothingDispatched();
})->with(['removed', 'links revoked', 'access revoked']);

it('keeps reading and logout working in an expired deep-link session', function () {
    $ctx = fullPortalActions(portalVisible: true);
    linkedQuote($ctx['case']);
    renderedContract($ctx['case']);

    openLink($ctx['url']);
    $this->flushHeaders();
    $this->travel(70)->days();

    $caseId = $ctx['case']->public_id;
    $galleryId = $ctx['gallery']->public_id;

    $this->get("/projekte/{$caseId}")->assertOk();
    $this->get("/projekte/{$caseId}/angebot")->assertOk();
    $this->get("/projekte/{$caseId}/vertrag")->assertOk();
    $this->get("/projekte/{$caseId}/zahlungen")->assertOk();
    $this->get("/projekte/{$caseId}/zahlungen/{$ctx['invoice']->public_id}")->assertOk();
    $this->get("/leistungen/{$ctx['package']->public_id}")->assertOk();
    $this->get('/nachrichten')->assertOk();
    $this->get("/galerien/{$galleryId}")->assertOk();
    $this->getJson("/galerien/{$galleryId}/beteiligung")->assertOk();
    $this->get("/galerien/{$galleryId}/download")->assertOk();

    $this->post('/abmelden')->assertRedirect('/anmelden');
    $this->assertGuest('portal');
});

it('allows gallery password sign-in when a portal session is revoked or expired on a hidden project', function () {
    $ctx = fullPortalActions(portalVisible: false);
    $ctx['gallery']->fresh()->rotateViewPassword('geheim123');
    $galleryId = $ctx['gallery']->public_id;

    // 1) Revoked portal session can still enter the gallery's guest view password.
    openLink($ctx['url']);
    $this->flushHeaders();
    $ctx['contact']->revokePortalAccess();

    $this->post("/galerien/{$galleryId}/passwort", ['password' => 'geheim123'])
        ->assertRedirect("/galerien/{$galleryId}");
    $this->assertGuest('portal');
    expect($this->get("/galerien/{$galleryId}")->viewData('page')['props']['unlocked'])->toBeTrue();

    // 2) Expired deep-link session on a hidden project can unlock read access with the gallery password, while writes stay blocked.
    $this->flushSession();
    app('auth')->forgetGuards();
    $ctx['contact']->forceFill(['portal_access_revoked_at' => null])->save();
    $url = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Quote)->url;
    openLink($url);
    $this->flushHeaders();
    $this->travel(70)->days();

    expect($this->get("/galerien/{$galleryId}")->viewData('page')['props']['unlocked'])->toBeFalse();

    $this->post("/galerien/{$galleryId}/passwort", ['password' => 'geheim123'])
        ->assertRedirect("/galerien/{$galleryId}");
    expect($this->get("/galerien/{$galleryId}")->viewData('page')['props']['unlocked'])->toBeTrue();

    $this->postJson("/galerien/{$galleryId}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Nope'])
        ->assertStatus(403)
        ->assertJsonPath('redirect', '/link/abgelaufen');
    expect(AssetComment::count())->toBe(0);
});

it('allows reaching /anmelden from an expired deep-link session and ends stale sessions on old invoice link redeem', function () {
    $ctx = fullPortalActions(portalVisible: true);
    openLink($ctx['url']);
    $this->flushHeaders();
    $this->travel(70)->days();

    // Clicking "Anmelden" from /link/abgelaufen must render the login page instead of bouncing via guest:portal.
    $this->get('/anmelden')->assertOk();
    $this->assertGuest('portal');

    // Re-open expired session and verify POST /anmelden also works.
    $freshUrl = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Quote)->url;
    openLink($freshUrl);
    $this->flushHeaders();
    $this->travel(70)->days();
    $this->post('/anmelden', ['email' => $ctx['contact']->email])->assertRedirect();
    $this->assertGuest('portal');

    // Redeeming a too-old invoice link while holding a deep-link session must end the session so /anmelden opens.
    $activeProjectUrl = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Quote)->url;
    $invoiceUrl = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Invoice, $ctx['invoice']->public_id)->url;
    openLink($activeProjectUrl);
    $this->flushHeaders();
    $this->travel(8)->days();

    $invoicePath = "/projekte/{$ctx['case']->public_id}/zahlungen/{$ctx['invoice']->public_id}";
    openLink($invoiceUrl)
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/anmelden?ziel='.rawurlencode($invoicePath));
    $this->assertGuest('portal');
    $this->flushHeaders();
    $this->get('/anmelden?ziel='.rawurlencode($invoicePath))->assertOk();
});

it('keeps share links, unsubscribe and re-issued narrow links working and rejects account writes cleanly', function () {
    $ctx = fullPortalActions(portalVisible: true);
    $quote = linkedQuote($ctx['case']);
    $galleryId = $ctx['gallery']->public_id;

    // #6: narrow gallery session does not block unrelated share or unsubscribe links.
    $galleryUrl = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Gallery, $galleryId)->url;
    openLink($galleryUrl);
    $this->flushHeaders();
    $this->get("/angebot/{$quote->share_token}/teilen")->assertOk();
    $this->get("/abmelden/{$ctx['contact']->public_id}")->assertOk();

    // #8: PATCH /einstellungen from a deep-link session returns Inertia 409 / JSON 401.
    $this->flushSession();
    app('auth')->forgetGuards();
    openLink($ctx['url']);
    $this->flushHeaders();
    $this->withHeader('X-Inertia', 'true')
        ->patch('/einstellungen', ['name' => 'Neu', 'email' => $ctx['contact']->email])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/anmelden?ziel='.rawurlencode('/einstellungen'));
    $this->assertGuest('portal');

    // #7: revoked narrow link in portal_narrow_links is replaced by a newly issued link with the same expires_at.
    openLink($ctx['url']);
    $this->flushHeaders();
    $this->travel(70)->days();
    $firstNarrow = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Gallery, $galleryId);
    $firstRow = ClientDeepLink::query()->latest('id')->first();
    openLink($firstNarrow->url);
    $firstRow->forceFill(['revoked_at' => now()])->save();

    $secondNarrow = app(IssueClientDeepLink::class)($ctx['contact'], $ctx['case'], DeepLinkTarget::Gallery, $galleryId);
    $secondRow = ClientDeepLink::query()->latest('id')->first();
    $secondRow->forceFill(['expires_at' => $firstRow->expires_at])->save();
    openLink($secondNarrow->url);
    $this->flushHeaders();

    $this->postJson("/galerien/{$galleryId}/kommentar", ['key' => 'galleries/g/pic.jpg', 'body' => 'Klappt'])
        ->assertCreated();
    expect(AssetComment::count())->toBe(1);
});
