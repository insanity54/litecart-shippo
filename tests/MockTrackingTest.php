<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use LiteCartShippo\Domain\MockTracking;
use PHPUnit\Framework\TestCase;

final class MockTrackingTest extends TestCase
{
    public function testMockNumbersMapStatusesToShippoMagicNumbers(): void
    {
        self::assertSame([
            'TRANSIT' => 'SHIPPO_TRANSIT',
            'DELIVERED' => 'SHIPPO_DELIVERED',
            'RETURNED' => 'SHIPPO_RETURNED',
            'PRE_TRANSIT' => 'SHIPPO_PRE_TRANSIT',
            'FAILURE' => 'SHIPPO_FAILURE',
            'UNKNOWN' => 'SHIPPO_UNKNOWN',
        ], MockTracking::numbers());
    }

    public function testTrackingNumberForNormalizesAndRejectsUnknownStatuses(): void
    {
        self::assertSame('SHIPPO_DELIVERED', MockTracking::trackingNumberFor('DELIVERED'));
        self::assertSame('SHIPPO_TRANSIT', MockTracking::trackingNumberFor(' transit '));
        self::assertNull(MockTracking::trackingNumberFor('bogus'));
        self::assertNull(MockTracking::trackingNumberFor(''));
    }

    public function testScenariosDescribeTheOrderOutcome(): void
    {
        $scenarios = MockTracking::scenarios();

        self::assertSame(array_keys(MockTracking::numbers()), array_keys($scenarios));
        self::assertStringContainsString('In Transit', $scenarios['TRANSIT']);
        self::assertStringContainsString('Delivered', $scenarios['DELIVERED']);
        self::assertStringContainsString('Returned', $scenarios['RETURNED']);
        self::assertStringContainsString('no order change', $scenarios['PRE_TRANSIT']);
    }

    public function testTargetLabelPicksNewestPurchasedLabel(): void
    {
        // Rows arrive newest-first (LabelRepository::findByOrder).
        $labels = [
            ['id' => 9, 'status' => 'quoted'],
            ['id' => 8, 'status' => 'SUCCESS'],
            ['id' => 7, 'status' => 'DELIVERED'],
        ];

        self::assertSame(8, MockTracking::targetLabel($labels)['id']);
    }

    public function testTargetLabelSkipsRefundsAndQuotedRows(): void
    {
        $labels = [
            ['id' => 10, 'status' => 'REFUND_SUCCESS'],
            ['id' => 9, 'status' => 'quoted'],
            ['id' => 8, 'status' => 'TRANSIT'],
        ];

        self::assertSame(8, MockTracking::targetLabel($labels)['id']);
        self::assertNull(MockTracking::targetLabel([
            ['id' => 11, 'status' => 'quoted'],
            ['id' => 12, 'status' => 'REFUND_PENDING'],
        ]));
        self::assertNull(MockTracking::targetLabel([]));
    }
}
