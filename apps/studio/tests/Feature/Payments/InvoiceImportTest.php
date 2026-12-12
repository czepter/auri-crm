<?php

use App\Payments\Models\Invoice;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function bareInvoice(array $attributes = []): Invoice
{
    return Invoice::forceCreate([
        'number' => '2019-0114',
        'issued_at' => '2019-06-21 12:00:00+00',
        'imported_at' => now(),
        'tax_lines' => [['rate' => 1900, 'net' => 100, 'vat' => 19]],
        ...$attributes,
    ]);
}

it('lets an own and an imported invoice share a number, but not two of a kind', function () {
    bareInvoice(['imported_at' => null, 'tax_lines' => null]);
    bareInvoice();

    expect(Invoice::count())->toBe(2)
        ->and(Invoice::own()->count())->toBe(1)
        ->and(Invoice::imported()->sole()->isImported())->toBeTrue();

    expect(fn () => DB::transaction(fn () => bareInvoice()))->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => DB::transaction(fn () => bareInvoice(['imported_at' => null, 'tax_lines' => null])))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses an import without frozen tax lines and the same file twice', function () {
    expect(fn () => DB::transaction(fn () => bareInvoice(['tax_lines' => null])))->toThrow(QueryException::class);

    bareInvoice(['file_sha256' => str_repeat('a', 64)]);

    expect(fn () => DB::transaction(fn () => bareInvoice(['number' => 'B', 'file_sha256' => str_repeat('a', 64)])))->toThrow(UniqueConstraintViolationException::class);
});
