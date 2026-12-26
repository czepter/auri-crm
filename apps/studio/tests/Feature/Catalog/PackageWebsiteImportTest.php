<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(staffMember(), 'staff');
});

it('refuses addresses that are not public', function (string $url) {
    Http::fake();

    $this->postJson('/pakete/import/vorschau', ['url' => $url])->assertJsonValidationErrors('url');

    Http::assertNothingSent();
})->with([
    'http://127.0.0.1/preise',
    'http://localhost',
    'http://10.0.0.5',
    'http://169.254.169.254/latest/meta-data',
    'http://[::1]',
    'http://[::ffff:127.0.0.1]',
    'file:///etc/passwd',
    'ftp://93.184.215.14',
]);

it('refuses a redirect to a private address', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/'])]);

    $this->postJson('/pakete/import/vorschau', ['url' => 'http://93.184.215.14'])->assertJsonValidationErrors('url');

    Http::assertSentCount(1);
});
