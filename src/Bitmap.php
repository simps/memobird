<?php

declare(strict_types=1);

namespace Simps\Memobird;

use GdImage;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\MissingExtensionException;

final class Bitmap
{
    /** @internal */
    public const MAX_PIXELS = 16777216;

    private function __construct(public readonly string $base64)
    {
    }

    public static function fromBase64(string $base64): self
    {
        $bmp = base64_decode($base64, true);
        if ($bmp === false || strlen($bmp) < 62 || !str_starts_with($bmp, 'BM')
            || substr($bmp, 26, 8) !== "\x01\x00\x01\x00\x00\x00\x00\x00") {
            throw new InvalidInputException('Expected a Base64-encoded 1-bit BMP.');
        }
        $offset = self::readUint32($bmp, 10);
        $dib = self::readUint32($bmp, 14);
        if ($dib < 40 || $offset < 22 + $dib) {
            throw new InvalidInputException('Invalid BMP header.');
        }
        $width = self::readUint32($bmp, 18);
        $rawHeight = self::readUint32($bmp, 22);
        // Negative heights denote top-down bitmaps.
        $height = $rawHeight > 0x7fffffff ? 0x100000000 - $rawHeight : abs($rawHeight);
        if ($width < 1 || $height < 1 || intdiv($width + 31, 32) * 4 * $height > strlen($bmp) - $offset) {
            throw new InvalidInputException('Invalid or truncated BMP pixel data.');
        }

        return new self(base64_encode($bmp));
    }

    private static function readUint32(string $bmp, int $offset): int
    {
        $value = unpack('V', $bmp, $offset)[1] ?? null;
        if (!is_int($value)) {
            throw new InvalidInputException('Invalid BMP header.');
        }

        return $value;
    }

    public static function fromImage(string $bytes, int $maxWidth = 384, int $threshold = 128): self
    {
        if (!extension_loaded('gd')) {
            throw new MissingExtensionException('Local image conversion requires ext-gd. Alternatively, use Client::convertImage().');
        }
        if ($maxWidth < 1 || $threshold < 0 || $threshold > 255) {
            throw new InvalidInputException('maxWidth must be positive and threshold must be between 0 and 255.');
        }

        [$sourceWidth, $sourceHeight] = Input::imageSize($bytes);
        if ($sourceWidth * $sourceHeight > self::MAX_PIXELS) {
            throw new InvalidInputException('Local conversion supports up to 16,777,216 pixels.');
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            throw new InvalidInputException('GD could not decode this image.');
        }

        $width = min($maxWidth, $sourceWidth);
        $height = max(1, (int) round($sourceHeight * $width / $sourceWidth));
        $canvas = imagecreatetruecolor($width, $height);
        if (!$canvas) {
            throw new InvalidInputException('GD could not allocate the bitmap.');
        }
        // Composite transparent pixels onto white paper before thresholding.
        imagefill($canvas, 0, 0, 0xffffff);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);

        return self::fromCanvas($canvas, $threshold);
    }

    /** @internal Convert an opaque, true-color GD canvas to the printer's 1-bit format. */
    public static function fromCanvas(GdImage $canvas, int $threshold = 128, bool $rejectBlank = false): self
    {
        $width = imagesx($canvas);
        $height = imagesy($canvas);
        $hasInk = false;
        // The API sample uses a top-down DIB with a black/white palette and 4-byte row alignment.
        $stride = intdiv($width + 31, 32) * 4;
        $size = $stride * $height;
        $bmp = 'BM' . pack('VvvV', 62 + $size, 0, 0, 62)
            . pack('VVVvvVVVVVV', 40, $width, -$height, 1, 1, 0, $size, 3780, 3780, 2, 2)
            . "\x00\x00\x00\xff\xff\xff\xff\xff";

        for ($y = 0; $y < $height; ++$y) {
            $row = str_repeat("\0", $stride);
            for ($x = 0; $x < $width; ++$x) {
                $rgb = imagecolorat($canvas, $x, $y);
                $luma = 299 * (($rgb >> 16) & 255) + 587 * (($rgb >> 8) & 255) + 114 * ($rgb & 255);
                if ($luma >= $threshold * 1000) {
                    $row[$x >> 3] = chr(ord($row[$x >> 3]) | (0x80 >> ($x & 7)));
                } else {
                    $hasInk = true;
                }
            }
            $bmp .= $row;
        }

        if ($rejectBlank && !$hasInk) {
            throw new InvalidInputException('The text rendered as a blank bitmap. Check the font and size.');
        }

        return new self(base64_encode($bmp));
    }
}
