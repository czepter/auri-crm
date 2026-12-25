<?php

use App\Media\Models\MultipartUpload;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// The command itself talks to a real Aws\S3\S3Client (Storage::disk('media')
// ->getClient()); Storage::fake('media') swaps the driver for local disk,
// which has no multipart-upload API, so the disk itself is mocked.
it('aborts an old upload, but not one that received a part recently', function () {
    MultipartUpload::factory()->create(['upload_id' => 'dead', 'updated_at' => now()->subDays(2)]);
    MultipartUpload::factory()->create(['upload_id' => 'alive', 'updated_at' => now()->subHour()]);

    $old = fn (string $id) => ['Key' => "quarantine/{$id}/a.jpg", 'UploadId' => $id, 'Initiated' => now()->subDays(2)];
    $aborted = [];
    $handler = new MockHandler([
        new Result(['Uploads' => [$old('dead'), $old('alive'), $old('orphan')], 'IsTruncated' => false]),
        ...array_fill(0, 2, function (CommandInterface $command) use (&$aborted) {
            $aborted[] = $command['UploadId'];

            return new Result([]);
        }),
    ]);
    $disk = Mockery::mock();
    $disk->shouldReceive('getClient')->andReturn(mockS3Client($handler));
    Storage::set('media', $disk);

    $this->artisan('media:reap-multipart-uploads')->assertSuccessful();

    expect($aborted)->toBe(['dead', 'orphan'])
        ->and($handler->count())->toBe(0);
});

it('registers the reaper command with artisan', function () {
    expect(Artisan::all())->toHaveKey('media:reap-multipart-uploads');
});

it('quarantines the same prefix a future multipart upload (G-02) would use', function () {
    expect(MultipartUpload::QUARANTINE_PREFIX)->toBe('quarantine/');
});

it('schedules the reaper to run daily', function () {
    // bootstrap/app.php's withSchedule() callback only runs once the console
    // kernel actually boots (Artisan::starting) — a plain app(Schedule::class)
    // in a feature test resolves an empty Schedule, since nothing here has
    // run an artisan command yet. `inspire` is the cheapest one to boot with.
    Artisan::call('inspire');

    $events = app(Schedule::class)->events();

    $reaper = collect($events)->first(
        fn ($event) => str_contains($event->command ?? '', 'media:reap-multipart-uploads')
    );

    expect($reaper)->not->toBeNull()
        ->and($reaper->expression)->toBe('0 0 * * *');
});
