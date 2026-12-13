<?php

declare(strict_types=1);

namespace LiteCartShippo\LiteCart;

use LiteCartShippo\Domain\OrderStatusUpdaterInterface;
use LiteCartShippo\Domain\TrackingStatusMapper;

/**
 * Applies a target order status `state` to a LiteCart order through
 * ent_order, so the change gets the usual treatment: a hidden system
 * comment, the customer notification if the status requests one, and
 * the stock actions configured on the status.
 */
final class OrderStatusUpdater implements OrderStatusUpdaterInterface
{
    public function applyToState(int $orderId, string $targetState): bool
    {
        if ($orderId < 1) {
            return false;
        }

        $targetStatusId = $this->statusIdForState($targetState);
        if ($targetStatusId < 1) {
            return false;
        }

        $order = new \ent_order($orderId);
        if (empty($order->data['id'])) {
            return false;
        }

        $currentStatusId = (int) ($order->data['order_status_id'] ?? 0);
        if ($currentStatusId === $targetStatusId) {
            return false;
        }

        $currentState = $this->stateForStatusId($currentStatusId);
        if (!TrackingStatusMapper::shouldApply($currentState, $targetState)) {
            return false;
        }

        $order->data['order_status_id'] = $targetStatusId;
        $order->save();

        return true;
    }

    private function statusIdForState(string $state): int
    {
        $query = \database::query(
            'SELECT id FROM `' . DB_TABLE_PREFIX . 'order_statuses`'
            . " WHERE state = '" . \database::input($state) . "'"
            . ' ORDER BY priority ASC, id ASC LIMIT 1;'
        );
        $row = \database::fetch($query);

        return (int) ($row['id'] ?? 0);
    }

    private function stateForStatusId(int $statusId): string
    {
        if ($statusId < 1) {
            return '';
        }

        $query = \database::query(
            'SELECT state FROM `' . DB_TABLE_PREFIX . 'order_statuses`'
            . ' WHERE id = ' . $statusId . ' LIMIT 1;'
        );
        $row = \database::fetch($query);

        return (string) ($row['state'] ?? '');
    }
}
