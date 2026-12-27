<?php

use App\Crm\Models\Contact;
use App\Models\User;
use App\Support\LiveUpdate;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Cookie;

uses(RefreshDatabase::class);

/** @return array<string, Cookie> */
function mercureCookies($response): array
{
    return collect($response->headers->getCookies())
        ->filter(fn (Cookie $cookie) => in_array($cookie->getName(), LiveUpdate::COOKIES, true))
        ->keyBy(fn (Cookie $cookie) => $cookie->getName())
        ->all();
}

it('expires all Mercure subscriber cookies on path /.well-known/mercure when staff logs out', function () {
    useSurface(Surface::ADMIN);
    $user = User::factory()->withMfa()->create();

    $response = $this->actingAs($user, 'staff')->post('/logout');

    $response->assertRedirect('/login');
    $cookies = mercureCookies($response);

    expect(array_keys($cookies))->toEqualCanonicalizing(LiveUpdate::COOKIES);

    foreach ($cookies as $cookie) {
        expect($cookie->getPath())->toBe('/.well-known/mercure')
            ->and($cookie->getExpiresTime())->toBeLessThan(now()->timestamp);
    }
});

it('expires all Mercure subscriber cookies on path /.well-known/mercure when a portal client logs out', function () {
    useSurface(Surface::PORTAL);
    $contact = Contact::factory()->create();

    $response = $this->actingAs($contact, 'portal')->post('/abmelden');

    $response->assertRedirect('/anmelden');
    $cookies = mercureCookies($response);

    expect(array_keys($cookies))->toEqualCanonicalizing(LiveUpdate::COOKIES);

    foreach ($cookies as $cookie) {
        expect($cookie->getPath())->toBe('/.well-known/mercure')
            ->and($cookie->getExpiresTime())->toBeLessThan(now()->timestamp);
    }
});

it('does not compute admin shared queries on portal requests even if a staff guard user was loaded', function () {
    $staff = User::factory()->withMfa()->create();
    $this->actingAs($staff, 'staff');

    useSurface(Surface::PORTAL);
    $page = $this->get('/anmelden')->assertOk()->viewData('page')['props'];

    expect($page['auth']['user'])->toBeNull()
        ->and($page['nav'])->toBeNull()
        ->and($page['letterEditor'])->toBeNull()
        ->and($page['recent'])->toBeNull()
        ->and($page['help'])->toBeNull()
        ->and($page['live'])->toBeNull();
});
