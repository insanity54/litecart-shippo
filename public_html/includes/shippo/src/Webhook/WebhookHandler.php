<?php

declare(strict_types=1);

namespace LiteCartShippo\Webhook;

use LiteCartShippo\Domain\OrderStatusUpdaterInterface;
use LiteCartShippo\Domain\TrackingStatusMapper;

final class WebhookHandler
{
    private LabelRepositoryInterface $labels;
    private ?OrderStatusUpdaterInterface $orderStatuses;

    public function __construct(LabelRepositoryInterface $labels, ?OrderStatusUpdaterInterface $orderStatuses = null)
    {
        $this->labels = $labels;
        $this->orderStatuses = $orderStatuses;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload): string
    {
        $event = (string) ($payload['event'] ?? '');
        $data = $payload['data'] ?? null;

        if (!is_array($data)) {
            // Real Shippo deliveries arrive as raw objects without the
            // {event, data} envelope shown in the docs examples (and
            // used by the portal's sample sender): a bare Tracking
            // object for track_updated, a bare Transaction object for
            // transaction events. Accept both shapes.
            if (self::isRawTrack($payload)) {
                $event = 'track_updated';
                $data = $payload;
            } elseif (self::isRawTransaction($payload)) {
                $event = 'transaction_updated';
                $data = $payload;
            } else {
                return 'ignored';
            }
        }

        switch ($event) {
            case 'track_updated':
                return $this->handleTrackingUpdate($data);

            case 'transaction_created':
            case 'transaction_updated':
                return $this->handleTransactionUpdate($data);

            default:
                return 'ignored';
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleTrackingUpdate(array $data): string
    {
        $trackingNumber = trim((string) ($data['tracking_number'] ?? ''));
        if ($trackingNumber === '') {
            return 'ignored';
        }

        $status = $data['tracking_status'] ?? null;
        if (is_string($status)) {
            // Some payloads carry only the status code, no substatus.
            $status = ['status' => $status];
        }

        if (!is_array($status)) {
            return 'ignored';
        }

        $update = [
            'status' => (string) ($status['status'] ?? 'UNKNOWN'),
            'last_event' => (string) json_encode([
                'status' => $status['status'] ?? null,
                'substatus' => $status['substatus'] ?? null,
                'status_details' => $status['status_details'] ?? null,
                'status_date' => $status['status_date'] ?? null,
                'location' => $status['location'] ?? null,
            ], JSON_UNESCAPED_SLASHES),
        ];

        if (!empty($data['tracking_url_provider'])) {
            $update['tracking_url'] = (string) $data['tracking_url_provider'];
        }

        // Resolve the label first so its order can be advanced below.
        // (findByTrackingNumber returns the most recently created row
        // for the number; updateByTrackingNumber refreshes them all.)
        $label = $this->labels->findByTrackingNumber($trackingNumber);

        $this->labels->updateByTrackingNumber($trackingNumber, $update);

        if ($this->orderStatuses !== null && is_array($label)) {
            $orderId = (int) ($label['order_id'] ?? 0);
            $targetState = TrackingStatusMapper::targetStateFor($status);

            if ($orderId > 0 && $targetState !== null) {
                $this->orderStatuses->applyToState($orderId, $targetState);
            }
        }

        return 'track_updated';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleTransactionUpdate(array $data): string
    {
        $transactionId = trim((string) ($data['object_id'] ?? ''));
        if ($transactionId === '') {
            return 'ignored';
        }

        $trackingStatus = $data['tracking_status'] ?? null;
        if (is_array($trackingStatus)) {
            $trackingStatus = $trackingStatus['status'] ?? null;
        }

        $update = [
            'status' => (string) ($data['status'] ?? 'UNKNOWN'),
        ];

        foreach ([
            'tracking_number' => 'tracking_number',
            'tracking_url' => 'tracking_url_provider',
            'label_url' => 'label_url',
        ] as $column => $key) {
            $value = (string) ($data[$key] ?? '');
            if ($value !== '') {
                $update[$column] = $value;
            }
        }

        if ($trackingStatus !== null) {
            $update['last_event'] = (string) json_encode(['tracking_status' => $trackingStatus], JSON_UNESCAPED_SLASHES);
        }

        $this->labels->updateByTransactionId($transactionId, $update);

        return 'transaction_updated';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function isRawTrack(array $payload): bool
    {
        return isset($payload['tracking_number'])
            && is_array($payload['tracking_status'] ?? null)
            && array_key_exists('tracking_history', $payload);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function isRawTransaction(array $payload): bool
    {
        return isset($payload['object_id'])
            && (array_key_exists('label_url', $payload) || array_key_exists('rate', $payload))
            && !array_key_exists('tracking_history', $payload);
    }
}
