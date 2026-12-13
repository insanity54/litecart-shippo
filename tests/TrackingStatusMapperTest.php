<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use LiteCartShippo\Domain\TrackingStatusMapper;
use PHPUnit\Framework\TestCase;

final class TrackingStatusMapperTest extends TestCase
{
    public function testItMapsShippoStatusesToLiteCartStates(): void
    {
        self::assertSame('dispatched', TrackingStatusMapper::fromTracking('TRANSIT', 'package_accepted'));
        self::assertSame('in_transit', TrackingStatusMapper::fromTracking('TRANSIT', 'package_arrived'));
        self::assertSame('in_transit', TrackingStatusMapper::fromTracking('TRANSIT', 'out_for_delivery'));
        self::assertSame('in_transit', TrackingStatusMapper::fromTracking('TRANSIT', null));
        self::assertSame('delayed', TrackingStatusMapper::fromTracking('TRANSIT', 'delayed'));
        self::assertSame('delivered', TrackingStatusMapper::fromTracking('DELIVERED', 'delivered'));
        self::assertSame('returned', TrackingStatusMapper::fromTracking('RETURNED', 'return_to_sender'));
    }

    public function testItLeavesUninformativeStatusesAlone(): void
    {
        // Label created, carrier has not accepted the package yet.
        self::assertNull(TrackingStatusMapper::fromTracking('PRE_TRANSIT', 'information_received'));
        self::assertNull(TrackingStatusMapper::fromTracking('UNKNOWN', null));
        self::assertNull(TrackingStatusMapper::fromTracking('FAILURE', 'package_lost'));
        self::assertNull(TrackingStatusMapper::fromTracking('', null));
    }

    public function testItMapsTrackingStatusObjectsFromWebhooks(): void
    {
        // track_updated payloads carry substatus as an object; the
        // tracking API may return a plain string code.
        self::assertSame('dispatched', TrackingStatusMapper::targetStateFor([
            'status' => 'TRANSIT',
            'substatus' => ['code' => 'package_accepted', 'text' => 'Accepted.'],
        ]));
        self::assertSame('in_transit', TrackingStatusMapper::targetStateFor([
            'status' => 'TRANSIT',
            'substatus' => ['code' => 'package_arrived'],
        ]));
        self::assertSame('delayed', TrackingStatusMapper::targetStateFor([
            'status' => 'TRANSIT',
            'substatus' => 'delayed',
        ]));
        self::assertSame('delivered', TrackingStatusMapper::targetStateFor(['status' => 'DELIVERED']));
        self::assertNull(TrackingStatusMapper::targetStateFor([
            'status' => 'PRE_TRANSIT',
            'substatus' => ['code' => 'information_received'],
        ]));
        self::assertNull(TrackingStatusMapper::targetStateFor([]));
    }

    public function testMappingIsCaseInsensitive(): void
    {
        self::assertSame('dispatched', TrackingStatusMapper::fromTracking('transit', 'Package_Accepted'));
        self::assertSame('delivered', TrackingStatusMapper::fromTracking('delivered', null));
    }

    public function testItOnlyAppliesForwardMoves(): void
    {
        // Carrier acceptance -> Dispatched, from pre-dispatch states only.
        self::assertTrue(TrackingStatusMapper::shouldApply('processing', 'dispatched'));
        self::assertTrue(TrackingStatusMapper::shouldApply('ready', 'dispatched'));
        self::assertFalse(TrackingStatusMapper::shouldApply('in_transit', 'dispatched'));
        self::assertFalse(TrackingStatusMapper::shouldApply('delivered', 'dispatched'));

        // Movement -> In Transit / Delayed.
        self::assertTrue(TrackingStatusMapper::shouldApply('dispatched', 'in_transit'));
        self::assertTrue(TrackingStatusMapper::shouldApply('in_transit', 'delayed'));
        self::assertTrue(TrackingStatusMapper::shouldApply('delayed', 'in_transit'));
        self::assertFalse(TrackingStatusMapper::shouldApply('delivered', 'in_transit'));
        self::assertFalse(TrackingStatusMapper::shouldApply('returned', 'in_transit'));

        // Final states apply from the shipping flow, never over
        // cancelled/completed orders, and are stable once reached.
        self::assertTrue(TrackingStatusMapper::shouldApply('in_transit', 'delivered'));
        self::assertTrue(TrackingStatusMapper::shouldApply('dispatched', 'returned'));
        self::assertFalse(TrackingStatusMapper::shouldApply('cancelled', 'delivered'));
        self::assertFalse(TrackingStatusMapper::shouldApply('completed', 'returned'));
        self::assertFalse(TrackingStatusMapper::shouldApply('delivered', 'delivered'));
        self::assertFalse(TrackingStatusMapper::shouldApply('returned', 'returned'));

        self::assertFalse(TrackingStatusMapper::shouldApply('processing', 'bogus_state'));

        // Fresh checkout orders have no status assigned yet (LiteCart
        // status 0); shipping events still apply to them.
        self::assertTrue(TrackingStatusMapper::shouldApply('', 'dispatched'));
        self::assertTrue(TrackingStatusMapper::shouldApply('', 'in_transit'));
        self::assertTrue(TrackingStatusMapper::shouldApply('', 'delayed'));
    }
}
