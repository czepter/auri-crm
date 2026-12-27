<?php

use App\Media\Support\ImageVariant;
use App\Media\Support\Watermark;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('media'));

function gdBytes(GdImage $image, string $type = 'jpeg'): string
{
    ob_start();
    $type === 'png' ? imagepng($image) : imagejpeg($image, null, 95);

    return ob_get_clean();
}

function variant(string $bytes, int $width, string $format, ?Watermark $watermark = null): GdImage
{
    Storage::disk('media')->put('galleries/v/a', $bytes);

    return imagecreatefromstring(ImageVariant::deliver('galleries/v/a', $width, $format, $watermark));
}

function leftovers(): array
{
    return [...glob(sys_get_temp_dir().'/variant-*'), ...glob(sys_get_temp_dir().'/original-*')];
}

it('leaves the original byte-identical', function () {
    $bytes = syntheticJpeg(2000, 1200);
    Storage::disk('media')->put('galleries/v/a.jpg', $bytes);

    foreach ([400, 2400] as $width) {
        foreach (ImageVariant::FORMATS as $format) {
            ImageVariant::deliver('galleries/v/a.jpg', $width, $format);
            ImageVariant::deliver('galleries/v/a.jpg', $width, $format, new Watermark('Studio Rahn'));
        }
    }

    expect(hash('sha256', Storage::disk('media')->get('galleries/v/a.jpg')))->toBe(hash('sha256', $bytes))
        ->and(Storage::disk('media')->allFiles('variants'))->toHaveCount(12);
});

it('never upscales', function () {
    $new = variant(syntheticJpeg(300, 200), 400, 'jpeg');

    expect([imagesx($new), imagesy($new)])->toBe([300, 200]);
});

it('paints text and logo watermarks', function () {
    $logo = imagecreatetruecolor(200, 80);
    imagefill($logo, 0, 0, 0xFFFFFF);
    $bytes = syntheticJpeg(800, 500);
    $clean = gdBytes(variant($bytes, 800, 'jpeg'));

    foreach ([new Watermark('Studio Rahn'), new Watermark('', gdBytes($logo, 'png'))] as $watermark) {
        expect(gdBytes(variant($bytes, 800, 'jpeg', $watermark)))->not->toBe($clean);
    }
});

it('throws on a defective original, caches nothing and leaves no temp files', function () {
    Storage::disk('media')->put('galleries/v/broken.jpg', "not an image\n");
    $before = leftovers();

    expect(fn () => ImageVariant::deliver('galleries/v/broken.jpg', 400, 'jpeg'))->toThrow(RuntimeException::class)
        ->and(Storage::disk('media')->allFiles('variants'))->toBe([])
        ->and(leftovers())->toBe($before);
});

/** @return list<resource> */
function holdSlots(int $count): array
{
    return array_map(function (int $slot) {
        $handle = fopen(sys_get_temp_dir()."/image-variant-{$slot}.lock", 'c');
        expect(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue();

        return $handle;
    }, range(0, $count - 1));
}

function allSlotsFree(): void
{
    array_map(fclose(...), holdSlots(config('filesystems.image_variant_slots')));
}

it('answers 503 with Retry-After once every slot stayed taken, without running libvips', function () {
    Storage::disk('media')->put('galleries/v/a', syntheticJpeg());
    Sleep::fake(syncWithCarbon: true);
    Process::fake();
    $held = holdSlots(config('filesystems.image_variant_slots'));
    $started = now();

    expect(fn () => ImageVariant::deliver('galleries/v/a', 400, 'jpeg'))->toThrow(
        fn (HttpException $e) => expect($e->getStatusCode())->toBe(503)->and($e->getHeaders())->toHaveKey('Retry-After'),
    );

    expect($started->diffInSeconds(now()))->toBeGreaterThanOrEqual(15)->toBeLessThan(16)
        ->and(leftovers())->toBe([]);
    Process::assertNothingRan();
});

it('frees the slot when libvips fails or times out', function (Closure $fail) {
    Storage::disk('media')->put('galleries/v/a', syntheticJpeg());
    Process::fake($fail);

    foreach (range(1, config('filesystems.image_variant_slots') + 1) as $attempt) {
        expect(fn () => ImageVariant::deliver('galleries/v/a', 400, 'jpeg'))->toThrow(RuntimeException::class);
    }

    allSlotsFree();
})->with([
    'error' => fn () => Process::result(errorOutput: 'broken', exitCode: 1),
    'killed by SIGKILL' => fn () => Process::result(errorOutput: 'Killed', exitCode: 137),
    'timeout' => fn () => throw new ProcessTimedOutException(
        new SymfonyTimeout(new SymfonyProcess(['vipsthumbnail'], timeout: 20), SymfonyTimeout::TYPE_GENERAL),
        new FakeProcessResult,
    ),
]);
