<?php

use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const DAV_NAMESPACES = ['d' => 'DAV:', 'card' => 'urn:ietf:params:xml:ns:carddav', 'cs' => 'http://calendarserver.org/ns/'];

function dav(string $method, string $uri, ?string $body = null, array $headers = [], ?User $user = null, ?string $secret = null)
{
    $server = ['HTTP_DEPTH' => $headers['Depth'] ?? null, 'CONTENT_TYPE' => 'application/xml', 'REMOTE_ADDR' => $headers['Ip'] ?? null];

    if ($user !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Basic '.base64_encode($user->email.':'.($secret ?? $user->carddavSecret()));
    }

    return test()->call($method, $uri, [], [], [], array_filter($server), $body);
}

function davProps(string ...$names): string
{
    $inner = collect($names)->map(fn ($n) => str_contains($n, ':') ? "<{$n}/>" : "<d:{$n}/>")->implode('');

    return '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav" xmlns:cs="http://calendarserver.org/ns/"><d:prop>'.$inner.'</d:prop></d:propfind>';
}

function davXpath(string $xml): DOMXPath
{
    $doc = new DOMDocument;
    $doc->loadXML($xml);
    $xpath = new DOMXPath($doc);

    foreach (DAV_NAMESPACES as $prefix => $uri) {
        $xpath->registerNamespace($prefix, $uri);
    }

    return $xpath;
}

function davMultiget(string ...$hrefs): string
{
    return '<?xml version="1.0"?><card:addressbook-multiget xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav"><d:prop><d:getetag/><card:address-data/></d:prop>'
        .collect($hrefs)->map(fn ($h) => "<d:href>{$h}</d:href>")->implode('').'</card:addressbook-multiget>';
}

it('enforces carddav secret auth, rejects login password and revoked secret, and refuses roles without manage_contacts', function () {
    $user = staffMember();
    $old = $user->carddavSecret();

    dav('PROPFIND', '/dav/')->assertStatus(401);
    dav('PROPFIND', '/dav/', null, [], $user, 'password')->assertStatus(401);
    dav('PROPFIND', '/dav/', null, [], staffMember(StaffRole::Contributor))->assertStatus(403);

    $response = dav('PROPFIND', '/dav/', null, ['Depth' => '0'], $user, $old)->assertStatus(207);
    $response->assertHeaderMissing('Set-Cookie');

    $new = $user->regenerateCarddavSecret();
    dav('PROPFIND', '/dav/', null, ['Depth' => '0'], $user, $old)->assertStatus(401);
    dav('PROPFIND', '/dav/', null, ['Depth' => '0'], $user, $new)->assertStatus(207);
});

it('throttles repeated failures per address while letting the right secret through from another IP', function () {
    $user = staffMember();
    $secret = $user->carddavSecret();

    for ($i = 0; $i < 20; $i++) {
        dav('PROPFIND', '/dav/', null, ['Ip' => "10.0.0.{$i}"], $user, 'wrong')->assertStatus($i < 19 ? 401 : 429);
    }

    dav('PROPFIND', '/dav/', null, ['Ip' => '10.0.1.1', 'Depth' => '0'], $user, $secret)->assertStatus(207);
    dav('PROPFIND', '/dav/', null, ['Ip' => '10.0.1.2'], $user, 'wrong')->assertStatus(429);
});

it('returns valid vcards for multiget and strips xml-illegal characters', function () {
    $contact = Contact::factory()->create(['name' => "Anna\u{FFFF} Meier\x01", 'email' => 'anna@example.test', 'phone' => "0151\u{FFFE} 1234"]);

    $body = davMultiget("/dav/books/studio/{$contact->public_id}.vcf", '/dav/books/studio/nope.vcf');
    $response = dav('REPORT', '/dav/books/studio/', $body, ['Depth' => '1'], staffMember())->assertStatus(207);

    $doc = new DOMDocument;
    expect($doc->loadXML($response->getContent()))->toBeTrue();
    $x = davXpath($response->getContent());
    $data = $x->evaluate("string(//d:response[d:href='/dav/books/studio/{$contact->public_id}.vcf']//card:address-data)");

    expect($data)->toContain('FN:Anna Meier')->toContain('EMAIL;TYPE=INTERNET:anna@example.test')
        ->and($x->evaluate('string(//d:response[d:href="/dav/books/studio/nope.vcf"]/d:status)'))->toContain('404');
});

it('leaves dsgvo-erased contacts out of propfind, multiget and get', function () {
    $contact = Contact::factory()->create(['dsgvo_erased_at' => now()]);
    $user = staffMember();
    $href = "/dav/books/studio/{$contact->public_id}.vcf";

    $x = davXpath(dav('PROPFIND', '/dav/books/studio/', davProps('d:getetag'), ['Depth' => '1'], $user)->getContent());
    expect($x->query("//d:href[.='{$href}']")->length)->toBe(0);

    $x = davXpath(dav('REPORT', '/dav/books/studio/', davMultiget($href), [], $user)->getContent());
    expect($x->evaluate('string(//d:response/d:status)'))->toContain('404');

    dav('GET', $href, null, [], $user)->assertNotFound();
});

it('refuses writes and malformed xml', function (string $method) {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);

    dav($method, "/dav/books/studio/{$contact->public_id}.vcf", 'BEGIN:VCARD', [], staffMember())->assertForbidden();
    expect($contact->fresh()->name)->toBe('Lena Meier');
})->with(['PUT', 'DELETE', 'PROPPATCH', 'MKCOL', 'MOVE']);

it('rejects malformed xml with 400', function () {
    dav('PROPFIND', '/dav/', '<d:propfind', ['Depth' => '0'], staffMember())->assertStatus(400);
});
