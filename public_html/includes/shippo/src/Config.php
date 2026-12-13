<?php

declare(strict_types=1);

namespace LiteCartShippo;

use InvalidArgumentException;

final class Config
{
    public const DEFAULT_BASE_URL = 'https://api.goshippo.com';
    public const DEFAULT_API_VERSION = '2018-02-08';

    private string $apiToken;
    private string $baseUrl;
    private string $apiVersion;
    private int $timeout;

    public function __construct(
        string $apiToken,
        string $baseUrl = self::DEFAULT_BASE_URL,
        string $apiVersion = self::DEFAULT_API_VERSION,
        int $timeout = 15
    ) {
        $apiToken = trim($apiToken);

        if ($apiToken === '') {
            throw new InvalidArgumentException('A Shippo API token is required.');
        }

        if ($timeout < 1) {
            throw new InvalidArgumentException('The Shippo request timeout must be at least one second.');
        }

        $this->apiToken = $apiToken;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiVersion = $apiVersion;
        $this->timeout = $timeout;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function fromArray(array $settings): self
    {
        $timeout = (int) ($settings['request_timeout'] ?? 15);
        if ($timeout < 1) {
            $timeout = 15;
        }

        $baseUrl = trim((string) ($settings['api_base_url'] ?? self::DEFAULT_BASE_URL));
        if ($baseUrl === '') {
            $baseUrl = self::DEFAULT_BASE_URL;
        }

        $apiVersion = trim((string) ($settings['api_version'] ?? self::DEFAULT_API_VERSION));
        if ($apiVersion === '') {
            $apiVersion = self::DEFAULT_API_VERSION;
        }

        return new self(
            (string) ($settings['api_token'] ?? ''),
            $baseUrl,
            $apiVersion,
            $timeout
        );
    }

    public function apiToken(): string
    {
        return $this->apiToken;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function apiVersion(): string
    {
        return $this->apiVersion;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    public function isTestMode(): bool
    {
        return str_starts_with($this->apiToken, 'shippo_test_');
    }
}
