<?php

use App\Portal\Support\ReturnTo;

it('keeps a path on this surface', function (string $path) {
    expect(ReturnTo::sanitize($path))->toBe($path);
})->with([
    '/galerien/abc123',
    '/projekte/p1/zahlungen/r1',
    '/galerien/abc123?set=s1',
    '/',
]);

it('refuses anything that could leave the surface or loop', function (mixed $value) {
    expect(ReturnTo::sanitize($value))->toBeNull();
})->with([
    'https://evil.test/',
    '//evil.test/galerien/x',
    '/\\evil.test',
    '\\\\evil.test',
    'javascript:alert(1)',
    'galerien/x',
    "/galerien/x\r\nLocation: https://evil.test",
    "/\tevil.test",
    '/anmelden',
    '/zugang/abc',
    '/abmelden/c1',
    '',
    null,
    [['/galerien/x']],
]);

it('builds the query string only for a safe path', function () {
    expect(ReturnTo::query('/galerien/a b'))->toBe('?ziel=%2Fgalerien%2Fa%20b')
        ->and(ReturnTo::query('//evil.test'))->toBe('')
        ->and(ReturnTo::query('/'))->toBe('')
        ->and(ReturnTo::query(null))->toBe('');
});
