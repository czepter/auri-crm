<?php

use App\Engagement\Actions\IngestInboundMessage;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Support\InboundAddress;
use App\Engagement\Support\InboundMimeMessage;
use App\Privacy\Actions\EraseContactDsgvo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Header;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Query\WhereQuery;
use Webklex\PHPIMAP\Support\MessageCollection;

uses(RefreshDatabase::class);

// inboundThread(), withSecret() and inboundDomain() live in tests/Pest.php.

beforeEach(function () {
    config()->set('mail.inbound.domain', inboundDomain());
    config()->set('mail.inbound.authserv_id', null);
    Notification::fake();
});

/**
 * A raw message as an MTA would hand it over. CRLF throughout, because that
 * is what arrives on the wire and a parser tested only against LF is a
 * parser that works everywhere except production.
 */
function rawMail(array $headers = [], string $body = "Klingt gut!\r\n\r\nViele Grüße\r\nLena"): string
{
    $headers = array_merge([
        'Delivered-To' => 'catchall@'.inboundDomain(),
        'Authentication-Results' => 'mx.'.inboundDomain().'; spf=pass smtp.mailfrom=example.test; dkim=pass header.d=example.test; dmarc=pass header.from=example.test',
        'Message-ID' => '<abc-123@mail.example>',
        'From' => 'Lena Meier <lena@example.test>',
        'To' => 'hallo@'.inboundDomain(),
        'Subject' => 'Re: Ihre Hochzeit',
        'Content-Type' => 'text/plain; charset=UTF-8',
    ], $headers);

    $lines = [];
    foreach ($headers as $name => $value) {
        if ($value !== null) {
            $lines[] = "{$name}: {$value}";
        }
    }

    return implode("\r\n", $lines)."\r\n\r\n".$body;
}

it('flattens a raw message into what the ingest takes', function () {
    $parsed = InboundMimeMessage::fromRaw(rawMail());

    expect($parsed['message_id'])->toBe('<abc-123@mail.example>')
        ->and($parsed['from'])->toBe('lena@example.test')
        // Delivered-To wins over To:, because it names where the delivery
        // actually landed — which for a `t.` reply address is the point.
        ->and($parsed['to'])->toBe('catchall@'.inboundDomain())
        ->and($parsed['subject'])->toBe('Re: Ihre Hochzeit')
        ->and($parsed['body'])->toContain('Klingt gut!')
        ->and($parsed['spf'])->toBe('pass')
        ->and($parsed['dkim'])->toBe('pass')
        ->and($parsed['dmarc'])->toBe('pass');
});

it('takes the topmost Authentication-Results and ignores one the sender forged below it', function () {
    // The sender put a pass-everything header in the message they sent. Ours
    // was prepended by the receiving MTA, so it is the one above theirs.
    $raw = 'Delivered-To: catchall@'.inboundDomain()."\r\n"
        .'Authentication-Results: mx.'.inboundDomain()."; spf=fail; dkim=fail; dmarc=fail\r\n"
        ."Authentication-Results: totally.legit; spf=pass; dkim=pass; dmarc=pass\r\n"
        ."Message-ID: <forged@mail.example>\r\n"
        ."From: boese@example.test\r\n"
        ."Subject: Hallo\r\n\r\nText";

    $parsed = InboundMimeMessage::fromRaw($raw);

    expect($parsed['dmarc'])->toBe('fail')
        ->and($parsed['spf'])->toBe('fail');
});

it('trusts no verdict at all when the topmost header is not from the configured MTA', function () {
    config()->set('mail.inbound.authserv_id', 'mx.'.inboundDomain());

    $raw = rawMail(['Authentication-Results' => 'someone.else; spf=pass; dkim=pass; dmarc=pass']);
    $parsed = InboundMimeMessage::fromRaw($raw);

    // Null rather than pass: an unverifiable claim is not a passing check.
    expect($parsed['dmarc'])->toBeNull()
        ->and($parsed['spf'])->toBeNull();
});

