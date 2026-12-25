<?php

use App\Catalog\Models\Package;
use App\Enums\StaffRole;
use App\Gallery\Actions\IngestCompletedUpload;
use App\Gallery\Models\Gallery;
use App\Media\Models\Asset;
use App\Media\Support\ImageVariant;
use App\Media\Support\Watermark;
use App\Models\StudioSettings;
use App\Settings\Actions\StoreStudioLogo;
use App\Settings\Actions\UpdatePortalContactAvatar;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('media'));

function vipsRun(string ...$command): void
{
    $result = Process::timeout(120)->run($command);
    throw_unless($result->successful(), RuntimeException::class, $result->errorOutput());
}

function scratchDir(): string
{
    static $dir;
    File::ensureDirectoryExists($dir ??= sys_get_temp_dir().'/image-variant-test-'.getmypid());

    return $dir;
}

afterAll(fn () => (new Filesystem)->deleteDirectory(sys_get_temp_dir().'/image-variant-test-'.getmypid()));

/** Noise in all three bands, so the file is about as large as a camera's gets at this size. */
function cameraJpeg(int $width, int $height): string
{
    $path = scratchDir()."/camera-{$width}x{$height}.jpg";

    if (! file_exists($path)) {
        $dir = scratchDir();
        foreach ([1, 2, 3] as $band) {
            vipsRun('vips', 'gaussnoise', "{$dir}/band{$band}.v", (string) $width, (string) $height, '--mean', '128', '--sigma', '40', '--seed', (string) $band);
        }
        vipsRun('vips', 'bandjoin', "{$dir}/band1.v {$dir}/band2.v {$dir}/band3.v", "{$dir}/bands.v");
        vipsRun('vips', 'cast', "{$dir}/bands.v", "{$dir}/uchar.v", 'uchar');
        vipsRun('vips', 'copy', "{$dir}/uchar.v", "{$path}[Q=97,subsample-mode=off]");
        File::delete(File::glob("{$dir}/*.v"));
    }

    return $path;
}

function gdBytes(GdImage $image, string $type = 'jpeg'): string
{
    ob_start();
    $type === 'png' ? imagepng($image) : imagejpeg($image, null, 95);

    return ob_get_clean();
}

/** The path deliver() took before libvips: the whole original decoded by GD. */
function gdOnly(string $bytes, int $width, string $format): GdImage
{
    $source = imagecreatefromstring($bytes);
    $targetWidth = min($width, imagesx($source));
    $target = imagecreatetruecolor($targetWidth, (int) round(imagesy($source) * $targetWidth / imagesx($source)));
    if ($format !== 'jpeg') {
        imagealphablending($target, false);
        imagesavealpha($target, true);
    }
    imagecopyresampled($target, $source, 0, 0, 0, 0, imagesx($target), imagesy($target), imagesx($source), imagesy($source));

    return $target;
}

function variant(string $bytes, int $width, string $format, ?Watermark $watermark = null): GdImage
{
    Storage::disk('media')->put('galleries/v/a', $bytes);

    return imagecreatefromstring(ImageVariant::deliver('galleries/v/a', $width, $format, $watermark));
}

/** @return array{int, int, int, int} */
function rgba(GdImage $image, int $x, int $y): array
{
    $colour = imagecolorsforindex($image, imagecolorat($image, $x, $y));

    return [$colour['red'], $colour['green'], $colour['blue'], $colour['alpha']];
}

function leftovers(): array
{
    return [...glob(sys_get_temp_dir().'/variant-*'), ...glob(sys_get_temp_dir().'/original-*')];
}

