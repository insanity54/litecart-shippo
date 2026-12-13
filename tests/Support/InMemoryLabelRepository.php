<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests\Support;

use LiteCartShippo\Webhook\LabelRepositoryInterface;

final class InMemoryLabelRepository implements LabelRepositoryInterface
{
    /** @var list<array<string, mixed>> */
    public array $labels = [];

    /**
     * @param array<string, mixed> $label
     */
    public function add(array $label): void
    {
        $this->labels[] = $label;
    }

    public function findByTrackingNumber(string $trackingNumber): ?array
    {
        foreach ($this->labels as $label) {
            if (($label['tracking_number'] ?? '') === $trackingNumber) {
                return $label;
            }
        }

        return null;
    }

    public function findByTransactionId(string $transactionId): ?array
    {
        foreach ($this->labels as $label) {
            if (($label['transaction_id'] ?? '') === $transactionId) {
                return $label;
            }
        }

        return null;
    }

    public function updateByTrackingNumber(string $trackingNumber, array $data): void
    {
        foreach ($this->labels as $index => $label) {
            if (($label['tracking_number'] ?? '') === $trackingNumber) {
                $this->labels[$index] = array_merge($label, $data);
            }
        }
    }

    public function updateByTransactionId(string $transactionId, array $data): void
    {
        foreach ($this->labels as $index => $label) {
            if (($label['transaction_id'] ?? '') === $transactionId) {
                $this->labels[$index] = array_merge($label, $data);
            }
        }
    }
}
