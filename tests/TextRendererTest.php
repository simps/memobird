<?php

declare(strict_types=1);

namespace SimpsTest\Memobird;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;
use Simps\Memobird\Bitmap;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Paper;
use Simps\Memobird\TextRenderer;

#[RequiresFunction('imagettftext')]
#[RequiresFunction('imagettfbbox')]
final class TextRendererTest extends TestCase
{
    use UsesFont;

    /** Read the monochrome pixels from the wire format, excluding row padding. */
    private function bounds(Bitmap $bitmap): array
    {
        $bmp = base64_decode($bitmap->base64, true);
        self::assertSame('BM', substr($bmp, 0, 2));
        self::assertSame(1, unpack('v', $bmp, 28)[1]);
        $width = unpack('V', $bmp, 18)[1];
        $stride = intdiv($width + 31, 32) * 4;
        $height = intdiv(strlen($bmp) - 62, $stride);
        self::assertSame(pack('V', -$height), substr($bmp, 22, 4));

        $left = $width;
        $right = -1;
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                if (!(ord($bmp[62 + $stride * $y + ($x >> 3)]) & (0x80 >> ($x & 7)))) {
                    $left = min($left, $x);
                    $right = max($right, $x);
                }
            }
        }
        self::assertGreaterThan($left, $right, 'The printed bitmap must contain black pixels.');

        return [$width, $height, $left, $right];
    }

    public static function layouts(): iterable
    {
        yield 'left' => ['left', 256];
        yield 'center' => ['center', 384];
        yield 'right' => ['right', 576];
        yield 'partial byte' => ['right', 241];
    }

    #[DataProvider('layouts')]
    public function testInkAlignmentWithinAsymmetricMargins(string $align, int $width): void
    {
        $renderer = new TextRenderer($this->fontPath(), width: $width, marginLeft: 13, marginRight: 24, align: $align);
        [$actual, , $left, $right] = $this->bounds($renderer->render('ABC 123'));
        self::assertSame($width, $actual);
        $leftSpace = $left - 13;
        $rightSpace = $width - 1 - 24 - $right;
        self::assertGreaterThanOrEqual(0, min($leftSpace, $rightSpace));
        match ($align) {
            'left' => self::assertSame(0, $leftSpace),
            'center' => self::assertLessThanOrEqual(1, abs($leftSpace - $rightSpace)),
            'right' => self::assertSame(0, $rightSpace),
        };
    }

    public function testItalicOpenTypeOverhangIsInsideRightMargin(): void
    {
        foreach ([
            '/System/Library/Fonts/Supplemental/STIXGeneralItalic.otf',
            '/usr/share/fonts/opentype/freefont/FreeSerifItalic.otf',
        ] as $font) {
            if (is_readable($font)) {
                $renderer = new TextRenderer($font, fontSize: 30, align: 'right', marginRight: 20);
                [, , , $right] = $this->bounds($renderer->render('f'));
                self::assertSame(384 - 20 - 1, $right);

                return;
            }
        }
        self::markTestSkipped('No italic OpenType font installed.');
    }

    public function testLineBreaksSpacingAndFontSize(): void
    {
        $renderer = new TextRenderer($this->fontPath(), lineSpacing: 7);
        [$width, $height] = $this->bounds($renderer->render('Hello'));
        self::assertSame(384, $width);
        [, $multi] = $this->bounds($renderer->render("Hello\r\n\rHello"));
        self::assertSame(3 * $height + 14, $multi);
        self::assertSame($renderer->render("Hello\nHello")->base64, $renderer->render("Hello\r\nHello")->base64);

        $large = new TextRenderer($this->fontPath(), fontSize: 30);
        [, $largeHeight] = $this->bounds($large->render('Hello'));
        self::assertGreaterThan($height, $largeHeight);
    }

    public function testWrapPreservesWordsAndLongRuns(): void
    {
        $font = $this->fontPath();
        $box = imagettfbbox(18, 0, $font, 'word A');
        $renderer = new TextRenderer($font, width: $box[2] - $box[0] + 16);
        self::assertSame($renderer->render("word\nABC")->base64, $renderer->render('word ABC')->base64);

        $box = imagettfbbox(18, 0, $font, 'W');
        $narrow = new TextRenderer($font, width: $box[2] - $box[0] + 17);
        self::assertSame(
            $narrow->render(implode("\n", array_fill(0, 100, 'W')))->base64,
            $narrow->render(str_repeat('W', 100))->base64,
        );
    }

    public function testTrailingSpacesAtFullWidthDoNotAddBlankLines(): void
    {
        $font = $this->fontPath();
        $box = imagettfbbox(18, 0, $font, 'ABC');
        $renderer = new TextRenderer($font, width: $box[2] - $box[0] + 16);
        self::assertSame($renderer->render('ABC')->base64, $renderer->render('ABC ')->base64);
        self::assertSame($renderer->render("ABC\nABC")->base64, $renderer->render("ABC \t\nABC  ")->base64);
    }

    public function testStopsWhenTheTextWouldExceedThePixelLimit(): void
    {
        $renderer = new TextRenderer($this->fontPath());
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('too large');
        $renderer->render('W' . str_repeat("\n", 100000));
    }

    public function testMixedTextAndUnicodeOutsideGbk(): void
    {
        $renderer = new TextRenderer($this->fontPath(), width: 192);
        [, $short] = $this->bounds($renderer->render('你好，咕咕机！'));
        [, $long] = $this->bounds($renderer->render(str_repeat('你好，咕咕机！ABC 123 ', 12)));
        self::assertGreaterThan(10 * $short, $long);

        $paper = (new Paper())->text("Cafe\u{0301}");
        self::assertStringStartsWith('P:', $paper->content($renderer));
        $this->expectException(InvalidInputException::class);
        $paper->content();
    }

    public static function invalidOptions(): iterable
    {
        yield 'font size' => [['fontSize' => 0]];
        yield 'no room' => [['width' => 16]];
        yield 'too narrow for a glyph' => [['width' => 17]];
        yield 'margin left' => [['marginLeft' => -1]];
        yield 'margin right' => [['marginRight' => -2]];
        yield 'line spacing' => [['lineSpacing' => -1]];
        yield 'unsupported alignment' => [['align' => 'justify']];
        yield 'excessive line spacing' => [['lineSpacing' => PHP_INT_MAX]];
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidLayout(array $options): void
    {
        $this->expectException(InvalidInputException::class);
        (new TextRenderer($this->fontPath(), ...$options))->render("W\nW");
    }

    public function testUnreadableFontFormat(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('FreeType');
        (new TextRenderer(__FILE__))->render('W');
    }

    public function testBlankInput(): void
    {
        $this->expectException(InvalidInputException::class);
        (new TextRenderer($this->fontPath()))->render("  \n　");
    }
}
