<?php

declare(strict_types=1);

namespace Simps\Memobird\Http;

use Simps\Memobird\Exception\TransportException;

interface TransportInterface
{
    public const CONTENT_TYPE = 'application/x-www-form-urlencoded';
    public const ACCEPT = 'application/json';

    /**
     * Send the encoded form once, without redirects or automatic retries.
     *
     * @return array{int, string} HTTP status and raw response body
     * @throws TransportException If no HTTP response could be obtained.
     */
    public function post(string $url, #[\SensitiveParameter] string $form): array;
}
