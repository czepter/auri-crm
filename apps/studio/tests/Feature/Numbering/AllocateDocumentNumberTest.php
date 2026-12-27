<?php

use App\Crm\Models\ClientCase;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Numbering\Models\NumberRange;
use App\Settings\Actions\UpdateStudioSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// The subprocesses below commit on their own connections, so their rows
// outlive RefreshDatabase's rollback — and a delete on the test connection
// would be rolled back with everything else, leaving them for whatever test
// counts counters next.
function purgeCommittedCounters(string $tenantId, string $type, int $year): void
{
    config(['database.connections.numbering_purge' => config('database.connections.pgsql')]);

    DB::connection('numbering_purge')
        ->table('quote_number_counters')
        ->where('tenant_id', $tenantId)
        ->where('document_type', $type)
        ->where('year', $year)
        ->delete();

    DB::purge('numbering_purge');
}

// Q-05's own six scenarios, unchanged in substance — the seeded tenant
// (config('tenancy.tenant_id')) already carries a quote range from the
// number_ranges migration (prefix AN, yearly, starting_counter 1), so every
// one of these still needs no setup of its own, exactly as it did before
// T-04.

it('formats the first number of the year as AN-{year}-1', function () {
    $result = app(AllocateDocumentNumber::class)(config('tenancy.tenant_id'), 2026);

    expect($result)->toBe(['number' => 'AN-2026-1', 'year' => 2026, 'counter' => 1]);
});

it('increments the counter on the next call for the same tenant and year', function () {
    $tenantId = config('tenancy.tenant_id');

    app(AllocateDocumentNumber::class)($tenantId, 2026);
    $second = app(AllocateDocumentNumber::class)($tenantId, 2026);
    $third = app(AllocateDocumentNumber::class)($tenantId, 2026);

    expect($second)->toBe(['number' => 'AN-2026-2', 'year' => 2026, 'counter' => 2])
        ->and($third)->toBe(['number' => 'AN-2026-3', 'year' => 2026, 'counter' => 3]);
});

it('starts a new year back at 1 without disturbing the old year', function () {
    $tenantId = config('tenancy.tenant_id');

    app(AllocateDocumentNumber::class)($tenantId, 2026);
    app(AllocateDocumentNumber::class)($tenantId, 2026);
    $firstOfNextYear = app(AllocateDocumentNumber::class)($tenantId, 2027);
    $backToOldYear = app(AllocateDocumentNumber::class)($tenantId, 2026);

    expect($firstOfNextYear)->toBe(['number' => 'AN-2027-1', 'year' => 2027, 'counter' => 1])
        ->and($backToOldYear)->toBe(['number' => 'AN-2026-3', 'year' => 2026, 'counter' => 3]);
});

it('keeps two tenants on independent sequences for the same year', function () {
    $tenantA = (string) Str::uuid();
    $tenantB = (string) Str::uuid();
    NumberRange::factory()->create(['tenant_id' => $tenantA]);
    NumberRange::factory()->create(['tenant_id' => $tenantB]);

    app(AllocateDocumentNumber::class)($tenantA, 2026);
    $secondForA = app(AllocateDocumentNumber::class)($tenantA, 2026);
    $firstForB = app(AllocateDocumentNumber::class)($tenantB, 2026);

    expect($secondForA)->toBe(['number' => 'AN-2026-2', 'year' => 2026, 'counter' => 2])
        ->and($firstForB)->toBe(['number' => 'AN-2026-1', 'year' => 2026, 'counter' => 1]);
});

it("defaults to the current tenant and the studio's year when called with no arguments", function () {
    app(UpdateStudioSetting::class)('timezone', 'Europe/Berlin');
    // 00:30 on 1 January in Berlin, still New Year's Eve in UTC.
    $this->travelTo(CarbonImmutable::parse('2031-12-31 23:30', 'UTC'));

    $result = app(AllocateDocumentNumber::class)();

    expect($result)->toBe(['number' => 'AN-2032-1', 'year' => 2032, 'counter' => 1]);
});

