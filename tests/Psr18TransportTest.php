<?php

declare(strict_types=1);

namespace SimpsTest\Memobird;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Stream;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Simps\Memobird\Client;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\InvalidResponseException;
use Simps\Memobird\Exception\TransportException;
use Simps\Memobird\Http\Psr18Transport;
use Simps\Memobird\Http\TransportInterface;

final class Psr18TransportTest extends TestCase
{
    public function testExplicitRequestAndStreamFactories(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')
            ->willReturnCallback(static function (RequestInterface $request): Response {
                self::assertInstanceOf(Request::class, $request);
                self::assertInstanceOf(Stream::class, $request->getBody());
                self::assertSame('https://example.org/api/home/getprintstatus', (string) $request->getUri());
                self::assertStringContainsString('printcontentid=00012&ak=test%2Bkey', (string) $request->getBody());

                return new Response(200, [], '{"showapi_res_code":1,"printflag":1,"printcontentID":"00012"}');
            });

        $client = new Client(
            'test+key',
            baseUrl: 'https://example.org/api/',
            httpClient: new Psr18Transport($http, new Psr17Factory(), new HttpFactory()),
        );
        self::assertTrue($client->getPrintStatus('00012')->printed);
    }

    public function testPartialFactoryRequiresStreamFactory(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('stream factory');
        new Psr18Transport(
            $this->createStub(ClientInterface::class),
            $this->createStub(RequestFactoryInterface::class),
        );
    }

    public function testNetworkFailureDoesNotRetryOrExposeRequestDetails(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $error = new class ('request failed with ak=private-key') extends RuntimeException implements ClientExceptionInterface {
        };
        $http->expects(self::once())->method('sendRequest')->willThrowException($error);
        $client = new Client('private-key', httpClient: $http);
        try {
            $client->printPaper('dev-a', 8, 'do not repeat');
            self::fail('Expected a transport exception.');
        } catch (TransportException $e) {
            self::assertStringContainsString('PSR-18', $e->getMessage());
            self::assertStringNotContainsString('private-key', $e->getMessage());
            self::assertNull($e->getPrevious());
            self::assertNull($e->httpStatus);
        }
    }

    public function testEmptySuccessfulResponseIsInvalid(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willReturn(new Response(200));
        $this->expectException(InvalidResponseException::class);
        (new Client('key', httpClient: $http))->getPrintStatus(1);
    }

    public function testCustomTransportCanBeUsedWithoutPsrFactories(): void
    {
        $http = $this->createMock(TransportInterface::class);
        $http->expects(self::once())->method('post')
            ->with('https://open.memobird.cn/home/setuserbind', self::stringContains('useridentifying=a%2Bb'))
            ->willReturn([200, '{"showapi_res_code":1,"showapi_userid":8}']);

        self::assertSame(8, (new Client('key', httpClient: $http))->bind('dev-a', 'a+b'));
    }
}
