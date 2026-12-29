<?php

use App\Support\Observability\ScrubSensitiveData;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\UserDataBag;

// F-11's acceptance criterion: a payload carrying a password, a recovery
// code or a signed URL is scrubbed before send, proven against the real
// `before_send` hook (config/sentry.php) rather than by inspection alone.
it('strips password, TOTP and recovery-code fields from the request body', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'url' => 'https://studio.test/login',
        'data' => [
            'password' => 'hunter2',
            'password_confirmation' => 'hunter2',
            'totp_code' => '123456',
            'recovery_code' => 'ABCD-1234',
            'token' => 'deep-link-token',
            'name' => 'Lena Meier',
        ],
    ]);

    $scrubbed = (new ScrubSensitiveData)($event);

    $data = $scrubbed->getRequest()['data'];

    expect($data['password'])->toBe('[Filtered]')
        ->and($data['password_confirmation'])->toBe('[Filtered]')
        ->and($data['totp_code'])->toBe('[Filtered]')
        ->and($data['recovery_code'])->toBe('[Filtered]')
        ->and($data['token'])->toBe('[Filtered]')
        ->and($data['name'])->toBe('Lena Meier');
});

it('strips the signature and expiry off a signed URL, in both the url and query string', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'url' => 'https://studio.test/gallery/download?expires=1999999999&signature=abcdef0123456789',
        'query_string' => 'expires=1999999999&signature=abcdef0123456789',
    ]);

    $scrubbed = (new ScrubSensitiveData)($event);
    $request = $scrubbed->getRequest();

    expect($request['url'])->not->toContain('abcdef0123456789')
        ->and($request['query_string'])->not->toContain('abcdef0123456789');
});

it('redacts the Authorization and Cookie headers', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'headers' => [
            'Authorization' => 'Bearer secret-token',
            'Cookie' => 'studio_admin_session=abc123',
            'X-Guest-Pass' => 'guest.abc.def.1.sig',
            'X-Download-Pass' => 'download.abc.1.1.sig',
            'Accept' => 'application/json',
        ],
    ]);

    $scrubbed = (new ScrubSensitiveData)($event);
    $headers = $scrubbed->getRequest()['headers'];

    expect($headers['Authorization'])->toBe('[Filtered]')
        ->and($headers['Cookie'])->toBe('[Filtered]')
        ->and($headers['X-Guest-Pass'])->toBe('[Filtered]')
        ->and($headers['X-Download-Pass'])->toBe('[Filtered]')
        ->and($headers['Accept'])->toBe('application/json');
});

it('redacts a client email address wherever it appears in the request body', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'data' => [
            'email' => 'lena@example.test',
            'notes' => 'not an address',
        ],
    ]);

    $scrubbed = (new ScrubSensitiveData)($event);

    expect($scrubbed->getRequest()['data']['email'])->toBe('[Filtered]')
        ->and($scrubbed->getRequest()['data']['notes'])->toBe('not an address');
});

it('redacts the user email set on the event', function () {
    $event = Event::createEvent();
    $event->setUser((new UserDataBag)->setEmail('lena@example.test'));

    $scrubbed = (new ScrubSensitiveData)($event);

    expect($scrubbed->getUser()->getEmail())->toBe('[Filtered]');
});

