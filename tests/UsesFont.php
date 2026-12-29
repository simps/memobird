<?php

declare(strict_types=1);

namespace SimpsTest\Memobird;

trait UsesFont
{
    private function fontPath(): string
    {
        $override = getenv('MEMOBIRD_TEST_FONT');
        if ($override !== false && $override !== '') {
            return $override;
        }
        foreach ([
            '/System/Library/Fonts/Supplemental/Arial Unicode.ttf',
            '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            'C:/Windows/Fonts/msyh.ttc',
        ] as $path) {
            if (is_readable($path)) {
                return $path;
            }
        }

        self::markTestSkipped('Set MEMOBIRD_TEST_FONT to a local font file.');
    }
}
