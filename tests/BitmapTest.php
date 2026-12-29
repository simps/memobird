<?php

declare(strict_types=1);

namespace SimpsTest\Memobird;

use GdImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Simps\Memobird\Bitmap;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\MissingExtensionException;

final class BitmapTest extends TestCase
{
    private function encodeImage(GdImage $image, bool $jpeg = false): string
    {
        ob_start();
        $jpeg ? imagejpeg($image) : imagepng($image);

        return ob_get_clean();
    }

    public function testOptionalGdDependency(): void
    {
        if (!extension_loaded('gd')) {
            $this->expectException(MissingExtensionException::class);
            $this->expectExceptionMessage('ext-gd');
        } else {
            $this->expectException(InvalidInputException::class);
        }
        Bitmap::fromImage('');
    }

    #[RequiresPhpExtension('gd')]
    public function testTopDownRowsBitOrderAndTransparency(): void
    {
        $image = imagecreatetruecolor(9, 2);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagesetpixel($image, 0, 0, 0xffffff);
        imagesetpixel($image, 8, 0, 0xffffff);
        imagesetpixel($image, 1, 1, 0x7f000000);
        $bitmap = Bitmap::fromImage($this->encodeImage($image));
        $bmp = base64_decode($bitmap->base64);
        self::assertSame('BM', substr($bmp, 0, 2));
        self::assertSame(70, strlen($bmp));
        self::assertSame(70, unpack('V', $bmp, 2)[1]);
        self::assertSame(62, unpack('V', $bmp, 10)[1]);
        self::assertSame(9, unpack('V', $bmp, 18)[1]);
        self::assertSame('feffffff', bin2hex(substr($bmp, 22, 4)));
        self::assertSame(1, unpack('v', $bmp, 28)[1]);
        self::assertSame('8080000040000000', bin2hex(substr($bmp, 62)));
        self::assertSame($bitmap->base64, Bitmap::fromBase64($bitmap->base64)->base64);
        $this->expectException(InvalidInputException::class);
        Bitmap::fromBase64(base64_encode(substr($bmp, 0, -1)));
    }

    #[RequiresPhpExtension('gd')]
    public function testJpegScalingAndStride(): void
    {
        $image = imagecreatetruecolor(100, 60);
        $bmp = base64_decode(Bitmap::fromImage($this->encodeImage($image, true), maxWidth: 35)->base64);
        self::assertSame(35, unpack('V', $bmp, 18)[1]);
        self::assertSame(pack('V', -21), substr($bmp, 22, 4));
        self::assertSame(62 + 8 * 21, strlen($bmp));
    }

    #[RequiresPhpExtension('gd')]
    public function testThreshold(): void
    {
        $image = imagecreatetruecolor(2, 1);
        imagesetpixel($image, 0, 0, 0x808080);
        imagesetpixel($image, 1, 0, 0x7f7f7f);
        $png = $this->encodeImage($image);
        self::assertSame(0x80, ord(base64_decode(Bitmap::fromImage($png)->base64)[62]));
        self::assertSame(0xc0, ord(base64_decode(Bitmap::fromImage($png, threshold: 127)->base64)[62]));
    }

    public static function invalidSettings(): iterable
    {
        yield 'zero width' => [0, 128];
        yield 'threshold too low' => [384, -1];
        yield 'threshold too high' => [384, 256];
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('invalidSettings')]
    public function testInvalidSettings(int $width, int $threshold): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('maxWidth');
        Bitmap::fromImage('unused', $width, $threshold);
    }

    #[RequiresPhpExtension('gd')]
    public function testRejectsOversizedPngBeforeDecoding(): void
    {
        $png = $this->encodeImage(imagecreatetruecolor(2, 1));
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('pixels');
        Bitmap::fromImage(substr_replace($png, pack('NN', 5000, 5000), 16, 8));
    }
}
