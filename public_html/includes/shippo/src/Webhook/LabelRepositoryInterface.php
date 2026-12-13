<?php

declare(strict_types=1);

namespace LiteCartShippo\Webhook;

interface LabelRepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function findByTrackingNumber(string $trackingNumber): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findByTransactionId(string $transactionId): ?array;

    /**
     * @param array<string, mixed> $data
     */
    public function updateByTrackingNumber(string $trackingNumber, array $data): void;

    /**
     * @param array<string, mixed> $data
     */
    public function updateByTransactionId(string $transactionId, array $data): void;
}
