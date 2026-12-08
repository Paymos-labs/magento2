<?php

declare(strict_types=1);

namespace Paymos\Payment\Service;

use Magento\Framework\App\ResourceConnection;

/**
 * paymos_payment_invoice-backed snapshot store. Stores the amount/currency/
 * project snapshot at invoice-creation time so AmountGuard and the reverse
 * verifier have a trusted baseline, and so a changed order can renew its invoice.
 */
class InvoiceSnapshotRepository implements SnapshotRepositoryInterface
{
    private const TABLE = 'paymos_payment_invoice';
    private const LOCK_WAIT_SECONDS = 5;

    /** @var ResourceConnection */
    private $resource;

    private $locks = [];

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    public function synchronized(int $orderId, callable $action)
    {
        if (isset($this->locks[$orderId])) {
            $this->assertLocked($orderId);
            return $action();
        }
        $connection = $this->resource->getConnection();
        $schema = (string) ($connection->fetchOne('SELECT DATABASE()') ?: '');
        $name = 'paymos_order_' . sha1($schema . ':' . $this->resource->getTableName(self::TABLE) . ':' . $orderId);
        if ((int) $connection->fetchOne('SELECT GET_LOCK(?, ?)', [$name, self::LOCK_WAIT_SECONDS]) !== 1) {
            throw new \RuntimeException('Paymos order is being updated. Please retry.');
        }
        $this->locks[$orderId] = $name;
        try {
            $this->assertLocked($orderId);
            return $action();
        } finally {
            unset($this->locks[$orderId]);
            try {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
            } catch (\Throwable $e) {
                // Never mask an original exception when the DB connection has dropped.
            }
        }
    }

    public function assertLocked(int $orderId): void
    {
        if (!isset($this->locks[$orderId]) || (int) $this->resource->getConnection()->fetchOne(
            'SELECT IS_USED_LOCK(?) = CONNECTION_ID()', [$this->locks[$orderId]]
        ) !== 1) {
            throw new \RuntimeException('Paymos order lock was lost. Please retry.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public function save(array $row): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $data = [
            'order_id' => (int) $row['order_id'],
            'order_increment_id' => (string) $row['order_increment_id'],
            'external_order_id' => (string) $row['external_order_id'],
            'paymos_invoice_id' => (string) $row['paymos_invoice_id'],
            'environment' => (string) $row['environment'],
            'project_id' => (string) $row['project_id'],
            'amount' => (string) $row['amount'],
            'currency' => (string) $row['currency'],
            'payment_url' => (string) $row['payment_url'],
            'status' => (string) $row['status'],
            'renew_count' => (int) $row['renew_count'],
        ];

        // If a pre-POST pending intent row already exists for this exact
        // external_order_id (status = 'creating'), update it in place once the
        // server response arrives. Renewals carry a new external_order_id and
        // always insert a new row so prior invoice snapshots stay intact for
        // late webhooks.
        $existing = $this->findByExternalOrderId($data['external_order_id']);
        if (is_array($existing) && (string) ($existing['status'] ?? '') === 'creating') {
            $connection->update($table, $data, ['external_order_id = ?' => $data['external_order_id']]);
            return;
        }

        $connection->insert($table, $data);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByExternalOrderId(string $externalOrderId)
    {
        return $this->fetchRow('external_order_id', $externalOrderId);
    }

    /**
     * The most recent snapshot for the order (the live invoice).
     *
     * @return array<string, mixed>|null
     */
    public function findByOrderId(int $orderId)
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $select = $connection->select()
            ->from($table)
            ->where('order_id = ?', $orderId)
            ->order('entity_id DESC')
            ->limit(1);

        $row = $connection->fetchRow($select);

        return is_array($row) ? $row : null;
    }

    public function updateStatus(string $paymosInvoiceId, string $status): void
    {
        if ($paymosInvoiceId === '') {
            return;
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $connection->update(
            $table,
            ['status' => $status],
            ['paymos_invoice_id = ?' => $paymosInvoiceId,
                'status NOT IN (?)' => ['paid', 'paid_over', 'underpaid', 'expired', 'cancelled']]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findUnpaidRecent(int $limit, int $createdAfterUnix): array
    {
        return $this->findUnpaidRecentPage($limit, $createdAfterUnix, 0);
    }

    /**
     * Keyset-paginated lookup of non-terminal snapshots created within the
     * lookback window (plus bounded 7-day payment_review items so old review
     * rows cannot starve fresh orders). Timestamps are UTC (gmdate).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findUnpaidRecentPage(int $limit, int $createdAfterUnix, int $lastEntityId = 0): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $recentCutoff = gmdate('Y-m-d H:i:s', $createdAfterUnix);
        $reviewCutoff = gmdate('Y-m-d H:i:s', $createdAfterUnix - (6 * 86400));

        $select = $connection->select()
            ->from($table)
            ->where('status NOT IN (?)', ['paid', 'paid_over', 'underpaid', 'expired', 'cancelled', 'creating', 'create_failed']);

        if (method_exists($connection, 'quoteInto')) {
            $recentCond = $connection->quoteInto('created_at >= ?', $recentCutoff);
            $reviewCond = $connection->quoteInto("(status = 'payment_review' AND created_at >= ?)", $reviewCutoff);
            $select->where('(' . $recentCond . ' OR ' . $reviewCond . ')');
        } else {
            $select->where("(status = 'payment_review' OR created_at >= ?)", $recentCutoff);
        }

        if ($lastEntityId > 0) {
            $select->where('entity_id > ?', $lastEntityId);
        }

        $select->order('entity_id ASC')->limit($limit);

        $rows = $connection->fetchAll($select);

        return is_array($rows) ? $rows : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRow(string $column, string $value)
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $select = $connection->select()
            ->from($table)
            ->where($column . ' = ?', $value)
            ->limit(1);

        $row = $connection->fetchRow($select);

        return is_array($row) ? $row : null;
    }
}
