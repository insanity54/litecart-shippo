<?php

declare(strict_types=1);

namespace LiteCartShippo\Domain;

/**
 * Maps Shippo tracking statuses onto LiteCart order status `state`
 * values (the machine-readable states of LiteCart's seeded order
 * statuses: dispatched, in_transit, delivered, returned, delayed...).
 *
 * Shippo tracking `status` is one of UNKNOWN, PRE_TRANSIT, TRANSIT,
 * DELIVERED, RETURNED, FAILURE; the finer event lives in `substatus`
 * (package_accepted, delayed, out_for_delivery, ...).
 */
final class TrackingStatusMapper
{
    /**
     * The LiteCart order status state for a Shippo tracking status,
     * or null when the tracking status should not change the order
     * (label created but not yet accepted, unknown, hard failure).
     */
    public static function fromTracking(string $status, ?string $substatus): ?string
    {
        $substatus = strtolower(trim((string) $substatus));

        return match (strtoupper(trim($status))) {
            'DELIVERED' => 'delivered',
            'RETURNED' => 'returned',
            'TRANSIT' => match ($substatus) {
                // The carrier has accepted the package.
                'package_accepted' => 'dispatched',
                // Moved on from the place of acceptance.
                'delayed' => 'delayed',
                default => 'in_transit',
            },
            default => null,
        };
    }

    /**
     * Target state for a Shippo `tracking_status` object as returned
     * by the tracking API and by `track_updated` webhooks. The
     * substatus arrives either as a string code or as an object with
     * a `code` field, depending on API version/source.
     *
     * @param array<string, mixed> $trackingStatus
     */
    public static function targetStateFor(array $trackingStatus): ?string
    {
        $substatus = $trackingStatus['substatus'] ?? null;
        $code = is_array($substatus)
            ? (isset($substatus['code']) && is_string($substatus['code']) ? $substatus['code'] : null)
            : (is_string($substatus) ? $substatus : null);

        return self::fromTracking((string) ($trackingStatus['status'] ?? ''), $code);
    }

    /**
     * Whether an automatic status change may be applied. Orders a
     * human has taken out of the shipping flow (cancelled/fraud,
     * completed, delivered, already returned) are never overridden,
     * and the order never moves backwards in the shipping flow.
     */
    public static function shouldApply(string $currentState, string $targetState): bool
    {
        $currentState = strtolower(trim($currentState));

        return match ($targetState) {
            // Carrier accepted the package: first shipping step. '' is
            // an order with no status assigned yet (fresh checkout
            // orders sit at status 0 until a human touches them).
            'dispatched' => in_array($currentState, ['', 'created', 'on_hold', 'ready', 'processing'], true),
            // On its way towards the customer.
            'in_transit', 'delayed' => in_array($currentState, ['', 'created', 'on_hold', 'ready', 'processing', 'dispatched', 'in_transit', 'delayed'], true),
            // Final states: apply from anywhere in the shipping flow,
            // but never resurrect a cancelled/completed order.
            'delivered', 'returned' => !in_array($currentState, ['cancelled', 'completed', $targetState], true),
            default => false,
        };
    }
}
