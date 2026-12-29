<?php

declare(strict_types=1);

namespace Simps\Memobird\Http;

use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\MissingExtensionException;
use Simps\Memobird\Exception\TransportException;
use Simps\Memobird\Input;

/** @internal */
final class CurlTransport
{
    private readonly string $baseUrl;

    public function __construct(
        string $baseUrl,
        private readonly float $connectTimeout,
        private readonly float $timeout,
    ) {
        if (!extension_loaded('curl')) {
            throw new MissingExtensionException('The Memobird client requires ext-curl.');
        }
        foreach ([$connectTimeout, $timeout] as $seconds) {
            if (!is_finite($seconds) || $seconds <= 0 || $seconds * 1000 > 2147483647) {
                throw new InvalidInputException('Timeouts must fit within 1 to 2,147,483,647 milliseconds.');
            }
        }
        if (strpbrk($baseUrl, '?#') !== false) {
            throw new InvalidInputException('The base URL cannot contain a query or fragment.');
        }
        $this->baseUrl = rtrim(Input::url($baseUrl), '/');
    }

    /** @param array<string, int|string> $fields */
    public function post(string $path, #[\SensitiveParameter] array $fields): string
    {
        $handle = curl_init($this->baseUrl . $path);
        if ($handle === false) {
            throw new TransportException('Could not initialize cURL.');
        }

        // Encode once so that Base64 "+" and "=" survive form decoding.
        $configured = curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil($this->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ceil($this->timeout * 1000),
        ]);
        if (!$configured) {
            throw new TransportException('Could not configure cURL.', curl_errno($handle));
        }

        // A failed response does not mean the printer did not receive the job.
        $body = curl_exec($handle);
        if (!is_string($body)) {
            $code = curl_errno($handle);
            throw new TransportException('cURL request failed: ' . curl_strerror($code), $code);
        }
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300) {
            throw new TransportException("Unexpected HTTP status $status.", httpStatus: $status);
        }

        return $body;
    }
}