it('delivers a camera original within the 128M production limit', function (int $width, int $height, int $target, array $expected, ?string $mark, string $format = 'jpeg') {
    $root = scratchDir()."/disk-{$width}x{$height}-{$target}";
    File::ensureDirectoryExists($root);
    File::copy(cameraJpeg($width, $height), "{$root}/a.jpg");

    if ($width === 6000) {
        expect(filesize("{$root}/a.jpg"))->toBeGreaterThan(45_000_000);
    }

    $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config(['filesystems.disks.media' => ['driver' => 'local', 'root' => $argv[1], 'throw' => true]]);
        $mark = $argv[3] === '' ? null : new App\Media\Support\Watermark($argv[3]);
        $bytes = App\Media\Support\ImageVariant::deliver('a.jpg', (int) $argv[2], $argv[4], $mark);
        [$w, $h] = getimagesizefromstring($bytes);
        echo json_encode([$w, $h, memory_get_peak_usage(true)]);
        PHP;

    $result = Process::path(base_path())->timeout(120)->run([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $code, '--', $root, (string) $target, (string) $mark, $format]);

    expect($result->successful())->toBeTrue($result->output().$result->errorOutput());

    [$w, $h, $peak] = json_decode($result->output(), true);
    fwrite(STDERR, sprintf("%dx%d (%.1f MB) w=%d %s: %dx%d, PHP peak %d MB\n", $width, $height, filesize("{$root}/a.jpg") / 1e6, $target, $format, $w, $h, $peak >> 20));

    expect([$w, $h])->toBe($expected);
    File::deleteDirectory($root);
})->with([
    '24 MP, 400' => [6000, 4000, 400, [400, 267], null],
    '24 MP, 2400' => [6000, 4000, 2400, [2400, 1600], null],
    '33 MP, 400' => [7008, 4672, 400, [400, 267], null],
    '33 MP, 2400' => [7008, 4672, 2400, [2400, 1600], null],
    '45 MP, 400' => [8256, 5504, 400, [400, 267], null],
    '45 MP, 2400' => [8256, 5504, 2400, [2400, 1600], null],
    '45 MP portrait, 2400, watermark' => [5504, 8256, 2400, [2400, 3600], 'Studio Rahn'],
    '45 MP portrait, 2400, webp' => [5504, 8256, 2400, [2400, 3600], 'Studio Rahn', 'webp'],
    '45 MP portrait, 2400, avif' => [5504, 8256, 2400, [2400, 3600], 'Studio Rahn', 'avif'],
]);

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

/** A JPEG whose stored pixels are red on the left half, tagged with an EXIF orientation. */
function orientedJpeg(int $orientation): string
{
    $image = imagecreatetruecolor(1200, 800);
    imagefilledrectangle($image, 0, 0, 599, 799, 0xFF0000);
    $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0".chr($orientation)."\0\0\0\0\0\0";

    return "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr(gdBytes($image), 2);
}

it('serves an EXIF rotated original upright and ingests the upright dimensions', function (int $orientation, array $preview, array $red, array $black, array $stored) {
    $bytes = orientedJpeg($orientation);

    $new = variant($bytes, 400, 'jpeg');

    expect([imagesx($new), imagesy($new)])->toBe($preview)
        ->and(rgba($new, ...$red)[0])->toBeGreaterThan(240)
        ->and(rgba($new, ...$black)[0])->toBeLessThan(15)
        ->and(hash('sha256', Storage::disk('media')->get('galleries/v/a')))->toBe(hash('sha256', $bytes));

    app(IngestCompletedUpload::class)(completedUpload(Gallery::factory()->create(), $bytes));

    $asset = Asset::sole();
    expect([$asset->width, $asset->height])->toBe($stored)
        ->and(hash('sha256', Storage::disk('media')->get($asset->key)))->toBe(hash('sha256', $bytes));
})->with([
    'upside down (3)' => [3, [400, 267], [300, 133], [100, 133], [1200, 800]],
    'quarter right (6)' => [6, [400, 600], [200, 150], [200, 450], [800, 1200]],
    'quarter left (8)' => [8, [400, 600], [200, 450], [200, 150], [800, 1200]],
]);

it('keeps the device values of an embedded Display P3 profile, as GD did', function () {
    $dir = scratchDir();
    $flat = imagecreatetruecolor(600, 400);
    imagefill($flat, 0, 0, 0x28C850);
    file_put_contents("{$dir}/srgb.png", gdBytes($flat, 'png'));
    vipsRun('vips', 'icc_transform', "{$dir}/srgb.png", "{$dir}/p3.jpg", 'p3', '--input-profile', 'srgb');
    $bytes = file_get_contents("{$dir}/p3.jpg");

    $old = rgba(gdOnly($bytes, 400, 'jpeg'), 200, 133);
    $new = rgba(variant($bytes, 400, 'jpeg'), 200, 133);

    expect($old[0])->toBeGreaterThan(80);
    foreach ([0, 1, 2] as $channel) {
        expect(abs($new[$channel] - $old[$channel]))->toBeLessThanOrEqual(3);
    }
});

