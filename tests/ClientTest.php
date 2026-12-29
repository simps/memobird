<?php

declare(strict_types=1);

namespace SimpsTest\Memobird;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Simps\Memobird\Bitmap;
use Simps\Memobird\Client;
use Simps\Memobird\Exception\ApiException;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\InvalidResponseException;
use Simps\Memobird\Exception\TransportException;
use Simps\Memobird\Paper;
use Simps\Memobird\TextRenderer;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

final class ClientTest extends TestCase
{
    use UsesFont;

    private const KEY = 'test-only+key/=&';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    private const BMP = 'Qk1CAAAAAAAAAD4AAAAoAAAAAQAAAP////8BAAEAAAAAAAQAAADEDgAAxA4AAAIAAAACAAAAAAAA//////8AAAAA';
    private const PRINTED = '{"showapi_res_code":1,"result":1,"smartGuid":"dev-a","printcontentid":345784}';

    /** @var resource */
    private static $server;
    private static string $file;
    private static string $url;
    private Client $client;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$url = "http://$address/";
        self::$file = tempnam(sys_get_temp_dir(), 'memobird-');
        self::$server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['MEMOBIRD_FIXTURE' => self::$file],
        );
        for ($i = 0; $i < 100; ++$i) {
            $probe = @stream_socket_client("tcp://$address", timeout: 0.1);
            if ($probe) {
                fclose($probe);

                return;
            }
            usleep(20000);
        }

        throw new RuntimeException('Could not start the local HTTP fixture.');
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        unlink(self::$file);
        unlink(self::$file . '.reply');
    }

    protected function setUp(): void
    {
        file_put_contents(self::$file, '');
        $this->client = new Client(self::KEY, self::$url);
    }

    public static function transports(): iterable
    {
        yield 'native cURL' => ['curl'];
        yield 'Guzzle PSR-18' => ['guzzle'];
        yield 'Symfony PSR-18' => ['symfony'];
    }

    private function useTransport(string $transport, string|TextRenderer|null $font = null): void
    {
        $httpClient = match ($transport) {
            'curl' => null,
            'guzzle' => new GuzzleClient(['timeout' => 3]),
            'symfony' => new Psr18Client(HttpClient::create(['timeout' => 3, 'max_redirects' => 0])),
        };
        $this->client = new Client(self::KEY, self::$url, httpClient: $httpClient, font: $font);
    }

    private function reply(string $body, int $status = 200, int $delay = 0): void
    {
        file_put_contents(self::$file . '.reply', json_encode([$status, $body, $delay], JSON_THROW_ON_ERROR));
    }

    private function requests(): array
    {
        return array_map(
            static fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file(self::$file, FILE_IGNORE_NEW_LINES),
        );
    }

    private function assertRequest(string $action, array $fields, int $index = 0): void
    {
        $request = $this->requests()[$index];
        self::assertSame('POST', $request['method']);
        self::assertSame('/home/' . $action, $request['url']);
        self::assertSame('application/x-www-form-urlencoded', $request['type']);
        self::assertSame('application/json', $request['accept']);
        $actual = $request['fields'];
        $fields['ak'] = self::KEY;
        if ($action !== 'getSignalBase64Pic') {
            $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $actual['timestamp'], new DateTimeZone('Asia/Shanghai'));
            self::assertInstanceOf(DateTimeImmutable::class, $time);
            self::assertLessThan(10, abs(time() - $time->getTimestamp()));
            $fields['timestamp'] = $actual['timestamp'];
        }
        ksort($fields);
        ksort($actual);
        self::assertSame($fields, $actual);
    }

    #[DataProvider('transports')]
    public function testBindPrintAndCheckStatus(string $transport): void
    {
        $this->useTransport($transport);
        $this->reply('{"showapi_res_code":1,"showapi_userid":"8"}');
        $userId = $this->client->bind('dev-a', 'customer+01');
        self::assertSame(8, $userId);
        $this->assertRequest('setuserbind', ['memobirdID' => 'dev-a', 'useridentifying' => 'customer+01']);

        $this->reply(self::PRINTED);
        $result = $this->client->printPaper('dev-a', $userId, '你好，咕咕机！');
        self::assertSame('345784', $result->printContentId);
        self::assertSame('dev-a', $result->deviceId);
        self::assertTrue($result->printed);
        $this->assertRequest('printpaper', [
            'memobirdID' => 'dev-a', 'userID' => '8', 'printcontent' => 'T:xOO6w6Osub65vrv6o6E=',
        ], 1);

        $this->reply('{" showapi_res_code":"1","printflag":"0","printcontentID":"345784"}');
        $status = $this->client->getPrintStatus($result->printContentId);
        self::assertFalse($status->printed);
        self::assertSame('345784', $status->printContentId);
        $this->assertRequest('getprintstatus', ['printcontentid' => '345784'], 2);

        $this->reply('{"showapi_res_code":1,"printflag":1,"printcontentid":345784}');
        self::assertTrue($this->client->getPrintStatus(345784)->printed);
        $this->assertRequest('getprintstatus', ['printcontentid' => '345784'], 3);
    }

    #[DataProvider('transports')]
    public function testConvertAndPrintWithoutDoubleEncoding(string $transport): void
    {
        $this->useTransport($transport);
        $this->reply(json_encode(['showapi_res_code' => 1, 'result' => self::BMP]));
        $bitmap = $this->client->convertImage(base64_decode(self::PNG));
        self::assertSame(self::BMP, $bitmap->base64);
        $this->assertRequest('getSignalBase64Pic', ['imgBase64String' => self::PNG]);

        $this->reply(self::PRINTED);
        $paper = (new Paper())->text("你好\n")->image($bitmap)->text('0');
        $this->client->printPaper('dev-a', 8, $paper);
        $this->assertRequest('printpaper', [
            'memobirdID' => 'dev-a', 'userID' => '8', 'printcontent' => 'T:xOO6wwo=|P:' . self::BMP . '|T:MA==',
        ], 1);
        $this->client->printPaper('dev-a', 8, (new Paper())->image($bitmap));
        $this->assertRequest('printpaper', [
            'memobirdID' => 'dev-a', 'userID' => '8', 'printcontent' => 'P:' . self::BMP,
        ], 2);
    }

    #[DataProvider('transports')]
    public function testUrlAndHtmlOnDifferentDevices(string $transport): void
    {
        $this->useTransport($transport);
        $this->reply('{"showapi_res_code":1,"result":0,"smartGuid":"dev-b","printcontentID":"00123"}');
        $url = 'https://example.com/a?text=abc%20def&n=2#page';
        $result = $this->client->printUrl('dev-b', 5, $url);
        self::assertFalse($result->printed);
        self::assertSame('00123', $result->printContentId);
        self::assertSame('dev-b', $result->deviceId);
        $this->assertRequest('printpaperFromUrl', ['memobirdID' => 'dev-b', 'userID' => '5', 'printUrl' => $url]);

        $this->reply(self::PRINTED);
        $this->client->printHtml('dev-a', 8, '<p>咕咕机</p>');
        $this->assertRequest('printpaperFromHtml', [
            'memobirdID' => 'dev-a', 'userID' => '8', 'printHtml' => 'PHA+ub65vrv6PC9wPg==',
        ], 1);
        self::assertStringContainsString('printHtml=PHA%2Bub65vrv6PC9wPg%3D%3D', $this->requests()[1]['body']);
    }

    #[RequiresFunction('imagettftext')]
    #[DataProvider('transports')]
    public function testFontConvertsOnlyTextInOneRequestPerPaper(string $transport): void
    {
        $this->reply(self::PRINTED);
        $this->useTransport($transport, $this->fontPath());
        $this->client->printPaper('dev-a', 8, 'welcome to you');
        $renderer = new TextRenderer($this->fontPath());
        $this->assertRequest('printpaper', [
            'memobirdID' => 'dev-a', 'userID' => '8', 'printcontent' => 'P:' . $renderer->render('welcome to you')->base64,
        ]);

        $renderer = new TextRenderer($this->fontPath(), width: 256, align: 'center');
        $this->useTransport($transport, $renderer);
        $paper = (new Paper())->text('你好')->image(Bitmap::fromBase64(self::BMP))->text('ABC 123');
        $this->client->printPaper('dev-a', 8, $paper);
        $this->assertRequest('printpaper', [
            'memobirdID' => 'dev-a', 'userID' => '8',
            'printcontent' => 'P:' . $renderer->render('你好')->base64 . '|P:' . self::BMP . '|P:' . $renderer->render('ABC 123')->base64,
        ], 1);
        self::assertCount(2, $this->requests());
        self::assertSame('T:xOO6ww==|P:' . self::BMP . '|T:QUJDIDEyMw==', $paper->content());
    }

    #[RequiresFunction('imagettftext')]
    public function testFontLeavesHtmlAndUrlUnchanged(): void
    {
        $this->reply(self::PRINTED);
        $this->useTransport('curl', $this->fontPath());
        $this->client->printHtml('dev-a', 8, '<p>咕咕机</p>');
        $this->client->printUrl('dev-a', 8, 'https://example.com/');
        $this->assertRequest('printpaperFromHtml', [
            'memobirdID' => 'dev-a', 'userID' => '8', 'printHtml' => 'PHA+ub65vrv6PC9wPg==',
        ]);
        $this->assertRequest('printpaperFromUrl', [
            'memobirdID' => 'dev-a', 'userID' => '8', 'printUrl' => 'https://example.com/',
        ], 1);
    }

    #[RequiresFunction('imagettftext')]
    public function testRenderingFailureNeverSubmitsPaper(): void
    {
        $renderer = new TextRenderer($this->fontPath(), width: 17);
        $this->useTransport('curl', $renderer);
        $this->expectException(InvalidInputException::class);
        try {
            $this->client->printPaper('dev-a', 8, (new Paper())->image(Bitmap::fromBase64(self::BMP))->text('W'));
        } finally {
            self::assertSame([], $this->requests());
        }
    }

    public function testLargeTaskIdPreserved(): void
    {
        $this->reply('{"showapi_res_code":1,"printflag":2,"printcontentID":12345678901234567890123}');
        $status = $this->client->getPrintStatus('12345678901234567890123');
        self::assertSame('12345678901234567890123', $status->printContentId);
        self::assertFalse($status->printed);
    }

    #[DataProvider('transports')]
    public function testApiErrorAndKeyRedaction(string $transport): void
    {
        $this->useTransport($transport);
        $this->reply(json_encode(['showapi_res_code' => 0, 'showapi_res_error' => '授权码过期 ' . self::KEY]));
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage('授权码过期 [redacted]');
        $this->client->bind('dev-a', 'account');
    }

    public static function badResponses(): iterable
    {
        yield 'empty' => [''];
        yield 'html' => ['<html>error</html>'];
        yield 'null' => ['null'];
        yield 'list' => ['[]'];
        yield 'missing code' => ['{}'];
        yield 'invalid code' => ['{"showapi_res_code":true}'];
        yield 'missing task' => ['{"showapi_res_code":1,"printflag":1}'];
        yield 'blank task' => ['{"showapi_res_code":1,"printcontentid":" ","printflag":1}'];
        yield 'bad flag' => ['{"showapi_res_code":1,"printcontentID":"1","printflag":"ok"}'];
    }

    #[DataProvider('badResponses')]
    public function testInvalidStatusResponse(string $response): void
    {
        $this->reply($response);
        $this->expectException(InvalidResponseException::class);
        $this->client->getPrintStatus('1');
    }

    public function testInvalidBindResponse(): void
    {
        $this->reply('{"showapi_res_code":1,"showapi_userid":0}');
        $this->expectException(InvalidResponseException::class);
        $this->client->bind('dev-a', 'visitor');
    }

    public function testInvalidBitmapResponse(): void
    {
        $this->reply('{"showapi_res_code":1,"result":"broken"}');
        $this->expectException(InvalidResponseException::class);
        $this->client->convertImage(base64_decode(self::PNG));
    }

    #[DataProvider('transports')]
    public function testHttpErrorAndRedirectAreNotRetried(string $transport): void
    {
        $this->useTransport($transport);
        foreach ([400, 503, 307] as $status) {
            $this->reply('error', $status);
            try {
                $this->client->printPaper('dev-a', 8, 'only once');
                self::fail('Expected HTTP error.');
            } catch (TransportException $e) {
                self::assertSame($status, $e->httpStatus);
                self::assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
        self::assertCount(3, $this->requests());
    }

    public function testTimeoutDoesNotRetryPrint(): void
    {
        $this->reply(self::PRINTED, delay: 300000);
        $client = new Client(self::KEY, self::$url, connectTimeout: 0.2, timeout: 0.1);
        try {
            $client->printPaper('dev-a', 8, 'only once');
            self::fail('Expected timeout.');
        } catch (TransportException $e) {
            self::assertSame(CURLE_OPERATION_TIMEDOUT, $e->getCode());
            self::assertNull($e->httpStatus);
        }
        usleep(250000);
        self::assertCount(1, $this->requests());
    }
}
