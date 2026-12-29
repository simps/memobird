<?php

declare(strict_types=1);

namespace Simps\Memobird\Http;

use JsonException;
use Simps\Memobird\Exception\ApiException;
use Simps\Memobird\Exception\InvalidResponseException;

/** @internal */
final class Response
{
    /** @var array<string, mixed> */
    private array $fields = [];

    public function __construct(#[\SensitiveParameter] string $body, #[\SensitiveParameter] string $accessKey)
    {
        try {
            $data = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            throw new InvalidResponseException('Invalid JSON response.', previous: $e);
        }
        if (!is_object($data)) {
            throw new InvalidResponseException('Expected a JSON object.');
        }

        // The specification uses both printcontentID and printcontentid.
        foreach (get_object_vars($data) as $key => $value) {
            $this->fields[strtolower(trim((string) $key))] = $value;
        }

        $code = $this->integer('showapi_res_code');
        if ($code !== 1) {
            $error = $this->fields['showapi_res_error'] ?? null;
            $message = is_string($error) && trim($error) !== '' ? $error : 'Memobird API request failed.';
            throw new ApiException(str_replace($accessKey, '[redacted]', $message), $code);
        }
    }

    public function integer(string $key): int
    {
        $value = $this->fields[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && (string) (int) $value === $value) {
            return (int) $value;
        }

        throw new InvalidResponseException("Missing or invalid integer field: $key.");
    }

    public function text(string $key): string
    {
        $value = $this->fields[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidResponseException("Missing or invalid string field: $key.");
        }

        return $value;
    }

    public function printContentId(): string
    {
        $id = $this->fields['printcontentid'] ?? null;

        return is_int($id) ? (string) $id : $this->text('printcontentid');
    }
}
