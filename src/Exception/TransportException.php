<?php

declare(strict_types=1);

namespace Simps\Memobird\Exception;

final class TransportException extends MemobirdException
{
    public function __construct(
        string $message,
        int $curlCode = 0,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message, $curlCode);
    }
}
