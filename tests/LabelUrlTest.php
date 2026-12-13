<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use LiteCartShippo\Domain\LabelUrl;
use PHPUnit\Framework\TestCase;

final class LabelUrlTest extends TestCase
{
    private const NOW = 1767225600; // 2026-01-01T00:00:00Z

    public function testExpiresAtReadsTheExpiresQueryParameter(): void
    {
        self::assertSame(1893456000, LabelUrl::expiresAt('https://labels.test/tx.pdf?Expires=1893456000&Signature=x'));
        self::assertNull(LabelUrl::expiresAt('https://labels.test/tx.pdf?Signature=x'));
        self::assertNull(LabelUrl::expiresAt('https://labels.test/tx.pdf?Expires=soon'));
        self::assertNull(LabelUrl::expiresAt('https://labels.test/tx.pdf'));
    }

    public function testIsExpiredComparesAgainstNow(): void
    {
        self::assertFalse(LabelUrl::isExpired('https://labels.test/tx.pdf?Expires=' . (self::NOW + 3600), self::NOW));
        self::assertTrue(LabelUrl::isExpired('https://labels.test/tx.pdf?Expires=' . (self::NOW - 1), self::NOW));
        // No Expires parameter: Shippo's docs treat the URL as expired.
        self::assertTrue(LabelUrl::isExpired('https://labels.test/tx.pdf', self::NOW));
    }

    public function testCanRefreshWithinAYearOnly(): void
    {
        self::assertTrue(LabelUrl::canRefresh('2025-06-01T00:00:00Z', self::NOW));
        self::assertFalse(LabelUrl::canRefresh('2024-12-01T00:00:00Z', self::NOW));
        self::assertFalse(LabelUrl::canRefresh('not-a-date', self::NOW));
    }
}
