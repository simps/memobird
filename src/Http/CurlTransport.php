<?php

declare(strict_types=1);

namespace Simps\Memobird\Http;

use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\MissingExtensionException;
use Simps\Memobird\Exception\TransportException;

final class CurlTransport implements TransportInterface
{
    public function __construct(
        private readonly float $connectTimeout = 3.0,
        private readonly float $timeout = 10.0,
    ) {
        if (!extension_loaded('curl')) {
            throw new MissingExtensionException('Install ext-curl or pass a PSR-18 client via httpClient.');
        }
        foreach ([$connectTimeout, $timeout] as $seconds) {
            if (!is_finite($seconds) || $seconds <= 0 || $seconds * 1000 > 2147483647) {
                throw new InvalidInputException('Timeouts must fit within 1 to 2,147,483,647 milliseconds.');
            }
        }
    }

    public function post(string $url, #[\SensitiveParameter] string $form): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new TransportException('Could not initialize cURL.');
        }

        $configured = curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $form,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . self::CONTENT_TYPE, 'Accept: ' . self::ACCEPT],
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

        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body];
    }
}
