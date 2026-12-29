<?php

declare(strict_types=1);

namespace Simps\Memobird;

use DateTimeImmutable;
use DateTimeZone;
use Simps\Memobird\Exception\InvalidInputException;
use Simps\Memobird\Exception\InvalidResponseException;
use Simps\Memobird\Http\CurlTransport;
use Simps\Memobird\Http\Response;
use Simps\Memobird\Result\PrintResult;
use Simps\Memobird\Result\PrintStatus;

final class Client
{
    private readonly CurlTransport $http;

    public function __construct(
        #[\SensitiveParameter] private readonly string $accessKey,
        string $baseUrl = 'https://open.memobird.cn',
        float $connectTimeout = 3.0,
        float $timeout = 10.0,
    ) {
        Input::required($accessKey, 'Access Key');
        $this->http = new CurlTransport($baseUrl, $connectTimeout, $timeout);
    }

    public function bind(string $deviceId, string $userIdentifier): int
    {
        $response = $this->request('setuserbind', [
            'memobirdID' => Input::required($deviceId, 'Device ID'),
            'useridentifying' => Input::required($userIdentifier, 'User identifier'),
        ]);
        $userId = $response->integer('showapi_userid');
        if ($userId <= 0) {
            throw new InvalidResponseException('Expected a positive user ID.');
        }

        return $userId;
    }

    public function printPaper(string $deviceId, int $userId, string|Paper $content): PrintResult
    {
        $paper = is_string($content) ? (new Paper())->text($content) : $content;

        return $this->submit('printpaper', $deviceId, $userId, ['printcontent' => $paper->content()]);
    }

    public function printUrl(string $deviceId, int $userId, string $url): PrintResult
    {
        return $this->submit('printpaperFromUrl', $deviceId, $userId, ['printUrl' => Input::url($url)]);
    }

    public function printHtml(string $deviceId, int $userId, string $html): PrintResult
    {
        return $this->submit('printpaperFromHtml', $deviceId, $userId, ['printHtml' => Input::encode($html)]);
    }

    public function getPrintStatus(string|int $printContentId): PrintStatus
    {
        $response = $this->request('getprintstatus', [
            'printcontentid' => Input::required((string) $printContentId, 'Print content ID'),
        ]);

        return new PrintStatus($response->printContentId(), $response->integer('printflag') === 1);
    }

    /** Converts raw JPEG or PNG bytes via the Memobird API. */
    public function convertImage(string $bytes): Bitmap
    {
        Input::imageSize($bytes);
        $response = $this->request('getSignalBase64Pic', ['imgBase64String' => base64_encode($bytes)]);
        try {
            return Bitmap::fromBase64($response->text('result'));
        } catch (InvalidInputException $e) {
            throw new InvalidResponseException('The API returned an invalid bitmap.', previous: $e);
        }
    }

    /** @param array<string, string> $content */
    private function submit(string $action, string $deviceId, int $userId, array $content): PrintResult
    {
        if ($userId <= 0) {
            throw new InvalidInputException('User ID must be positive.');
        }
        $response = $this->request($action, [
            'memobirdID' => Input::required($deviceId, 'Device ID'),
            'userID' => $userId,
        ] + $content);

        return new PrintResult(
            $response->printContentId(),
            $response->integer('result') === 1,
            $response->text('smartguid'),
        );
    }

    /** @param array<string, int|string> $fields */
    private function request(string $action, array $fields): Response
    {
        $fields['ak'] = $this->accessKey;
        if ($action !== 'getSignalBase64Pic') {
            $fields['timestamp'] = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))
                ->format('Y-m-d H:i:s');
        }

        return new Response($this->http->post('/home/' . $action, $fields), $this->accessKey);
    }
}