it('keeps PNG transparency in webp and avif and mattes jpeg as before', function () {
    $image = imagecreatetruecolor(800, 600);
    imagesavealpha($image, true);
    imagealphablending($image, false);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, 127));
    imagefilledrectangle($image, 400, 0, 799, 599, 0xC80000);
    $bytes = gdBytes($image, 'png');

    foreach (['webp', 'avif'] as $format) {
        $new = variant($bytes, 400, $format);
        expect(rgba($new, 50, 150)[3])->toBe(127)
            ->and(rgba($new, 350, 150)[3])->toBe(0);
    }

    expect(rgba(variant($bytes, 400, 'jpeg'), 50, 150))->toBe(rgba(gdOnly($bytes, 400, 'jpeg'), 50, 150));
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
    array_map(fclose(...), holdSlots(ImageVariant::SLOTS));
}

it('answers 503 with Retry-After once every slot stayed taken, without running libvips', function () {
    Storage::disk('media')->put('galleries/v/a', syntheticJpeg());
    Sleep::fake(syncWithCarbon: true);
    Process::fake();
    $held = holdSlots(ImageVariant::SLOTS);
    $started = now();

    expect(fn () => ImageVariant::deliver('galleries/v/a', 400, 'jpeg'))->toThrow(
        fn (HttpException $e) => expect($e->getStatusCode())->toBe(503)->and($e->getHeaders())->toHaveKey('Retry-After'),
    );

    expect($started->diffInSeconds(now()))->toBeGreaterThanOrEqual(15)->toBeLessThan(16)
        ->and(leftovers())->toBe([]);
    Process::assertNothingRan();
});

it('runs while one slot is still free', function () {
    $held = holdSlots(ImageVariant::SLOTS - 1);
    $new = variant(syntheticJpeg(), 400, 'jpeg');

    expect(imagesx($new))->toBe(300);
});

it('waits for another process to free a slot', function () {
    $locks = implode(' ', array_map(fn (int $slot) => sys_get_temp_dir()."/image-variant-{$slot}.lock", range(0, ImageVariant::SLOTS - 1)));
    $holder = Process::start([PHP_BINARY, '-r', 'foreach (array_slice($argv, 1) as $f) { $h[] = $l = fopen($f, "c"); flock($l, LOCK_EX); } echo "held"; usleep(1_000_000);', '--', ...explode(' ', $locks)]);
    while (! str_contains($holder->latestOutput(), 'held') && $holder->running()) {
        usleep(10_000);
    }
    $started = microtime(true);

    variant(syntheticJpeg(), 400, 'jpeg');

    fwrite(STDERR, sprintf("waited %.2f s for a slot\n", microtime(true) - $started));
    expect(microtime(true) - $started)->toBeGreaterThan(0.8);
});

it('frees the slot when libvips fails or times out', function (Closure $fail) {
    Storage::disk('media')->put('galleries/v/a', syntheticJpeg());
    Process::fake($fail);

    foreach (range(1, ImageVariant::SLOTS + 1) as $attempt) {
        expect(fn () => ImageVariant::deliver('galleries/v/a', 400, 'jpeg'))->toThrow(RuntimeException::class);
    }

    allSlotsFree();
})->with([
    'error' => fn () => Process::result(errorOutput: 'broken', exitCode: 1),
    'timeout' => fn () => throw new ProcessTimedOutException(
        new SymfonyTimeout(new SymfonyProcess(['vipsthumbnail'], timeout: 20), SymfonyTimeout::TYPE_GENERAL),
        new FakeProcessResult,
    ),
]);

it('stores logo, contact avatar and showcase picture as shrunk webp', function () {
    Storage::fake('documents');
    $upload = fn () => UploadedFile::fake()->image('bild.jpg', 2000, 1000);
    $owner = staffMember(StaffRole::Admin);
    $package = Package::factory()->create();

    app(StoreStudioLogo::class)($upload(), $owner);
    app(UpdatePortalContactAvatar::class)($upload(), $owner);
    $package->addShowcaseImage($upload());

    $row = StudioSettings::query()->firstOrFail();

    foreach ([[$row->logo_path, 800], [$row->portal_contact_avatar_path, 320], [$package->showcasePaths()[0], 800]] as [$path, $width]) {
        $info = getimagesizefromstring(Storage::disk('documents')->get($path));
        expect([$info[0], $info[1], $info['mime']])->toBe([$width, $width / 2, 'image/webp']);
    }
});