it('takes the text part rather than the HTML one from a multipart message', function () {
    $raw = 'Delivered-To: catchall@'.inboundDomain()."\r\n"
        ."Message-ID: <multi@mail.example>\r\n"
        ."From: lena@example.test\r\n"
        ."Subject: Mehrteilig\r\n"
        ."MIME-Version: 1.0\r\n"
        ."Content-Type: multipart/alternative; boundary=\"grenze\"\r\n\r\n"
        ."--grenze\r\n"
        ."Content-Type: text/plain; charset=UTF-8\r\n\r\n"
        ."Nur der Text bitte.\r\n"
        ."--grenze\r\n"
        ."Content-Type: text/html; charset=UTF-8\r\n\r\n"
        ."<p>Nur der Text bitte.</p>\r\n"
        ."--grenze--\r\n";

    $parsed = InboundMimeMessage::fromRaw($raw);

    expect($parsed['body'])->toContain('Nur der Text bitte.')
        ->and($parsed['body'])->not->toContain('<p>');
});

it('decodes quoted-printable so umlauts survive the trip', function () {
    $raw = 'Delivered-To: catchall@'.inboundDomain()."\r\n"
        ."Message-ID: <qp@mail.example>\r\n"
        ."From: lena@example.test\r\n"
        ."Subject: Gr=?utf-8?Q?=C3=BC?=sse\r\n"
        ."Content-Type: text/plain; charset=UTF-8\r\n"
        ."Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        .'Sch=C3=B6ne Gr=C3=BC=C3=9Fe aus M=C3=BCnchen';

    expect(InboundMimeMessage::fromRaw($raw)['body'])->toContain('Schöne Grüße aus München');
});

// --- end to end, through the real routing -------------------------------

it('threads a real raw reply sent to a thread address', function () {
    $secret = withSecret();
    $thread = inboundThread();

    $raw = rawMail(['Delivered-To' => InboundAddress::forThread($thread, $secret)]);

    $row = app(IngestInboundMessage::class)(InboundMimeMessage::fromRaw($raw));

    expect($row->state)->toBe(InboundMessageState::Threaded)
        ->and($thread->messages()->sole()->body)->toContain('Klingt gut!');
});

it('quarantines a raw message whose DMARC our own MTA failed', function () {
    $secret = withSecret();
    $thread = inboundThread();

    $raw = rawMail([
        'Delivered-To' => InboundAddress::forThread($thread, $secret),
        'Authentication-Results' => 'mx.'.inboundDomain().'; spf=fail; dkim=fail; dmarc=fail',
    ]);

    $row = app(IngestInboundMessage::class)(InboundMimeMessage::fromRaw($raw));

    expect($row->state)->toBe(InboundMessageState::Quarantined)
        ->and($thread->messages()->count())->toBe(0);
});

it('ingests the same raw message twice as one', function () {
    $secret = withSecret();
    $thread = inboundThread();
    $raw = rawMail(['Delivered-To' => InboundAddress::forThread($thread, $secret)]);

    app(IngestInboundMessage::class)(InboundMimeMessage::fromRaw($raw));
    app(IngestInboundMessage::class)(InboundMimeMessage::fromRaw($raw));

    expect($thread->messages()->count())->toBe(1);
});

// --- poison messages and forged verdicts ---------------------------------

it('reads only the leading method=result of each resinfo', function () {
    $raw = rawMail(['Authentication-Results' => 'mx.'.inboundDomain().'; spf=pass smtp.mailfrom=dmarc=pass@x.test; dmarc=fail header.from=x.test']);

    expect(InboundMimeMessage::fromRaw($raw)['dmarc'])->toBe('fail');
});

it('files a delivery without a DMARC pass in triage instead of threading it', function () {
    $secret = withSecret();
    $thread = inboundThread();

    $raw = rawMail([
        'Delivered-To' => InboundAddress::forThread($thread, $secret),
        'Authentication-Results' => null,
    ]);

    $row = app(IngestInboundMessage::class)(InboundMimeMessage::fromRaw($raw));

    expect($row->state)->toBe(InboundMessageState::Triage)
        ->and($thread->messages()->count())->toBe(0);
});

