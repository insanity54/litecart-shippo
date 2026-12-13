<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests\Support;

use LiteCartShippo\Domain\OrderStatusUpdaterInterface;

final class FakeOrderStatusUpdater implements OrderStatusUpdaterInterface
{
    /** @var list<array{order_id: int, target_state: string}> */
    public array $calls = [];

    public function applyToState(int $orderId, string $targetState): bool
    {
        $this->calls[] = ['order_id' => $orderId, 'target_state' => $targetState];

        return true;
    }
}
