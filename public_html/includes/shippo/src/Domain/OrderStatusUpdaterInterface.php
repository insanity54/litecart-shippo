<?php

declare(strict_types=1);

namespace LiteCartShippo\Domain;

interface OrderStatusUpdaterInterface
{
    /**
     * Move an order to the LiteCart order status whose `state` equals
     * $targetState, if that move is allowed (see
     * TrackingStatusMapper::shouldApply()). Returns true when the
     * order status actually changed.
     */
    public function applyToState(int $orderId, string $targetState): bool;
}