it('strips gallery access keys from url, referer, message, exception, breadcrumbs and transaction', function () {
    $key = 'k3yZ9Qw7xAb2';
    $event = Event::createEvent();
    $event->setRequest([
        'url' => "https://studio.test/api/galleries/abc/download-mail/{$key}?pass={$key}&x=1",
        'query_string' => "preview={$key}&bestaetigung={$key}&page=2",
        'headers' => [
            'Referer' => "https://galerie.test/g/abc?bestaetigung={$key}",
            'Accept' => ['application/json'],
        ],
    ]);
    $event->setMessage("GET /galerien/abc/download/mail/{$key} failed");
    $event->setTransaction("/galerien/abc/download/email/{$key}");
    $event->setExceptions([new ExceptionDataBag(new RuntimeException("timeout https://galerie.test/g/abc?preview={$key}"))]);
    $event->setBreadcrumb([(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', "https://galerie.test/g/abc?pass={$key}"))->withMetadata('url', "/download-mail/{$key}")]);

    $scrubbed = (new ScrubSensitiveData)($event);

    expect(json_encode([
        $scrubbed->getRequest(), $scrubbed->getMessage(), $scrubbed->getTransaction(),
        array_map(fn ($e) => $e->getValue(), $scrubbed->getExceptions()),
        array_map(fn ($c) => [$c->getMessage(), $c->getMetadata()], $scrubbed->getBreadcrumbs()),
    ]))->not->toContain($key)
        ->and($scrubbed->getRequest()['url'])->toContain('/api/galleries/abc/download-mail/[Filtered]')->toContain('x=1')
        ->and($scrubbed->getRequest()['query_string'])->toContain('page=2')
        ->and($scrubbed->getMessage())->toContain('failed');
});

it('redacts /download/{token} referers, percent-encoded and array query keys, code=, tags and contexts while keeping action subpaths', function () {
    $token = 'dlTok9876543210';
    $event = Event::createEvent();
    $event->setRequest([
        'url' => 'https://studio.test/galerien/abc/download/vorbereiten?%70ass=p1&pass%5B%5D=p2&code=c3&page=1',
        'query_string' => '%70review=prv1&%62estaetigung=bst1&pass[]=p4',
        'headers' => [
            'Referer' => "https://galerie.test/p/hochzeit/download/{$token}",
        ],
    ]);
    $event->setTags(['referer' => "https://galerie.test/p/hochzeit/download/{$token}/"]);
    $event->setContext('gallery', ['url' => "https://galerie.test/p/s?%70ass={$token}", 'token' => 'secret-ctx-tok']);

    $scrubbed = (new ScrubSensitiveData)($event);
    $serialized = json_encode([
        $scrubbed->getRequest(),
        $scrubbed->getTags(),
        $scrubbed->getContexts(),
    ]);

    expect($serialized)
        ->not->toContain($token)
        ->not->toContain('p1')
        ->not->toContain('p2')
        ->not->toContain('c3')
        ->not->toContain('prv1')
        ->not->toContain('bst1')
        ->not->toContain('p4')
        ->not->toContain('secret-ctx-tok')
        ->and($scrubbed->getRequest()['url'])->toContain('/galerien/abc/download/vorbereiten')->toContain('page=1')
        ->and($scrubbed->getRequest()['headers']['Referer'])->toBe('https://galerie.test/p/hochzeit/download/[Filtered]')
        ->and($scrubbed->getTags()['referer'])->toBe('https://galerie.test/p/hochzeit/download/[Filtered]/');
});

it('N-6 and B-6: redacts guest email token, portal/staff path tokens, and gallery credential fields', function () {
    $secret = 's3cr3tTokXYZ789';
    $event = Event::createEvent();
    $event->setRequest([
        'url' => "https://portal.test/galerien/gal1/gast/email/{$secret}",
        'data' => [
            'pin' => '4821',
            'code' => '918273',
            'guest_pass' => 'gp-secret-1',
            'pass' => 'vp-secret-2',
            'view_password' => 'vw-secret-3',
            'download_pin' => '7391',
            'safe' => 'ok',
        ],
        'headers' => [
            'Referer' => "https://portal.test/angebot/{$secret}/teilen",
        ],
    ]);
    $event->setTags([
        'zugang' => "https://portal.test/zugang/{$secret}",
        'fragebogen' => "https://portal.test/fragebogen/{$secret}",
        'einladung' => "https://admin.test/einladung/{$secret}",
        'reset' => "https://admin.test/passwort/neu/{$secret}",
        'email_portal' => "https://portal.test/e-mail-bestaetigen/{$secret}",
        'email_profil' => "https://admin.test/profil/e-mail-bestaetigen/{$secret}",
        'ics' => "https://admin.test/kalender/{$secret}/shootings.ics",
    ]);

    $scrubbed = (new ScrubSensitiveData)($event);
    $data = $scrubbed->getRequest()['data'];
    $tags = $scrubbed->getTags();

    expect($data['pin'])->toBe('[Filtered]')
        ->and($data['code'])->toBe('[Filtered]')
        ->and($data['guest_pass'])->toBe('[Filtered]')
        ->and($data['pass'])->toBe('[Filtered]')
        ->and($data['view_password'])->toBe('[Filtered]')
        ->and($data['download_pin'])->toBe('[Filtered]')
        ->and($data['safe'])->toBe('ok')
        ->and($scrubbed->getRequest()['url'])->toBe('https://portal.test/galerien/gal1/gast/email/[Filtered]')
        ->and($scrubbed->getRequest()['headers']['Referer'])->toBe('https://portal.test/angebot/[Filtered]/teilen')
        ->and($tags['zugang'])->toBe('https://portal.test/zugang/[Filtered]')
        ->and($tags['fragebogen'])->toBe('https://portal.test/fragebogen/[Filtered]')
        ->and($tags['einladung'])->toBe('https://admin.test/einladung/[Filtered]')
        ->and($tags['reset'])->toBe('https://admin.test/passwort/neu/[Filtered]')
        ->and($tags['email_portal'])->toBe('https://portal.test/e-mail-bestaetigen/[Filtered]')
        ->and($tags['email_profil'])->toBe('https://admin.test/profil/e-mail-bestaetigen/[Filtered]')
        ->and($tags['ics'])->toBe('https://admin.test/kalender/[Filtered]/shootings.ics');
});
