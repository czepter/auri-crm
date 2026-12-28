<?php

use App\Support\GotenbergClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\TestCase;

function runningInCi(): bool
{
    foreach (['CI', 'GITHUB_ACTIONS'] as $var) {
        $value = $_SERVER[$var] ?? $_ENV[$var] ?? getenv($var);

        if (is_string($value) && $value !== '' && strtolower($value) !== 'false' && $value !== '0') {
            return true;
        }
    }

    return false;
}

function gotenbergReachable(): bool
{
    $url = config('services.gotenberg.url');

    if (! is_string($url) || $url === '') {
        return false;
    }

    try {
        return Http::timeout(2)->get(rtrim($url, '/').'/health')->successful();
    } catch (Throwable) {
        return false;
    }
}

function requireGotenberg(TestCase $test): void
{
    if (gotenbergReachable()) {
        return;
    }

    if (runningInCi()) {
        $test->fail('Gotenberg service not reachable in CI');
    }

    $test->markTestSkipped('Gotenberg service not reachable');
}

/**
 * Inflate every FlateDecode stream of a Chromium PDF and return plain text bytes
 * alongside raw PDF bytes so markers from script or iframe content show up reliably.
 */
function pdfReadableContent(string $pdf): string
{
    $out = $pdf;

    if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches)) {
        foreach ($matches[1] as $stream) {
            $decoded = @gzuncompress($stream);
            if ($decoded !== false) {
                $out .= "\n".$decoded;
            }
        }
    }

    return $out;
}

/** Count pixels where R > 200 and G < 50 and B < 50 (bright red marker) on page 1 via vips. */
function redPixelCount(string $pdf): int
{
    $tmp = tempnam(sys_get_temp_dir(), 'gotenberg-sec-');
    $pdfPath = $tmp.'.pdf';
    $pngPath = $tmp.'.png';
    file_put_contents($pdfPath, $pdf);

    try {
        Process::run(['vips', 'pdfload', $pdfPath, $pngPath, '--dpi=72'])->throw();
        $img = imagecreatefrompng($pngPath);
        $w = imagesx($img);
        $h = imagesy($img);
        $red = 0;

        for ($y = 0; $y < $h; $y += 2) {
            for ($x = 0; $x < $w; $x += 2) {
                $rgb = imagecolorat($img, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                if ($r > 200 && $g < 50 && $b < 50) {
                    $red++;
                }
            }
        }

        imagedestroy($img);

        return $red;
    } finally {
        @unlink($tmp);
        @unlink($pdfPath);
        @unlink($pngPath);
    }
}

it('pins Gotenberg to at least 9.17, disables JavaScript and blocks private outbound traffic in every Compose file and CI', function (string $file) {
    $path = dirname(base_path(), 2).'/'.$file;
    $yaml = file_get_contents($path);

    expect($yaml)->not->toBeFalse();
    preg_match('/^([ ]+)gotenberg:\n(\1  image:[^\n]*\n(?:\1  .*\n|\n)*)/m', $yaml, $match);
    $block = $match[2] ?? '';

    expect(preg_match('/^\s+image:\s*gotenberg\/gotenberg:(\d+\.\d+(?:\.\d+)?)\s*$/m', $block, $image))->toBe(1)
        ->and(version_compare($image[1], '9.17', '>='))->toBeTrue()
        ->and($block)
        ->toContain('CHROMIUM_DISABLE_JAVASCRIPT: "true"')
        ->toContain('OUTBOUND_DENY: "private"');
})->with([
    'docker-compose.yml',
    'docker-compose.coolify.yml',
    'docker-compose.coolify.preview.yml',
    '.github/workflows/ci.yml',
]);

it('does not execute scripts inside a contract or template when rendering a PDF', function () {
    requireGotenberg($this);

    $gotenberg = app(GotenbergClient::class);

    // Bypass DocumentRenderer::wrap() so Gotenberg's own JS-disable flag is verified independently of HTML sanitization.
    $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"></head><body>'
        .'<p>Vertragstext</p><div id="slot"></div>'
        .'<script>document.getElementById("slot").innerHTML=\'<div style="background:#ff0000;width:400px;height:400px">SCRIPT_RAN_MARKER</div>\';</script>'
        .'</body></html>';

    $pdf = $gotenberg->htmlToPdf($html);

    expect($pdf)->toStartWith('%PDF-')
        ->and(redPixelCount($pdf))->toBe(0)
        ->and(pdfReadableContent($pdf))->not->toContain('SCRIPT_RAN_MARKER');
});

/** Count pixels that differ between two single-page PDFs rendered via vips. */
function diffPixelCount(string $pdfA, string $pdfB): int
{
    $tmpA = tempnam(sys_get_temp_dir(), 'gotenberg-a-');
    $tmpB = tempnam(sys_get_temp_dir(), 'gotenberg-b-');
    file_put_contents($tmpA.'.pdf', $pdfA);
    file_put_contents($tmpB.'.pdf', $pdfB);

    try {
        Process::run(['vips', 'pdfload', $tmpA.'.pdf', $tmpA.'.png', '--dpi=72'])->throw();
        Process::run(['vips', 'pdfload', $tmpB.'.pdf', $tmpB.'.png', '--dpi=72'])->throw();
        $a = imagecreatefrompng($tmpA.'.png');
        $b = imagecreatefrompng($tmpB.'.png');
        $w = min(imagesx($a), imagesx($b));
        $h = min(imagesy($a), imagesy($b));
        $diff = 0;

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (imagecolorat($a, $x, $y) !== imagecolorat($b, $x, $y)) {
                    $diff++;
                }
            }
        }

        imagedestroy($a);
        imagedestroy($b);

        return $diff;
    } finally {
        foreach ([$tmpA, $tmpA.'.pdf', $tmpA.'.png', $tmpB, $tmpB.'.pdf', $tmpB.'.png'] as $file) {
            @unlink($file);
        }
    }
}

it('blocks internal addresses and local files when rendering a PDF', function () {
    requireGotenberg($this);

    $gotenberg = app(GotenbergClient::class);
    $frame = 'style="width:400px;height:120px;border:0"';
    $shell = static fn (string $body): string => '<!doctype html><html lang="de"><head><meta charset="utf-8"></head><body>'.$body.'</body></html>';

    // Bypass DocumentRenderer::wrap() so Gotenberg's own OUTBOUND_DENY rule is verified independently of HTML sanitization.
    $blankPdf = $gotenberg->htmlToPdf($shell(
        "<p>Vertragstext</p><iframe src=\"about:blank\" {$frame}></iframe><iframe src=\"about:blank\" {$frame}></iframe><iframe src=\"about:blank\" {$frame}></iframe>",
    ));

    $probePdf = $gotenberg->htmlToPdf($shell(
        '<p>Vertragstext</p>'
            ."<iframe src=\"http://127.0.0.1:3000/health\" {$frame}></iframe>"
            ."<iframe src=\"http://gotenberg:3000/health\" {$frame}></iframe>"
            ."<iframe src=\"file:///etc/passwd\" {$frame}></iframe>",
    ));

    expect($probePdf)->toStartWith('%PDF-')
        ->and(diffPixelCount($blankPdf, $probePdf))->toBe(0);

    $url = rtrim((string) config('services.gotenberg.url'), '/').'/forms/chromium/convert/url';
    foreach (['http://127.0.0.1:3000/health', 'http://gotenberg:3000/health', 'file:///etc/passwd'] as $target) {
        $response = Http::asMultipart()->attach('url', $target)->post($url);
        expect($response->status())->toBeGreaterThanOrEqual(400);
    }
});
