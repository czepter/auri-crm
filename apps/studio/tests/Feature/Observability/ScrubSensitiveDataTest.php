<?php

use App\Support\Observability\ScrubSensitiveData;
use Sentry\Event;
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

it('redacts gallery pass query parameters, download tokens in paths and pin/code/guest_pass body fields', function () {
    $tokenA = str_repeat('a', 64);
    $tokenB = str_repeat('b', 64);

    $event = Event::createEvent();
    $event->setRequest([
        'url' => "https://studio.test/api/galleries/g1/download-mail/{$tokenA}?pass=view-secret&preview=prev-secret&guest_pass=guest-secret&bestaetigung=confirm-secret",
        'query_string' => 'pass=view-secret&preview=prev-secret&guest_pass=guest-secret&bestaetigung=confirm-secret',
        'data' => [
            'pin' => '4821',
            'code' => '654321',
            'guest_pass' => 'guest.token.sig',
            'size' => 'original',
        ],
    ]);

    $scrubbed = (new ScrubSensitiveData)($event)->getRequest();

    expect($scrubbed['url'])
        ->toContain('/download-mail/[Filtered]?')
        ->not->toContain($tokenA)
        ->not->toContain('view-secret')
        ->not->toContain('prev-secret')
        ->not->toContain('guest-secret')
        ->not->toContain('confirm-secret')
        ->and($scrubbed['query_string'])
        ->toBe('pass=[Filtered]&preview=[Filtered]&guest_pass=[Filtered]&bestaetigung=[Filtered]')
        ->and($scrubbed['data'])->toBe([
            'pin' => '[Filtered]',
            'code' => '[Filtered]',
            'guest_pass' => '[Filtered]',
            'size' => 'original',
        ]);

    $portalDownload = Event::createEvent();
    $portalDownload->setRequest([
        'url' => "https://galerie.studio.test/p/hochzeit/download/{$tokenB}",
    ]);

    expect((new ScrubSensitiveData)($portalDownload)->getRequest()['url'])
        ->toBe('https://galerie.studio.test/p/hochzeit/download/[Filtered]');
});