it('marks a message that fails ingest as read so it leaves the window', function () {
    config()->set('mail.inbound.imap.host', 'imap.test');
    config()->set('mail.inbound.imap.username', 'u');

    $header = Mockery::mock(Header::class);
    $header->raw = rawMail();
    $message = Mockery::mock(Message::class);
    $message->shouldReceive('getHeader')->andReturn($header);
    $message->shouldReceive('getRawBody')->andReturn('Text');
    $message->shouldReceive('setFlag')->with('Seen')->once();

    $query = Mockery::mock(WhereQuery::class);
    $query->shouldReceive('unseen')->andReturnSelf();
    $query->shouldReceive('limit')->andReturnSelf();
    $query->shouldReceive('get')->andReturn(new MessageCollection([$message]));
    $folder = Mockery::mock(Folder::class);
    $folder->shouldReceive('query')->andReturn($query);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect');
    $client->shouldReceive('getFolder')->andReturn($folder);
    $manager = Mockery::mock(ClientManager::class);
    $manager->shouldReceive('make')->andReturn($client);
    app()->instance(ClientManager::class, $manager);

    $ingest = Mockery::mock(IngestInboundMessage::class);
    $ingest->shouldReceive('__invoke')->andThrow(new RuntimeException('boom'));
    app()->instance(IngestInboundMessage::class, $ingest);

    $this->artisan('mail:poll-inbound')->assertSuccessful();
});

it('extracts plain text from HTML-only mail without style, script or head leakage', function () {
    $secret = withSecret();
    $thread = inboundThread();

    $html = '<html><head><title>Hidden Title</title><style type="text/css">body { color: #333; } .sig { display: none; }</style><script>alert(1)</script></head>'
        .'<body><p>Hallo Studio,</p><p>wir freuen uns auf Samstag.<br>Viele Grüße<br>Lena</p></body></html>';

    $raw = rawMail([
        'Delivered-To' => InboundAddress::forThread($thread, $secret),
        'Content-Type' => 'text/html; charset=UTF-8',
    ], $html);

    $parsed = InboundMimeMessage::fromRaw($raw);

    expect($parsed['body'])->toContain('Hallo Studio,')
        ->and($parsed['body'])->toContain('wir freuen uns auf Samstag.')
        ->and($parsed['body'])->not->toContain('Hidden Title')
        ->and($parsed['body'])->not->toContain('color: #333')
        ->and($parsed['body'])->not->toContain('alert(1)');

    $row = app(IngestInboundMessage::class)($parsed);

    expect($row->state)->toBe(InboundMessageState::Threaded)
        ->and($thread->messages()->sole()->body)->toContain('wir freuen uns auf Samstag.');
});

it('keeps polling sibling messages when one message fails ingest', function () {
    config()->set('mail.inbound.imap.host', 'imap.test');
    config()->set('mail.inbound.imap.username', 'u');

    $secret = withSecret();
    $thread = inboundThread();

    $badHeader = Mockery::mock(Header::class);
    $badHeader->raw = 'Delivered-To: catchall@'.inboundDomain()."\r\nMessage-ID: <bad@mail.example>\r\nFrom: lena@example.test";
    $bad = Mockery::mock(Message::class);
    $bad->shouldReceive('getHeader')->andReturn($badHeader);
    $bad->shouldReceive('getRawBody')->andThrow(new RuntimeException('corrupt body'));
    $bad->shouldReceive('setFlag')->with('Seen')->once();

    $goodRaw = rawMail([
        'Delivered-To' => InboundAddress::forThread($thread, $secret),
        'Message-ID' => '<good@mail.example>',
    ], 'Zweite Nachricht kommt an.');
    [$goodHeaderText, $goodBodyText] = explode("\r\n\r\n", $goodRaw, 2);

    $goodHeader = Mockery::mock(Header::class);
    $goodHeader->raw = $goodHeaderText;
    $good = Mockery::mock(Message::class);
    $good->shouldReceive('getHeader')->andReturn($goodHeader);
    $good->shouldReceive('getRawBody')->andReturn($goodBodyText);
    $good->shouldReceive('setFlag')->with('Seen')->once();

    $query = Mockery::mock(WhereQuery::class);
    $query->shouldReceive('unseen')->andReturnSelf();
    $query->shouldReceive('limit')->andReturnSelf();
    $query->shouldReceive('get')->andReturn(new MessageCollection([$bad, $good]));
    $folder = Mockery::mock(Folder::class);
    $folder->shouldReceive('query')->andReturn($query);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect');
    $client->shouldReceive('getFolder')->andReturn($folder);
    $manager = Mockery::mock(ClientManager::class);
    $manager->shouldReceive('make')->andReturn($client);
    app()->instance(ClientManager::class, $manager);

    $this->artisan('mail:poll-inbound')->assertSuccessful();

    expect($thread->messages()->sole()->body)->toContain('Zweite Nachricht kommt an.');
});

