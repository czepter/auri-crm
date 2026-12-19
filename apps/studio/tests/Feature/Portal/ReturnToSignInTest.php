<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\User;
use App\Portal\Models\ClientAccess;
use App\Portal\Notifications\ClientAccessLink;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    RateLimiter::clear('portal-link-email:lena@example.test');
    RateLimiter::clear('portal-link-ip:127.0.0.1');
});

function deadLink(Contact $contact, array $overrides = []): string
{
    $token = 'raw-'.bin2hex(random_bytes(8));

    ClientAccess::query()->forceCreate([
        'contact_id' => $contact->id,
        'token_hash' => ClientAccess::hash($token),
        'expires_at' => now()->subMinute(),
        ...$overrides,
    ]);

    return $token;
}

/** The URL the one ClientAccessLink sent so far carries. */
function sentLinkUrl(Contact $contact): string
{
    $url = null;

    Notification::assertSentOnDemand(ClientAccessLink::class, function (ClientAccessLink $notification) use ($contact, &$url) {
        $url = $notification->toMail($contact)->actionUrl;

        return true;
    });

    return $url;
}

it('sends a signed-out visitor to the sign-in with the page they wanted', function () {
    $project = ClientCase::factory()->create(['portal_visible' => true]);

    $this->get("/projekte/{$project->public_id}")
        ->assertRedirect('/anmelden?ziel='.rawurlencode("/projekte/{$project->public_id}"));
});

it('carries the target from the sign-in form into the link and lands there', function () {
    Notification::fake();
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);

    $this->post('/anmelden', ['email' => 'lena@example.test', 'ziel' => '/galerien/g1']);

    $url = sentLinkUrl($contact);
    expect($url)->toEndWith('?ziel=%2Fgalerien%2Fg1');

    $this->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))->assertRedirect('/galerien/g1');
    expect(auth('portal')->id())->toBe($contact->id);
});

it('lands on the start page without a target or with a foreign one', function (?string $ziel) {
    $contact = Contact::factory()->create();
    $token = 'raw-'.bin2hex(random_bytes(8));
    ClientAccess::create(['contact_id' => $contact->id, 'token_hash' => ClientAccess::hash($token), 'expires_at' => now()->addMinutes(15)]);

    $this->get("/zugang/{$token}".($ziel === null ? '' : '?ziel='.rawurlencode($ziel)))->assertRedirect('/');
})->with([null, 'https://evil.test/', '//evil.test', '/\\evil.test']);

it('keeps a foreign target out of the link it sends', function () {
    Notification::fake();
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);

    $this->post('/anmelden', ['email' => 'lena@example.test', 'ziel' => '//evil.test']);

    expect(sentLinkUrl($contact))->not->toContain('ziel');
});

it('sends a signed-in client straight to the target', function () {
    $contact = Contact::factory()->create();

    $this->actingAs($contact, 'portal')->get('/anmelden?ziel=%2Fgalerien%2Fg1')->assertRedirect('/galerien/g1');
    $this->actingAs($contact, 'portal')->get('/anmelden?ziel=%2F%2Fevil.test')->assertRedirect('/');
});

it('offers a new link for a dead one without asking for the address', function () {
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $token = deadLink($contact);

    $this->get("/zugang/{$token}?ziel=%2Fgalerien%2Fg1")->assertRedirect('/anmelden?ziel=%2Fgalerien%2Fg1');

    $props = $this->get('/anmelden?ziel=%2Fgalerien%2Fg1')->assertOk()->viewData('page')['props'];

    expect($props['renewToken'])->toBe($token)
        ->and($props['returnTo'])->toBe('/galerien/g1');
});

it('mails the renewed link to the dead link\'s owner and keeps the target', function () {
    Notification::fake();
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $token = deadLink($contact, ['consumed_at' => now()->subMinutes(5), 'expires_at' => now()->addMinutes(5)]);

    $this->post("/zugang/{$token}/neu", ['ziel' => '/galerien/g1'])
        ->assertRedirect('/anmelden?ziel=%2Fgalerien%2Fg1')
        ->assertSessionHas('status', __('portal.link_renewed'));

    expect(sentLinkUrl($contact))->toEndWith('?ziel=%2Fgalerien%2Fg1')
        ->and(ClientAccess::query()->live()->where('contact_id', $contact->id)->count())->toBe(1);
});

it('answers an unknown or preview token exactly as a real one, and sends nothing', function () {
    Notification::fake();
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $real = $this->post('/zugang/'.deadLink($contact).'/neu');
    Notification::fake();

    $preview = deadLink($contact, ['preview_by_id' => User::factory()->create()->id]);
    $responses = [$this->post('/zugang/'.str_repeat('a', 64).'/neu'), $this->post("/zugang/{$preview}/neu")];

    foreach ($responses as $response) {
        expect($response->getStatusCode())->toBe($real->getStatusCode())
            ->and($response->headers->get('Location'))->toBe($real->headers->get('Location'));
    }
    Notification::assertNothingSent();
});

it('holds renewal to the address limit', function () {
    Notification::fake();
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $token = deadLink($contact);

    foreach (range(1, 7) as $ignored) {
        $this->post("/zugang/{$token}/neu");
    }

    expect(ClientAccess::query()->live()->count())->toBe(5);
});
