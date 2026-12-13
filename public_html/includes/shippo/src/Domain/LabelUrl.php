<?php

declare(strict_types=1);

namespace LiteCartShippo\Domain;

/**
 * Helpers for Shippo's signed label URLs.
 *
 * A transaction's `label_url` carries an `Expires` query parameter
 * (Unix timestamp). Once it passes, Shippo only issues a fresh URL
 * from `GET /transactions/{id}`, and only while the transaction is
 * less than a year old. See the "Download the label" section of
 * https://docs.goshippo.com/guides/generate-shipping-label
 */
final class LabelUrl
{
    public static function expiresAt(string $url): ?int
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return null;
        }

        parse_str($query, $params);
        $expires = $params['Expires'] ?? null;
        if (!is_string($expires) || !ctype_digit($expires)) {
            return null;
        }

        return (int) $expires;
    }

    public static function isExpired(string $url, ?int $now = null): bool
    {
        $expires = self::expiresAt($url);
        if ($expires === null) {
            return true;
        }

        return $expires <= ($now ?? time());
    }

    /**
     * Whether Shippo will still issue a fresh label URL for a
     * transaction created at $objectCreated (ISO 8601 or any
     * strtotime-parseable date): strictly less than 365 days old.
     */
    public static function canRefresh(string $objectCreated, ?int $now = null): bool
    {
        $created = strtotime($objectCreated);
        if ($created === false) {
            return false;
        }

        $now ??= time();

        return $created > $now - 365 * 86400;
    }
}
