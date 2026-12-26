<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('adds the time billing links and takes them back', function () {
    $migration = require database_path('migrations/2026_12_26_120000_add_time_billing_links.php');
    $columns = fn () => [
        Schema::hasColumn('invoice_items', 'time_quote_id'),
        Schema::hasColumn('payment_installments', 'quote_id'),
        Schema::hasColumn('quotes', 'vat_covers_time'),
    ];

    $migration->down();
    expect($columns())->toBe([false, false, false]);

    $migration->up();
    expect($columns())->toBe([true, true, true]);
});
