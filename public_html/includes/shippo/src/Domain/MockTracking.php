<?php

declare(strict_types=1);

namespace LiteCartShippo\Domain;

/**
 * Shippo test-mode mock tracking.
 *
 * In test mode Shippo only tracks one fake carrier (`shippo`) with a
 * handful of magic tracking numbers, each reporting one static status.
 * Registering a mock number with the Shippo API makes Shippo POST a
 * real `track_updated` webhook to the store, which is how webhook
 * handling (and order-status advancement) is verified before going
 * live. Labels bought on real carriers in test mode get generated
 * numbers that never move, so they can never produce such an event.
 */
final class MockTracking
{
    /**
     * Tracking status => mock tracking number reporting that status.
     *
     * @var array<string, string>
     */
    private const NUMBERS = [
        'TRANSIT' => 'SHIPPO_TRANSIT',
        'DELIVERED' => 'SHIPPO_DELIVERED',
        'RETURNED' => 'SHIPPO_RETURNED',
        'PRE_TRANSIT' => 'SHIPPO_PRE_TRANSIT',
        'FAILURE' => 'SHIPPO_FAILURE',
        'UNKNOWN' => 'SHIPPO_UNKNOWN',
    ];

    /**
     * Tracking status => human-readable scenario description.
     *
     * @var array<string, string>
     */
    private const LABELS = [
        'TRANSIT' => 'TRANSIT — package on its way (order → In Transit)',
        'DELIVERED' => 'DELIVERED — package delivered (order → Delivered)',
        'RETURNED' => 'RETURNED — package returned (order → Returned)',
        'PRE_TRANSIT' => 'PRE_TRANSIT — label created, not yet accepted (no order change)',
        'FAILURE' => 'FAILURE — delivery failure (no order change)',
        'UNKNOWN' => 'UNKNOWN — no tracking info yet (no order change)',
    ];

    /**
     * @return array<string, string> Tracking status => mock tracking number.
     */
    public static function numbers(): array
    {
        return self::NUMBERS;
    }

    /**
     * @return array<string, string> Tracking status => scenario description.
     */
    public static function scenarios(): array
    {
        return self::LABELS;
    }

    public static function trackingNumberFor(string $status): ?string
    {
        return self::NUMBERS[strtoupper(trim($status))] ?? null;
    }

    /**
     * The label a simulation should rewrite: the newest purchased
     * (non-quoted, non-refunded) label row. Rows are expected
     * newest-first, as returned by LabelRepository::findByOrder()
     * (ORDER BY id DESC).
     *
     * @param list<array<string, mixed>> $labels
     * @return array<string, mixed>|null
     */
    public static function targetLabel(array $labels): ?array
    {
        foreach ($labels as $label) {
            $status = strtoupper((string) ($label['status'] ?? ''));

            if ($status === '' || $status === 'QUOTED' || str_starts_with($status, 'REFUND')) {
                continue;
            }

            return $label;
        }

        return null;
    }
}
