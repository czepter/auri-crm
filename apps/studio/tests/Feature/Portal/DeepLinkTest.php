<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Models\AuditLog;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
