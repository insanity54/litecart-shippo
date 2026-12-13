<?php

declare(strict_types=1);

namespace LiteCartShippo;

use LiteCartShippo\Http\Response;
use RuntimeException;

final class ApiException extends RuntimeException
{
    private ?int $statusCode;
    private ?string $responseBody;

    public function __construct(string $message, ?int $statusCode = null, ?string $responseBody = null)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->responseBody = $responseBody;
    }

    public static function fromResponse(Response $response): self
    {
        $data = $response->json();
        $message = null;

        if (isset($data['detail']) && is_string($data['detail'])) {
            $message = $data['detail'];
        } elseif (isset($data['message']) && is_string($data['message'])) {
            $message = $data['message'];
        } elseif (isset($data['messages'][0]['text']) && is_string($data['messages'][0]['text'])) {
            $message = $data['messages'][0]['text'];
        }

        if ($message === null || trim($message) === '') {
            $message = 'Shippo API request failed with HTTP status ' . $response->statusCode . '.';
        }

        return new self($message, $response->statusCode, $response->body);
    }

    public function statusCode(): ?int
    {
        return $this->statusCode;
    }

    public function responseBody(): ?string
    {
        return $this->responseBody;
    }
}
