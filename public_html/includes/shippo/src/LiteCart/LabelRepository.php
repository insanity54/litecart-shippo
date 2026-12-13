<?php

declare(strict_types=1);

namespace LiteCartShippo\LiteCart;

use LiteCartShippo\Webhook\LabelRepositoryInterface;

final class LabelRepository implements LabelRepositoryInterface
{
    private static bool $schemaReady = false;

    public function __construct()
    {
        $this->ensureSchema();
    }

    public function ensureSchema(): void
    {
        if (self::$schemaReady) {
            return;
        }

        \database::query(
            'CREATE TABLE IF NOT EXISTS `' . DB_TABLE_PREFIX . 'shippo_labels` ('
            . ' `id` int(11) NOT NULL AUTO_INCREMENT,'
            . ' `order_id` int(11) NOT NULL DEFAULT 0,'
            . ' `shipment_id` varchar(64) NOT NULL DEFAULT \'\','
            . ' `rate_id` varchar(64) NOT NULL DEFAULT \'\','
            . ' `transaction_id` varchar(64) NOT NULL DEFAULT \'\','
            . ' `status` varchar(32) NOT NULL DEFAULT \'\','
            . ' `test` tinyint(1) NOT NULL DEFAULT 0,'
            . ' `carrier` varchar(32) NOT NULL DEFAULT \'\','
            . ' `service_level` varchar(64) NOT NULL DEFAULT \'\','
            . ' `amount` decimal(12,2) NOT NULL DEFAULT 0.00,'
            . ' `currency` char(3) NOT NULL DEFAULT \'\','
            . ' `tracking_number` varchar(64) NOT NULL DEFAULT \'\','
            . ' `tracking_url` varchar(512) NOT NULL DEFAULT \'\','
            . ' `label_url` text,'
            . ' `label_file_type` varchar(16) NOT NULL DEFAULT \'\','
            . ' `metadata` varchar(100) NOT NULL DEFAULT \'\','
            . ' `last_event` text,'
            . ' `refund_id` varchar(64) NOT NULL DEFAULT \'\','
            . ' `date_created` datetime NOT NULL,'
            . ' `date_updated` datetime NOT NULL,'
            . ' PRIMARY KEY (`id`),'
            . ' KEY `order_id` (`order_id`),'
            . ' KEY `transaction_id` (`transaction_id`),'
            . ' KEY `tracking_number` (`tracking_number`),'
            . ' KEY `status` (`status`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
        );

        self::$schemaReady = true;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $now = date('Y-m-d H:i:s');

        \database::query(
            'INSERT INTO `' . DB_TABLE_PREFIX . 'shippo_labels`'
            . ' (order_id, shipment_id, rate_id, transaction_id, status, test, carrier, service_level, amount, currency, tracking_number, tracking_url, label_url, label_file_type, metadata, last_event, refund_id, date_created, date_updated)'
            . ' VALUES ('
            . (int) ($data['order_id'] ?? 0) . ','
            . "'" . \database::input((string) ($data['shipment_id'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['rate_id'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['transaction_id'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['status'] ?? '')) . "',"
            . (!empty($data['test']) ? 1 : 0) . ','
            . "'" . \database::input((string) ($data['carrier'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['service_level'] ?? '')) . "',"
            . number_format((float) ($data['amount'] ?? 0), 2, '.', '') . ','
            . "'" . \database::input(strtoupper((string) ($data['currency'] ?? ''))) . "',"
            . "'" . \database::input((string) ($data['tracking_number'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['tracking_url'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['label_url'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['label_file_type'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['metadata'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['last_event'] ?? '')) . "',"
            . "'" . \database::input((string) ($data['refund_id'] ?? '')) . "',"
            . "'" . $now . "',"
            . "'" . $now . "'"
            . ');'
        );

        return (int) \database::insert_id();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        if ($id < 1) {
            return;
        }

        $allowed = [
            'shipment_id',
            'rate_id',
            'transaction_id',
            'status',
            'test',
            'carrier',
            'service_level',
            'amount',
            'currency',
            'tracking_number',
            'tracking_url',
            'label_url',
            'label_file_type',
            'metadata',
            'last_event',
            'refund_id',
        ];

        $sets = [];
        foreach ($allowed as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            if ($field === 'test') {
                $sets[] = '`test` = ' . (!empty($data[$field]) ? 1 : 0);
            } elseif ($field === 'amount') {
                $sets[] = '`amount` = ' . number_format((float) $data[$field], 2, '.', '');
            } else {
                $sets[] = '`' . $field . '` = \'' . \database::input((string) $data[$field]) . '\'';
            }
        }

        if ($sets === []) {
            return;
        }

        $sets[] = '`date_updated` = \'' . date('Y-m-d H:i:s') . '\'';

        \database::query(
            'UPDATE `' . DB_TABLE_PREFIX . 'shippo_labels` SET ' . implode(', ', $sets)
            . ' WHERE id = ' . (int) $id . ' LIMIT 1;'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByOrder(int $orderId): array
    {
        return $this->fetchAll(
            'WHERE order_id = ' . (int) $orderId . ' ORDER BY id DESC'
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $rows = $this->fetchAll('WHERE id = ' . (int) $id . ' LIMIT 1');

        return $rows[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPendingByOrder(int $orderId): ?array
    {
        $rows = $this->fetchAll(
            "WHERE order_id = " . (int) $orderId . " AND status = 'quoted' ORDER BY id DESC LIMIT 1"
        );

        return $rows[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByTrackingNumber(string $trackingNumber): ?array
    {
        if ($trackingNumber === '') {
            return null;
        }

        $rows = $this->fetchAll(
            "WHERE tracking_number = '" . \database::input($trackingNumber) . "' ORDER BY id DESC LIMIT 1"
        );

        return $rows[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByTransactionId(string $transactionId): ?array
    {
        if ($transactionId === '') {
            return null;
        }

        $rows = $this->fetchAll(
            "WHERE transaction_id = '" . \database::input($transactionId) . "' ORDER BY id DESC LIMIT 1"
        );

        return $rows[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(int $limit = 50, int $offset = 0, string $status = ''): array
    {
        $where = '';
        if ($status !== '') {
            $where = "WHERE status = '" . \database::input($status) . "'";
        }

        return $this->fetchAll(
            $where . ' ORDER BY id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
    }

    public function countAll(): int
    {
        $query = \database::query('SELECT COUNT(*) AS `total` FROM `' . DB_TABLE_PREFIX . 'shippo_labels`;');
        $row = \database::fetch($query);

        return (int) ($row['total'] ?? 0);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateByTrackingNumber(string $trackingNumber, array $data): void
    {
        if ($trackingNumber === '') {
            return;
        }

        foreach ($this->fetchAll("WHERE tracking_number = '" . \database::input($trackingNumber) . "'") as $row) {
            $this->update((int) $row['id'], $data);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateByTransactionId(string $transactionId, array $data): void
    {
        if ($transactionId === '') {
            return;
        }

        foreach ($this->fetchAll("WHERE transaction_id = '" . \database::input($transactionId) . "'") as $row) {
            $this->update((int) $row['id'], $data);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $clause): array
    {
        $query = \database::query(
            'SELECT * FROM `' . DB_TABLE_PREFIX . 'shippo_labels` ' . $clause . ';'
        );

        $rows = [];
        while ($row = \database::fetch($query)) {
            $row['id'] = (int) $row['id'];
            $row['order_id'] = (int) $row['order_id'];
            $row['test'] = (int) $row['test'];
            $row['amount'] = (float) $row['amount'];
            $rows[] = $row;
        }

        return $rows;
    }
}