it('rejects a second row for the same tenant, document type, year and counter at the schema level', function () {
    // Not a simulated race — a direct check that the safety net the
    // allocator relies on actually exists. The real race is proven below.
    $tenantId = (string) Str::uuid();

    NumberCounter::create(['tenant_id' => $tenantId, 'document_type' => 'quote', 'year' => 2026, 'counter' => 1]);

    expect(fn () => NumberCounter::create(['tenant_id' => $tenantId, 'document_type' => 'quote', 'year' => 2026, 'counter' => 1]))
        ->toThrow(UniqueConstraintViolationException::class);
});

// T-04's own scenarios: the allocator reading configuration instead of a
// hardcoded 'AN' and an assumed-yearly reset.

it('reads the prefix and reset rule from the range instead of a hardcoded constant', function () {
    $tenantId = (string) Str::uuid();
    NumberRange::factory()->create([
        'tenant_id' => $tenantId,
        'document_type' => DocumentType::Invoice,
        'prefix' => 'RE',
        'reset_rule' => 'continuous',
        'starting_counter' => 1,
    ]);

    $first = app(AllocateDocumentNumber::class)($tenantId, 2026, DocumentType::Invoice);
    $second = app(AllocateDocumentNumber::class)($tenantId, 2027, DocumentType::Invoice);

    // Continuous: no year segment, and the second call keeps climbing across
    // the year boundary instead of resetting — the opposite of Yearly.
    expect($first)->toBe(['number' => 'RE-1', 'year' => 2026, 'counter' => 1])
        ->and($second)->toBe(['number' => 'RE-2', 'year' => 2027, 'counter' => 2]);
});

it('picks up from a raised starting counter the first time anything is issued', function () {
    $tenantId = (string) Str::uuid();
    NumberRange::factory()->create([
        'tenant_id' => $tenantId,
        'document_type' => DocumentType::Quote,
        'prefix' => 'AN',
        'reset_rule' => 'yearly',
        'starting_counter' => 1047,
    ]);

    $result = app(AllocateDocumentNumber::class)($tenantId, 2026, DocumentType::Quote);

    expect($result)->toBe(['number' => 'AN-2026-1047', 'year' => 2026, 'counter' => 1047]);
});

it('ignores the starting counter once something has already been issued for the period', function () {
    $tenantId = (string) Str::uuid();
    $range = NumberRange::factory()->create([
        'tenant_id' => $tenantId,
        'document_type' => DocumentType::Quote,
        'starting_counter' => 1,
    ]);

    app(AllocateDocumentNumber::class)($tenantId, 2026, DocumentType::Quote);
    // Raising starting_counter directly (bypassing UpdateNumberRange's own
    // refusal, which is proven separately) to show the allocator itself
    // only ever consults it when nothing has landed yet for the period.
    $range->update(['starting_counter' => 5000]);

    $second = app(AllocateDocumentNumber::class)($tenantId, 2026, DocumentType::Quote);

    expect($second)->toBe(['number' => 'AN-2026-2', 'year' => 2026, 'counter' => 2]);
});

it('previews the next number without allocating it', function () {
    $tenantId = (string) Str::uuid();
    $range = NumberRange::factory()->create([
        'tenant_id' => $tenantId,
        'document_type' => DocumentType::Quote,
        'starting_counter' => 1,
    ]);

    $before = app(AllocateDocumentNumber::class)->preview($range);
    $beforeAgain = app(AllocateDocumentNumber::class)->preview($range);

    app(AllocateDocumentNumber::class)($tenantId, now('UTC')->year, DocumentType::Quote);
    $after = app(AllocateDocumentNumber::class)->preview($range->fresh());

    expect($before)->toBe($beforeAgain)
        ->and(NumberCounter::where('tenant_id', $tenantId)->count())->toBe(1)
        ->and($after)->not->toBe($before);
});

