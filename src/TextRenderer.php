<?php

declare(strict_types=1);

namespace Simps\Memobird;

use GdImage;
use Generator;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\MissingExtensionException;

final class TextRenderer
{
    private readonly string $fontPath;
    /** @var positive-int */
    private readonly int $width;
    /** @var positive-int */
    private readonly int $availableWidth;

    /** Font size is in points. Width, line spacing and margins are in pixels. */
    public function __construct(
        string $fontPath,
        private readonly int $fontSize = 18,
        int $width = 384,
        private readonly int $lineSpacing = 6,
        private readonly int $marginLeft = 8,
        int $marginRight = 8,
        private readonly string $align = 'left',
    ) {
        if (!extension_loaded('gd') || !function_exists('imagettfbbox') || !function_exists('imagettftext')) {
            throw new MissingExtensionException('Text rendering requires ext-gd with FreeType support.');
        }
        if ($width < 1 || $fontSize < 1 || $lineSpacing < 0 || $marginLeft < 0 || $marginRight < 0
            || $width * max($fontSize, $lineSpacing) > Bitmap::MAX_PIXELS || $fontSize * $fontSize > Bitmap::MAX_PIXELS) {
            throw new InvalidInputException('Check the paper width, font size, margins and line spacing.');
        }
        $available = $width - $marginLeft - $marginRight;
        if ($available < 1) {
            throw new InvalidInputException('Margins must leave room for text.');
        }
        if (!in_array($align, ['left', 'center', 'right'], true)) {
            throw new InvalidInputException('Alignment must be left, center or right.');
        }
        $path = str_contains($fontPath, "\0") ? false : realpath($fontPath);
        if (!$path || !is_file($path) || !is_readable($path)) {
            throw new InvalidInputException('Provide the path to a readable local TTF or OTF font.');
        }
        $this->fontPath = $path;
        $this->width = $width;
        $this->availableWidth = $available;
    }

    public function render(string $text): Bitmap
    {
        Input::text($text);
        // A shared baseline keeps ascenders and descenders aligned, including across blank lines.
        $sample = $this->measure('Ag');
        $ascent = $sample['ascent'];
        $descent = $sample['descent'];
        $lines = [];
        $height = $lineHeight = 0;
        foreach ($this->wrap($text) as $line) {
            $box = $line === '' ? $sample : $this->measure($line);
            $ascent = max($ascent, $box['ascent']);
            $descent = max($descent, $box['descent']);
            $lines[] = [$line, $box['left'], $box['width']];
            // Allow for rounding at the top and bottom of FreeType's bounding box.
            $lineHeight = $ascent + $descent + 3;
            $height = count($lines) * $lineHeight + (count($lines) - 1) * $this->lineSpacing;
            if ($this->width * $height > Bitmap::MAX_PIXELS) {
                throw new InvalidInputException('Rendered text is too large. Split it into shorter sections.');
            }
        }

        $canvas = self::canvas($this->width, $height);
        // FreeType's advance can omit visible overhangs, especially on italic glyphs.
        // Draw into a padded strip and align the actual pixels that will print.
        $pad = $this->fontSize;
        $strip = self::canvas($this->availableWidth + 2 * $pad, $lineHeight);
        foreach ($lines as $index => [$line, $left, $width]) {
            if ($line === '') {
                continue;
            }
            imagefilledrectangle($strip, 0, 0, imagesx($strip) - 1, $lineHeight - 1, 0xffffff);
            if (!@imagettftext($strip, $this->fontSize, 0, $pad - $left, $ascent + 1, 0, $this->fontPath, $line)) {
                throw new InvalidInputException('FreeType could not render the text.');
            }
            $start = self::inkEdge($strip, 0, 1);
            $end = self::inkEdge($strip, min(imagesx($strip) - 1, $width + 2 * $pad), -1);
            if ($start === null || $end === null) {
                continue;
            }
            if (str_starts_with($line, ' ')) {
                $start = min($start, $pad);
            }
            $inkWidth = $end - $start + 1;
            $destWidth = min($inkWidth, $this->availableWidth);
            $space = $this->availableWidth - $destWidth;
            $x = $this->marginLeft + match ($this->align) {
                'center' => intdiv($space, 2),
                'right' => $space,
                default => 0,
            };
            $y = $index * ($lineHeight + $this->lineSpacing);
            imagecopyresampled($canvas, $strip, $x, $y, $start, 0, $destWidth, $lineHeight, $inkWidth, $lineHeight);
        }

        return Bitmap::fromCanvas($canvas, rejectBlank: true);
    }

    private static function canvas(int $width, int $height): GdImage
    {
        if ($width < 1 || $height < 1 || $width * $height > Bitmap::MAX_PIXELS) {
            throw new InvalidInputException('Invalid text bitmap dimensions.');
        }
        $canvas = imagecreatetruecolor($width, $height);
        if (!$canvas) {
            throw new InvalidInputException('GD could not allocate the text bitmap.');
        }
        imagefill($canvas, 0, 0, 0xffffff);

        return $canvas;
    }

    private static function inkEdge(GdImage $strip, int $x, int $step): ?int
    {
        $width = imagesx($strip);
        $height = imagesy($strip);
        for (; $x >= 0 && $x < $width; $x += $step) {
            for ($y = 0; $y < $height; ++$y) {
                if ((imagecolorat($strip, $x, $y) & 255) < 128) {
                    return $x;
                }
            }
        }

        return null;
    }

    /** @return Generator<int, string> */
    private function wrap(string $text): Generator
    {
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $text);
        $line = '';
        // Read one grapheme at a time so long input can stop as soon as the bitmap is full.
        for ($offset = 0; $offset < strlen($text);) {
            if (!preg_match('/\G\X/u', $text, $match, 0, $offset)) {
                throw new InvalidInputException('Could not split the text into printable characters.');
            }
            $character = $match[0];
            $offset += strlen($character);
            if ($character === "\n") {
                yield rtrim($line);
                $line = '';
                continue;
            }

            // Trailing spaces alone must not cause an extra line of paper.
            if ($character === ' ') {
                $line .= $character;
                continue;
            }
            $candidate = $line . $character;
            if ($this->fits($candidate)) {
                $line = $candidate;
                continue;
            }

            // Prefer a word boundary for Latin text. Long words and CJK wrap by glyph.
            if (preg_match('/^(.*\S) +([!-~]+)$/D', $candidate, $words) && $this->fits($words[2])) {
                yield $words[1];
                $line = $words[2];
                continue;
            }
            if (!$this->fits($character)) {
                throw new InvalidInputException('A character exceeds the printable width. Reduce the font size or margins.');
            }
            if (trim($line) !== '') {
                yield rtrim($line);
            }
            $line = $character;
        }
        yield rtrim($line);
    }

    private function fits(string $text): bool
    {
        return $this->measure($text)['width'] <= $this->availableWidth;
    }

    /** @return array{left: int, width: int, ascent: int, descent: int} */
    private function measure(string $text): array
    {
        $box = @imagettfbbox($this->fontSize, 0, $this->fontPath, $text);
        if (!$box || !is_int($box[0]) || !is_int($box[1]) || !is_int($box[2]) || !is_int($box[7])) {
            throw new InvalidInputException('FreeType could not read the font or measure the text.');
        }

        return [
            'left' => $box[0],
            'width' => $box[2] - $box[0],
            'ascent' => max(0, -$box[7]),
            'descent' => max(0, $box[1]),
        ];
    }
}
