<?php

declare(strict_types=1);

namespace LiteCartShippo\Webhook;

final class WebhookHandler
{
    private LabelRepositoryInterface $labels;

    public function __construct(LabelRepositoryInterface $labels)
    {
        $this->labels = $labels;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload): string
    {
        $event = (string) ($payload['event'] ?? '');
        $data = $payload['data'] ?? null;

        if (!is_array($data)) {
            return 'ignored';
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

        $this->labels->updateByTrackingNumber($trackingNumber, $update);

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
}