it('never hands out the same quote number twice under real concurrent access', function () {
    // A single PHP process can't have two allocations genuinely in flight
    // at once, so this fires real, separate OS processes at the same
    // tenant/year — each with its own DB connection — and lets the actual
    // race happen at the database rather than simulating one. Runs against
    // the seeded tenant rather than a fresh one, because a fresh tenant's
    // NumberRange row would only exist inside this test's own uncommitted
    // transaction — invisible to a genuinely separate process — while the
    // seeded tenant's ranges were committed for real by the migration.
    $tenantId = config('tenancy.tenant_id');
    $year = 2222;
    $attempts = 20;
    $database = config('database.connections.pgsql.database');

    $pool = Process::pool(function ($pool) use ($tenantId, $year, $attempts, $database) {
        for ($i = 0; $i < $attempts; $i++) {
            $pool->as($i)->path(base_path())->timeout(30)->command([
                'php', 'tests/Support/allocate_document_number_cli.php', $tenantId, (string) $year, 'quote',
                $database,
            ]);
        }
    })->start();

    $results = $pool->wait()->collect();

    $succeeded = $results->filter->successful();
    $failed = $results->reject->successful();

    $numbers = $succeeded->map(fn ($result) => json_decode($result->output(), true)['number']);

    expect($failed->count())->toBe(0)
        ->and($succeeded->count())->toBe($attempts)
        ->and($numbers->count())->toBe($numbers->unique()->count())
        ->and(NumberCounter::where('tenant_id', $tenantId)->where('document_type', 'quote')->where('year', $year)->count())
        ->toBe($attempts);

    purgeCommittedCounters($tenantId, 'quote', $year);
});

it('never hands out the same number twice for a second document type under real concurrent access', function () {
    // Q-05 proved this for quote specifically. T-04's refactor is only worth
    // shipping if the same guarantee holds for a range it didn't originally
    // know about — so this repeats the exact proof above for credit_note, another
    // seeded yearly range, and nothing else changes.
    $tenantId = config('tenancy.tenant_id');
    $year = 2223;
    $attempts = 20;
    $database = config('database.connections.pgsql.database');

    $pool = Process::pool(function ($pool) use ($tenantId, $year, $attempts, $database) {
        for ($i = 0; $i < $attempts; $i++) {
            $pool->as($i)->path(base_path())->timeout(30)->command([
                'php', 'tests/Support/allocate_document_number_cli.php', $tenantId, (string) $year, 'credit_note',
                $database,
            ]);
        }
    })->start();

    $results = $pool->wait()->collect();

    $succeeded = $results->filter->successful();
    $failed = $results->reject->successful();

    $numbers = $succeeded->map(fn ($result) => json_decode($result->output(), true)['number']);

    expect($failed->count())->toBe(0)
        ->and($succeeded->count())->toBe($attempts)
        ->and($numbers->count())->toBe($numbers->unique()->count())
        ->and(NumberCounter::where('tenant_id', $tenantId)->where('document_type', 'credit_note')->where('year', $year)->count())
        ->toBe($attempts);

    purgeCommittedCounters($tenantId, 'credit_note', $year);
});

it('skips past already-imported invoice, credit-note and quote numbers', function () {
    $tenantId = config('tenancy.tenant_id');

    DB::table('invoices')->insert([
        'tenant_id' => $tenantId,
        'public_id' => 'inv_imp_skip_1',
        'number' => 'RE-2026-1',
        'issued_at' => now(),
        'imported_at' => now(),
        'tax_lines' => json_encode([['rate' => 1900, 'net' => 10_000, 'vat' => 1_900]]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $invoiceId = DB::table('invoices')->where('public_id', 'inv_imp_skip_1')->value('id');

    DB::table('credit_notes')->insert([
        'tenant_id' => $tenantId,
        'public_id' => 'cn_imp_skip_1',
        'invoice_id' => $invoiceId,
        'number' => 'GS-2026-2',
        'amount' => 1_900,
        'reason' => 'Import',
        'issued_at' => now(),
        'imported_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $caseId = ClientCase::factory()->create()->id;
    DB::table('quotes')->insert([
        'tenant_id' => $tenantId,
        'public_id' => 'qt_imp_skip_1',
        'case_id' => $caseId,
        'number' => 'AN-2026-1',
        'status' => 'accepted',
        'imported_at' => now(),
        'tax_lines' => json_encode([['rate' => 1900, 'net' => 10_000, 'vat' => 1_900]]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $allocator = app(AllocateDocumentNumber::class);

    expect($allocator($tenantId, 2026, DocumentType::Invoice))->toBe(['number' => 'RE-2026-2', 'year' => 2026, 'counter' => 2])
        ->and($allocator($tenantId, 2026, DocumentType::CreditNote))->toBe(['number' => 'GS-2026-3', 'year' => 2026, 'counter' => 3])
        ->and($allocator($tenantId, 2026, DocumentType::Quote))->toBe(['number' => 'AN-2026-2', 'year' => 2026, 'counter' => 2]);
});
