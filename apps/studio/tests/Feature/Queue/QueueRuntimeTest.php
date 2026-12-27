<?php

use App\Jobs\FailingJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('sends a job that fails every attempt to the failed_jobs table, and lets it be retried', function () {
    FailingJob::dispatch()->onConnection('database')->onQueue('queue-runtime-test');

    expect(DB::table('queue_jobs')->count())->toBe(1);

    Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => 'queue-runtime-test',
        '--once' => true,
        '--tries' => 1,
    ]);

    $failed = DB::table('failed_jobs')->sole();

    expect($failed->exception)->toContain('FailingJob fails on purpose')
        ->and(DB::table('queue_jobs')->count())->toBe(0);

    Artisan::call('queue:retry', ['id' => [$failed->uuid]]);

    expect(DB::table('queue_jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});
