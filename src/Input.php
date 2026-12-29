<?php

declare(strict_types=1);

namespace Simps\Memobird;

use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\MissingExtensionException;

/** @internal */
final class Input
{
    public static function required(#[\SensitiveParameter] string $value, string $name): string
    {
        if (trim($value) === '') {
            throw new InvalidInputException("$name must not be blank.");
        }

        return $value;
    }

    public static function url(string $value): string
    {
        $parts = parse_url($value);
        if (
            !filter_var($value, FILTER_VALIDATE_URL)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user'])
        ) {
            throw new InvalidInputException('Expected an absolute HTTP(S) URL without credentials.');
        }

        return $value;
    }

    public static function text(string $text): string
    {
        if (str_contains($text, "\0") || preg_match('/[^\s\p{Z}\p{C}]/u', $text) !== 1) {
            throw new InvalidInputException('Text must be non-blank UTF-8 without null bytes.');
        }

        return $text;
    }

    public static function encode(string $utf8): string
    {
        if (!extension_loaded('iconv')) {
            throw new MissingExtensionException('Text and HTML encoding require ext-iconv.');
        }

        $gbk = @iconv('UTF-8', 'GBK', self::required($utf8, 'Content'));
        if ($gbk === false) {
            throw new InvalidInputException('Content must be valid UTF-8 and representable in GBK.');
        }

        return base64_encode($gbk);
    }

    /** @return array{positive-int, positive-int} */
    public static function imageSize(string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);
        if (
            !$size || $size[0] <= 0 || $size[1] <= 0
            || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
        ) {
            throw new InvalidInputException('Expected JPEG or PNG image bytes.');
        }

        return [$size[0], $size[1]];
    }
}