it('recovers previously failed Seen HTML-only messages without duplicating ingested or id-less mails', function () {
    config()->set('mail.inbound.imap.host', 'imap.test');
    config()->set('mail.inbound.imap.username', 'u');

    $secret = withSecret();
    $thread = inboundThread();
    $to = InboundAddress::forThread($thread, $secret);

    $alreadyRaw = rawMail(['Delivered-To' => $to, 'Message-ID' => '<already@mail.example>'], 'Schon da.');
    app(IngestInboundMessage::class)(InboundMimeMessage::fromRaw($alreadyRaw));

    $missedRaw = rawMail([
        'Delivered-To' => $to,
        'Message-ID' => '<missed-html@mail.example>',
        'Content-Type' => 'text/html; charset=UTF-8',
    ], '<html><head><style>p{margin:0}</style></head><body><p>Nachgeholt.</p></body></html>');

    $noIdRaw = rawMail([
        'Delivered-To' => $to,
        'Message-ID' => null,
    ], 'Ohne Message-ID.');

    $wrap = function (string $raw): Message {
        [$h, $b] = explode("\r\n\r\n", $raw, 2);
        $header = Mockery::mock(Header::class);
        $header->raw = $h;
        $msg = Mockery::mock(Message::class);
        $msg->shouldReceive('getHeader')->andReturn($header);
        $msg->shouldReceive('getRawBody')->andReturn($b);

        return $msg;
    };

    $unseenQuery = Mockery::mock(WhereQuery::class);
    $unseenQuery->shouldReceive('unseen')->andReturnSelf();
    $unseenQuery->shouldReceive('limit')->andReturnSelf();
    $unseenQuery->shouldReceive('get')->andReturn(new MessageCollection([]));

    $seenQuery = Mockery::mock(WhereQuery::class);
    $seenQuery->shouldReceive('seen')->andReturnSelf();
    $seenQuery->shouldReceive('since')->andReturnSelf();
    $seenQuery->shouldReceive('setFetchOrderDesc')->twice()->andReturnSelf();
    $seenQuery->shouldReceive('limit')->andReturnSelf();
    $seenQuery->shouldReceive('get')->andReturn(new MessageCollection([
        $wrap($alreadyRaw),
        $wrap($missedRaw),
        $wrap($noIdRaw),
    ]));

    $folder = Mockery::mock(Folder::class);
    $folder->shouldReceive('query')->andReturn($unseenQuery, $seenQuery, $unseenQuery, $seenQuery);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect');
    $client->shouldReceive('getFolder')->andReturn($folder);
    $manager = Mockery::mock(ClientManager::class);
    $manager->shouldReceive('make')->andReturn($client);
    app()->instance(ClientManager::class, $manager);

    $this->artisan('mail:poll-inbound --recover-seen')->assertSuccessful();
    $this->artisan('mail:poll-inbound --recover-seen')->assertSuccessful();

    expect($thread->messages()->orderBy('id')->pluck('body')->all())
        ->toBe(['Schon da.', 'Nachgeholt.']);
});

