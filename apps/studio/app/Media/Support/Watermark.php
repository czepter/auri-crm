<?php

namespace App\Media\Support;

use GdImage;

final class Watermark
{
    public const POSITIONS = ['bottom_right', 'center', 'tiled'];

    private const FONT = __DIR__.'/../../../resources/fonts/LiberationSans-Bold.ttf';

    private const ANGLE = 30;

    public function __construct(
        public readonly string $text,
        public readonly ?string $logoBytes = null,
        public readonly string $position = 'tiled',
    ) {}

    /** Trennt die zwischengespeicherten Bilder je Text, Position und Logo-Stand. */
    public function key(): string
    {
        return substr(sha1($this->text.'|'.$this->position.'|'.($this->logoBytes === null ? '' : sha1($this->logoBytes))), 0, 16);
    }

    public function paint(GdImage $image): void
    {
        imagealphablending($image, true);

        match ($this->position) {
            'bottom_right' => $this->paintBottomRight($image),
            'center' => $this->paintCenter($image),
            default => $this->paintTiled($image),
        };
    }

    private function paintTiled(GdImage $image): void
    {
        $mark = $this->logoBytes !== null ? $this->logoTile($image) : null;
        if ($mark !== null) {
            $this->tile($image, $mark);

            return;
        }

        if ($this->text !== '') {
            $this->tileText($image);
        }
    }

    private function paintCenter(GdImage $image): void
    {
        $mark = $this->logoBytes !== null ? $this->scaledLogo($image, 0.30, 0.45, 0.45) : null;
        if ($mark !== null) {
            $x = intdiv(imagesx($image) - imagesx($mark), 2);
            $y = intdiv(imagesy($image) - imagesy($mark), 2);
            imagecopy($image, $mark, $x, $y, 0, 0, imagesx($mark), imagesy($mark));

            return;
        }

        if ($this->text === '') {
            return;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $size = $this->fitTextSize(max(16, (int) round($width / 16)), (int) round($width * 0.85));
        [$minX, $minY, $textW, $textH] = $this->textMetrics($size);

        $x = intdiv($width - $textW, 2) - $minX;
        $y = intdiv($height - $textH, 2) - $minY;
        $this->drawText($image, $size, 0, $x, $y);
    }

    private function paintBottomRight(GdImage $image): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $margin = max(12, (int) round(min($width, $height) * 0.04));

        $mark = $this->logoBytes !== null ? $this->scaledLogo($image, 0.18, 0.25, 0.55) : null;
        if ($mark !== null) {
            $x = max(0, $width - $margin - imagesx($mark));
            $y = max(0, $height - $margin - imagesy($mark));
            imagecopy($image, $mark, $x, $y, 0, 0, imagesx($mark), imagesy($mark));

            return;
        }

        if ($this->text === '') {
            return;
        }

        $size = $this->fitTextSize(max(12, (int) round($width / 28)), max(40, $width - $margin * 2));
        [$minX, , $textW, , $maxY] = $this->textMetrics($size);

        $x = $width - $margin - $textW - $minX;
        $y = $height - $margin - $maxY;
        $this->drawText($image, $size, 0, $x, $y);
    }

    private function fitTextSize(int $size, int $maxWidth): int
    {
        [, , $textW] = $this->textMetrics($size);
        if ($textW > $maxWidth && $textW > 0) {
            return max(10, (int) floor($size * $maxWidth / $textW));
        }

        return $size;
    }

    /** @return array{int, int, int, int, int} [minX, minY, width, height, maxY] */
    private function textMetrics(int $size): array
    {
        $box = imagettfbbox($size, 0, self::FONT, $this->text);
        $xs = [$box[0], $box[2], $box[4], $box[6]];
        $ys = [$box[1], $box[3], $box[5], $box[7]];
        $minX = min($xs);
        $maxX = max($xs);
        $minY = min($ys);
        $maxY = max($ys);

        return [$minX, $minY, $maxX - $minX, $maxY - $minY, $maxY];
    }

    private function drawText(GdImage $image, int $size, int $angle, int $x, int $y): void
    {
        $light = imagecolorallocatealpha($image, 255, 255, 255, 72);
        $dark = imagecolorallocatealpha($image, 0, 0, 0, 96);

        imagettftext($image, $size, $angle, $x + 1, $y + 1, $dark, self::FONT, $this->text);
        imagettftext($image, $size, $angle, $x, $y, $light, self::FONT, $this->text);
    }

    private function tileText(GdImage $image): void
    {
        $width = imagesx($image);
        $size = max(14, (int) round($width / 22));
        $box = imagettfbbox($size, 0, self::FONT, $this->text);
        $stepX = (int) ($box[2] - $box[0]) + $size * 3;
        $stepY = $size * 7;

        foreach ($this->grid($image, $stepX, $stepY) as [$x, $y]) {
            $this->drawText($image, $size, self::ANGLE, $x, $y);
        }
    }

    private function tile(GdImage $image, GdImage $mark): void
    {
        $stepX = max(1, imagesx($mark) * 2);
        $stepY = max(1, imagesy($mark) * 2);

        foreach ($this->grid($image, $stepX, $stepY) as [$x, $y]) {
            imagecopy($image, $mark, $x, $y - imagesy($mark), 0, 0, imagesx($mark), imagesy($mark));
        }
    }

    /** @return iterable<array{int, int}> */
    private function grid(GdImage $image, int $stepX, int $stepY): iterable
    {
        $row = 0;

        for ($y = $stepY; $y < imagesy($image) + $stepY; $y += $stepY, $row++) {
            for ($x = ($row % 2) * intdiv($stepX, 2) - $stepX; $x < imagesx($image); $x += $stepX) {
                yield [$x, $y];
            }
        }
    }

    private function logoTile(GdImage $image): ?GdImage
    {
        $scaled = $this->scaledLogo($image, 1 / 6, 0.35, 0.45);
        if ($scaled === null) {
            return null;
        }

        $rotated = imagerotate($scaled, self::ANGLE, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);

        return $rotated;
    }

    private function scaledLogo(GdImage $image, float $widthRatio, float $maxHeightRatio, float $opacity): ?GdImage
    {
        $logo = @imagecreatefromstring((string) $this->logoBytes);
        if ($logo === false) {
            return null;
        }

        $srcW = max(1, imagesx($logo));
        $srcH = max(1, imagesy($logo));
        $targetW = max(48, (int) round(imagesx($image) * $widthRatio));
        $maxH = max(24, (int) round(imagesy($image) * $maxHeightRatio));
        $targetH = max(1, (int) round($srcH * ($targetW / $srcW)));

        if ($targetH > $maxH) {
            $targetH = max(1, $maxH);
            $targetW = max(1, (int) round($srcW * ($targetH / $srcH)));
        }

        $scaled = imagescale($logo, $targetW, $targetH);
        if ($scaled === false) {
            return null;
        }

        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);

        for ($y = 0; $y < imagesy($scaled); $y++) {
            for ($x = 0; $x < imagesx($scaled); $x++) {
                $rgba = imagecolorat($scaled, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                $newAlpha = 127 - (int) round((127 - $alpha) * $opacity);
                imagesetpixel($scaled, $x, $y, ($rgba & 0xFFFFFF) | ($newAlpha << 24));
            }
        }

        return $scaled;
    }
}
