<?php

declare(strict_types=1);

namespace LiteCartShippo\LiteCart;

final class RateCache
{
    private const TTL = 600;

    /**
     * @param array<string, mixed> $payload
     */
    public static function key(array $payload, string $currencyCode): string
    {
        return 'shippo_rates_' . sha1(json_encode([
            'payload' => $payload,
            'currency' => $currencyCode,
        ], JSON_UNESCAPED_SLASHES) ?: '');
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $key): ?array
    {
        $token = \cache::token($key, ['site', 'currency'], 'file', self::TTL);
        $data = \cache::get($token, self::TTL);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function set(string $key, array $data): void
    {
        $token = \cache::token($key, ['site', 'currency'], 'file', self::TTL);
        \cache::set($token, $data);
    }
}
