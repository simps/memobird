<?php

declare(strict_types=1);

namespace Simps\Memobird\Http;

use GuzzleHttp\Psr7\HttpFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\TransportException;

final class Psr18Transport implements TransportInterface
{
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;

    public function __construct(
        private readonly ClientInterface $client,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        $this->requestFactory = $requestFactory ?? match (true) {
            $client instanceof RequestFactoryInterface => $client,
            class_exists(HttpFactory::class) => new HttpFactory(),
            class_exists(Psr17Factory::class) => new Psr17Factory(),
            default => throw new InvalidInputException(
                'Provide PSR-17 factories or install guzzlehttp/psr7 or nyholm/psr7.',
            ),
        };
        $this->streamFactory = $streamFactory ?? match (true) {
            $this->requestFactory instanceof StreamFactoryInterface => $this->requestFactory,
            $client instanceof StreamFactoryInterface => $client,
            default => throw new InvalidInputException('Provide a PSR-17 stream factory.'),
        };
    }

    public function post(string $url, #[\SensitiveParameter] string $form): array
    {
        try {
            $request = $this->requestFactory->createRequest('POST', $url)
                ->withHeader('Content-Type', self::CONTENT_TYPE)
                ->withHeader('Accept', self::ACCEPT)
                ->withBody($this->streamFactory->createStream($form));
            $response = $this->client->sendRequest($request);

            return [$response->getStatusCode(), (string) $response->getBody()];
        } catch (ClientExceptionInterface | \RuntimeException | \InvalidArgumentException $e) {
            // Upstream exception messages and request objects can contain the access key.
            throw new TransportException('PSR-18 request failed (' . get_debug_type($e) . ').');
        }
    }
}
