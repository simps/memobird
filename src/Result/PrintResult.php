<?php

declare(strict_types=1);

namespace Simps\Memobird\Result;

final class PrintResult
{
    public function __construct(
        public readonly string $printContentId,
        public readonly bool $printed,
        public readonly string $deviceId,
    ) {
    }
}