it('does not file a DSGVO-erased mail again when it still sits in the mailbox', function () {
    config()->set('mail.inbound.imap.host', 'imap.test');
    config()->set('mail.inbound.imap.username', 'u');

    $secret = withSecret();
    $thread = inboundThread();
    $contact = $thread->participants()->sole()->contact;
    $raw = rawMail(['Delivered-To' => InboundAddress::forThread($thread, $secret), 'Message-ID' => '<erased@mail.example>'], 'Persönliches.');

    app(IngestInboundMessage::class)(InboundMimeMessage::fromRaw($raw));
    expect(InboundMessage::query()->count())->toBe(1);

    app(EraseContactDsgvo::class)($contact);
    expect(InboundMessage::query()->count())->toBe(0);

    [$h, $b] = explode("\r\n\r\n", $raw, 2);
    $header = Mockery::mock(Header::class);
    $header->raw = $h;
    $msg = Mockery::mock(Message::class);
    $msg->shouldReceive('getHeader')->andReturn($header);
    $msg->shouldReceive('getRawBody')->andReturn($b);
    $msg->shouldReceive('delete')->once();

    $unseenQuery = Mockery::mock(WhereQuery::class);
    $unseenQuery->shouldReceive('unseen')->andReturnSelf();
    $unseenQuery->shouldReceive('limit')->andReturnSelf();
    $unseenQuery->shouldReceive('get')->andReturn(new MessageCollection([]));

    $seenQuery = Mockery::mock(WhereQuery::class);
    $seenQuery->shouldReceive('seen')->andReturnSelf();
    $seenQuery->shouldReceive('since')->andReturnSelf();
    $seenQuery->shouldReceive('setFetchOrderDesc')->andReturnSelf();
    $seenQuery->shouldReceive('limit')->andReturnSelf();
    $seenQuery->shouldReceive('get')->andReturn(new MessageCollection([$msg]));

    $folder = Mockery::mock(Folder::class);
    $folder->shouldReceive('query')->andReturn($unseenQuery, $seenQuery);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect');
    $client->shouldReceive('getFolder')->andReturn($folder);
    $manager = Mockery::mock(ClientManager::class);
    $manager->shouldReceive('make')->andReturn($client);
    app()->instance(ClientManager::class, $manager);

    $this->artisan('mail:poll-inbound --recover-seen')->assertSuccessful();

    expect(InboundMessage::query()->count())->toBe(0);
});

it('refuses re-ingesting a DSGVO-erased mail through webhook replay and unseen IMAP polling', function () {
    config()->set('mail.inbound.imap.host', 'imap.test');
    config()->set('mail.inbound.imap.username', 'u');

    $secret = withSecret();
    $thread = inboundThread();
    $contact = $thread->participants()->sole()->contact;
    $raw = rawMail(['Delivered-To' => InboundAddress::forThread($thread, $secret), 'Message-ID' => '<erased-replay@mail.example>'], 'Vertraulich.');
    $delivery = InboundMimeMessage::fromRaw($raw);

    app(IngestInboundMessage::class)($delivery);
    expect(InboundMessage::query()->count())->toBe(1);

    app(EraseContactDsgvo::class)($contact);
    expect(InboundMessage::query()->count())->toBe(0);

    // Direct / webhook replay through IngestInboundMessage is dropped.
    expect(app(IngestInboundMessage::class)($delivery))->toBeNull()
        ->and(InboundMessage::query()->count())->toBe(0);

    // Unseen IMAP message with the erased Message-ID is deleted from the mailbox without creating a row.
    [$h, $b] = explode("\r\n\r\n", $raw, 2);
    $header = Mockery::mock(Header::class);
    $header->raw = $h;
    $msg = Mockery::mock(Message::class);
    $msg->shouldReceive('getHeader')->andReturn($header);
    $msg->shouldReceive('getRawBody')->andReturn($b);
    $msg->shouldReceive('delete')->once();

    $unseenQuery = Mockery::mock(WhereQuery::class);
    $unseenQuery->shouldReceive('unseen')->andReturnSelf();
    $unseenQuery->shouldReceive('limit')->andReturnSelf();
    $unseenQuery->shouldReceive('get')->andReturn(new MessageCollection([$msg]));

    $folder = Mockery::mock(Folder::class);
    $folder->shouldReceive('query')->andReturn($unseenQuery);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect');
    $client->shouldReceive('getFolder')->andReturn($folder);
    $manager = Mockery::mock(ClientManager::class);
    $manager->shouldReceive('make')->andReturn($client);
    app()->instance(ClientManager::class, $manager);

    $this->artisan('mail:poll-inbound')->assertSuccessful();

    expect(InboundMessage::query()->count())->toBe(0);
});
