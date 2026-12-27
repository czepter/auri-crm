<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('adds the quote payment markers and takes them back', function () {
    $migration = require database_path('migrations/2026_12_27_120000_add_quote_payment_markers.php');
    $columns = fn () => [
        Schema::hasColumn('quotes', 'payments_waived_at'),
        Schema::hasColumn('invoices', 'was_final'),
        Schema::hasColumn('invoices', 'confirmed_deviation'),
    ];

    $migration->down();
    expect($columns())->toBe([false, false, false]);

    $migration->up();
    expect($columns())->toBe([true, true, true]);
});
