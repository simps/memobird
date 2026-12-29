<?php

declare(strict_types=1);

namespace SimpsTest\Memobird;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simps\Memobird\Bitmap;
use Simps\Memobird\Client;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\MissingExtensionException;
use Simps\Memobird\Paper;

final class InputTest extends TestCase
{
    public static function invalidInputs(): iterable
    {
        yield 'blank key' => [fn () => new Client(" \n")];
        yield 'file URL' => [fn () => new Client('key', 'file:///tmp')];
        yield 'query in base' => [fn () => new Client('key', 'https://example.org/?foo=bar')];
        yield 'credentials in base' => [fn () => new Client('key', 'https://user:pass@example.org/')];
        yield 'zero connect timeout' => [fn () => new Client('key', connectTimeout: 0)];
        yield 'negative timeout' => [fn () => new Client('key', timeout: -1)];
        yield 'nan timeout' => [fn () => new Client('key', timeout: NAN)];
        yield 'overflow timeout' => [fn () => new Client('key', timeout: PHP_FLOAT_MAX)];
        yield 'blank device' => [fn (Client $c) => $c->bind(' ', 'account')];
        yield 'blank user identifier' => [fn (Client $c) => $c->bind('dev', '')];
        yield 'blank print device' => [fn (Client $c) => $c->printPaper('', 8, 'ok')];
        yield 'invalid user ID' => [fn (Client $c) => $c->printPaper('dev', 0, 'ok')];
        yield 'blank task ID' => [fn (Client $c) => $c->getPrintStatus(' ')];
        yield 'blank content' => [fn (Client $c) => $c->printPaper('dev', 8, "\n")];
        yield 'empty paper' => [fn (Client $c) => $c->printPaper('dev', 8, new Paper())];
        yield 'empty HTML' => [fn (Client $c) => $c->printHtml('dev', 8, '')];
        yield 'non-HTTP URL' => [fn (Client $c) => $c->printUrl('dev', 8, 'ftp://example.org/file')];
        yield 'relative URL' => [fn (Client $c) => $c->printUrl('dev', 8, '/print')];
        yield 'invalid UTF-8' => [fn () => (new Paper())->text("\x80")];
        yield 'unrepresentable native text' => [fn () => (new Paper())->text('A🚀B')->content()];
        yield 'unrepresentable native request' => [fn (Client $c) => $c->printPaper('dev', 8, 'A🚀B')];
        yield 'Unicode whitespace' => [fn () => (new Paper())->text("　\u{200b}\n")];
        yield 'embedded NUL' => [fn () => (new Paper())->text("ab\0cd")];
        yield 'empty image' => [fn (Client $c) => $c->convertImage('')];
        yield 'wrong image' => [fn (Client $c) => $c->convertImage('not an image')];
        yield 'GIF not supported' => [fn (Client $c) => $c->convertImage("GIF89a\x01\x00\x01\x00\x80\x00\x00")];
        yield 'bad Base64' => [fn () => Bitmap::fromBase64('%%%')];
        yield 'not BMP' => [fn () => Bitmap::fromBase64(base64_encode('invalid'))];
        yield 'not monochrome' => [fn () => Bitmap::fromBase64(base64_encode('BM' . str_repeat("\0", 64)))];
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidInputBeforeNetwork(Closure $operation): void
    {
        $client = new Client('test', 'http://127.0.0.1:1');
        $this->expectException(InvalidInputException::class);
        $operation($client);
    }

    public function testSeparatorsAndWhitespaceInText(): void
    {
        $text = " |T:0|P:+/= \n";
        self::assertSame('T:' . base64_encode($text), (new Paper())->text($text)->content());
    }

    public function testFontRequiresFreeTypeAndAReadableFile(): void
    {
        if (function_exists('imagettftext') && function_exists('imagettfbbox')) {
            $this->expectException(InvalidInputException::class);
            $this->expectExceptionMessage('readable');
        } else {
            $this->expectException(MissingExtensionException::class);
            $this->expectExceptionMessage('ext-gd with FreeType');
        }
        new Client('key', font: __DIR__ . '/not-a-font.ttf');
    }
}
