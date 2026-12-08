<?php

declare(strict_types=1);

namespace Paymos\Payment\Tests;

use Paymos\Payment\Service\MagentoOrderGatewayInterface;
use Paymos\Payment\Service\SnapshotRepositoryInterface;
use Paymos\Webhook\EventStoreInterface;

/**
 * Faithful in-memory stand-in for the slice of Magento's DB AdapterInterface that
 * EventStore uses (insert / delete / update / select+fetchOne). It enforces the
 * event_id PRIMARY KEY (throwing DuplicateException on a repeat insert) and
 * honours the two distinct condition shapes EventStore issues:
 *   - delete($t, ['expires_at < ?' => $now]) — prune expired reservations
 *   - delete($t, ['event_id = ?'   => $id])  — drop one in-flight row
 *   - update($t, ['expires_at' => …], ['event_id = ?' => $id]) — extend a row
 * Each row is keyed by its event_id so the PK collision check is exact.
 */
final class FakeDbConnection
{
    /** @var array<string, array<string, mixed>> */
    public $rows = array();
    public $locks = array();
    public $databaseName = 'magento_test';
    public $lastLockName = '';
    public $lastLockTimeout = null;
    public $throwOnRelease = false;
    public $deleteWheres = array();

    /**
     * @param array<string, mixed> $bind
     */
    public function insert($table, array $bind)
    {
        $id = (string) $bind['event_id'];
        if (isset($this->rows[$id])) {
            throw new \Magento\Framework\DB\Adapter\DuplicateException('Duplicate entry ' . $id);
        }
        $this->rows[$id] = $bind;

        return 1;
    }

    /**
     * @param array<string, mixed> $bind
     * @param array<string, mixed>|string $where
     */
    public function update($table, array $bind, $where = '')
    {
        $affected = 0;
        foreach ($this->matchingIds($where) as $id) {
            $this->rows[$id] = array_merge($this->rows[$id], $bind);
            $affected++;
        }

        return $affected;
    }

    /**
     * @param array<string, mixed>|string $where
     */
    public function delete($table, $where = '')
    {
        $this->deleteWheres[] = $where;
        $affected = 0;
        foreach ($this->matchingIds($where) as $id) {
            unset($this->rows[$id]);
            $affected++;
        }

        return $affected;
    }

    public function select()
    {
        return new FakeDbSelect($this);
    }

    public function quoteInto($text, $value)
    {
        return str_replace('?', "'" . addslashes((string) $value) . "'", (string) $text);
    }

    public function fetchRow($select, array $bind = array())
    {
        if ($select instanceof FakeDbSelect) {
            $id = $select->whereValue();
            if (!isset($this->rows[$id])) {
                return false;
            }
            return $this->rows[$id];
        }

        return false;
    }

    public function fetchOne($select, array $bind = array())
    {
        if (is_string($select)) {
            if (strpos($select, 'SELECT DATABASE()') !== false) { return $this->databaseName; }
            if (strpos($select, 'GET_LOCK') !== false) {
                $this->lastLockName = (string) $bind[0];
                $this->lastLockTimeout = isset($bind[1]) ? (int) $bind[1] : null;
                $this->locks[$bind[0]] = true;
                return 1;
            }
            if (strpos($select, 'RELEASE_LOCK') !== false) {
                if ($this->throwOnRelease) {
                    throw new \RuntimeException('Connection gone during RELEASE_LOCK');
                }
                unset($this->locks[$bind[0]]);
                return 1;
            }
            if (strpos($select, 'IS_USED_LOCK') !== false) { return empty($this->locks[$bind[0]]) ? 0 : 1; }
        }
        if ($select instanceof FakeDbSelect) {
            $id = $select->whereValue();
            if (!isset($this->rows[$id])) {
                return false;
            }
            $column = $select->column();

            return $column === 'event_id' ? $id : (isset($this->rows[$id][$column]) ? $this->rows[$id][$column] : false);
        }

        return false;
    }

    /**
     * Resolve a where-clause map to the set of row keys (event ids) it matches,
     * emulating just the two operators EventStore relies on: equality on
     * `event_id` and a `<` comparison on `expires_at`.
     *
     * @param array<string, mixed>|string $where
     * @return array<int, string>
     */
    private function matchingIds($where)
    {
        if (!is_array($where)) {
            return array();
        }

        $ids = array();
        foreach ($this->rows as $id => $row) {
            if ($this->rowMatches($row, $where)) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    private function rowMatches(array $row, array $where)
    {
        foreach ($where as $condition => $value) {
            if ($condition === 'status NOT IN (?)') {
                if (in_array($row['status'], $value, true)) { return false; }
                continue;
            }
            if ($condition === 'paymos_invoice_id = ?') {
                if ($row['paymos_invoice_id'] !== $value) { return false; }
                continue;
            }
            if (strpos($condition, 'expires_at <') !== false) {
                if (!(isset($row['expires_at']) && (int) $row['expires_at'] < (int) $value)) {
                    return false;
                }
                continue;
            }
            if (strpos($condition, 'event_id =') !== false) {
                if ((string) ($row['event_id'] ?? '') !== (string) $value) {
                    return false;
                }
                continue;
            }
            if (strpos($condition, 'owner_token =') !== false) {
                if ((string) ($row['owner_token'] ?? '') !== (string) $value) {
                    return false;
                }
                continue;
            }

            // Unknown condition: be conservative and do not match.
            return false;
        }

        return true;
    }
}

/**
 * Tiny chainable select stub: only what EventStore::exists() builds.
 */
final class FakeDbSelect
{
    /** @var FakeDbConnection */
    private $connection;

    /** @var string */
    private $whereValue = '';

    /** @var string */
    private $column = 'event_id';

    public function __construct(FakeDbConnection $connection)
    {
        $this->connection = $connection;
    }

    public function from($table, $columns = '*')
    {
        $this->column = is_string($columns) && $columns !== '*' ? $columns : 'event_id';
        return $this;
    }

    public function column()
    {
        return $this->column;
    }

    public function where($condition, $value = null)
    {
        if ($value !== null) {
            $this->whereValue = (string) $value;
        }
        return $this;
    }

    public function limit($count = null, $offset = null)
    {
        return $this;
    }

    public function order($spec)
    {
        return $this;
    }

    public function whereValue()
    {
        return $this->whereValue;
    }
}

/**
 * Records order mutations so tests can assert what the mapper did, without a
 * Magento order. `is_paid` is mutated to true after an invoice so the roll-back
 * guard can be exercised across two events.
 */
final class FakeOrderGateway implements MagentoOrderGatewayInterface
{
    public $invoiceFailuresRemaining = 0;
    /** @var array<string, mixed>|null */
    private $order;

    /** @var array<int, array<string, mixed>> */
    public $calls = array();

    /** @var array<int, array<string, mixed>> */
    public $logs = array();

    /**
     * @param array<string, mixed>|null $order
     */
    public function __construct(?array $order = null)
    {
        $this->order = $order ?: array(
            'order_id' => 42,
            'store_id' => 1,
            'increment_id' => '100000042',
            'amount' => '100.00',
            'currency' => 'USD',
            'state' => 'new',
            'status' => 'pending_payment',
            'is_paid' => false,
        );
    }

    public function setPaid($paid)
    {
        if ($this->order !== null) {
            $this->order['is_paid'] = (bool) $paid;
        }
    }

    /**
     * @param int $storeId
     */
    public function setStoreId($storeId)
    {
        if ($this->order !== null) {
            $this->order['store_id'] = (int) $storeId;
        }
    }

    public function setAmount($amount, $currency = null)
    {
        if ($this->order !== null) {
            $this->order['amount'] = (string) $amount;
            if ($currency !== null) {
                $this->order['currency'] = (string) $currency;
            }
        }
    }

    public function clearOrder()
    {
        $this->order = null;
    }

    public function loadOrder(int $orderId)
    {
        return $this->order;
    }

    public function invoiceOrder(int $orderId, string $paidStatus, string $comment, string $transactionId, bool $notifyCustomer)
    {
        if ($this->invoiceFailuresRemaining > 0) {
            $this->invoiceFailuresRemaining--;
            throw new \RuntimeException('Injected native invoice save failure.');
        }
        if (!empty($this->order['is_paid'])) {
            return;
        }
        $this->calls[] = array(
            'op' => 'invoice',
            'order_id' => $orderId,
            'paid_status' => $paidStatus,
            'comment' => $comment,
            'transaction_id' => $transactionId,
            'notify' => $notifyCustomer,
        );
        $this->setPaid(true);
    }

    public function cancelOrder(int $orderId, string $comment)
    {
        $this->calls[] = array('op' => 'cancel', 'order_id' => $orderId, 'comment' => $comment);
    }

    public function setStatus(int $orderId, string $status, string $comment)
    {
        $this->calls[] = array('op' => 'status', 'order_id' => $orderId, 'status' => $status, 'comment' => $comment);
    }

    public function addComment(int $orderId, string $comment)
    {
        $this->calls[] = array('op' => 'comment', 'order_id' => $orderId, 'comment' => $comment);
    }

    /** @var array<int, array<string, string>> */
    public $paymentFlags = array();

    public function hasPaymentFlag(int $orderId, string $key): bool
    {
        return isset($this->paymentFlags[$orderId][$key])
            && $this->paymentFlags[$orderId][$key] !== '';
    }

    public function setPaymentFlag(int $orderId, string $key, string $value): void
    {
        $this->paymentFlags[$orderId][$key] = $value;
    }

    public function log(string $message, array $context = array())
    {
        $this->logs[] = array('level' => 'debug', 'message' => $message, 'context' => $context);
    }

    public function logFailure(string $message, array $context = array())
    {
        $this->logs[] = array('level' => 'warning', 'message' => $message, 'context' => $context);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function opsOfType($op)
    {
        $out = array();
        foreach ($this->calls as $call) {
            if ($call['op'] === $op) {
                $out[] = $call;
            }
        }

        return $out;
    }
}

/**
 * In-memory snapshot repository.
 */
final class InMemorySnapshotRepository implements SnapshotRepositoryInterface
{
    public $onLock;
    public $locked = [];
    public function synchronized(int $orderId, callable $action)
    {
        if ($this->onLock !== null) { $hook = $this->onLock; $this->onLock = null; $hook(); }
        $this->locked[$orderId] = true;
        try { return $action(); } finally { unset($this->locked[$orderId]); }
    }
    public function assertLocked(int $orderId): void
    {
        if (empty($this->locked[$orderId])) { throw new \RuntimeException('Order lock missing.'); }
    }
    public $statusFailuresRemaining = 0;
    /** @var array<int, array<string, mixed>> */
    public $rows = array();

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(array $rows = array())
    {
        $this->rows = array_values($rows);
    }

    public function save(array $row)
    {
        foreach ($this->rows as $i => $existing) {
            if ((string) $existing['external_order_id'] === (string) $row['external_order_id']
                && (string) ($existing['status'] ?? '') === 'creating') {
                $this->rows[$i] = $row;
                return;
            }
        }
        $this->rows[] = $row;
    }

    public function findByExternalOrderId(string $externalOrderId)
    {
        foreach ($this->rows as $row) {
            if ((string) $row['external_order_id'] === $externalOrderId) {
                return $row;
            }
        }

        return null;
    }

    public function findByOrderId(int $orderId)
    {
        $found = null;
        foreach ($this->rows as $row) {
            if ((int) $row['order_id'] === $orderId) {
                $found = $row;
            }
        }

        return $found;
    }

    public function updateStatus(string $paymosInvoiceId, string $status)
    {
        if ($this->statusFailuresRemaining > 0) {
            $this->statusFailuresRemaining--;
            throw new \RuntimeException('Injected snapshot update failure.');
        }
        foreach ($this->rows as $i => $row) {
            if ((string) $row['paymos_invoice_id'] === $paymosInvoiceId
                && !\Paymos\Plugin\StatusMapper::isFinalStatus((string) $row['status'])) {
                $this->rows[$i]['status'] = $status;
            }
        }
    }

    public function findUnpaidRecent(int $limit, int $createdAfterUnix)
    {
        $terminal = array('paid', 'paid_over', 'underpaid', 'expired', 'cancelled', 'creating', 'create_failed');
        $out = array();
        foreach ($this->rows as $row) {
            if (!in_array((string) $row['status'], $terminal, true)) {
                $out[] = $row;
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}

/**
 * Event store double that supports the full remember/commit/release contract so
 * tests can assert the in-flight lock is released on a processing failure.
 */
final class RecordingEventStore implements EventStoreInterface
{
    /** @var array<string, bool> */
    private $seen = array();

    /** @var string */
    private $pending = '';

    /** @var bool */
    public $committed = false;

    /** @var bool */
    public $released = false;

    public function remember($eventId, $ttlSeconds)
    {
        $eventId = (string) $eventId;
        if (isset($this->seen[$eventId])) {
            return false;
        }
        $this->seen[$eventId] = true;
        $this->pending = $eventId;

        return true;
    }

    public function commit()
    {
        $this->committed = true;
        $this->pending = '';
    }

    public function release()
    {
        if ($this->pending !== '') {
            unset($this->seen[$this->pending]);
            $this->pending = '';
        }
        $this->released = true;
    }
}

/**
 * Fake SDK Invoices resource for reverse-verify / reconcile.
 */
final class FakeInvoices
{
    /** @var array<int, array<string, mixed>> */
    public $createPayloads = array();

    /** @var array<string, mixed> */
    private $createResponse;

    /** @var array<string, mixed> */
    private $getResponse;

    /**
     * @param array<string, mixed> $createResponse
     * @param array<string, mixed> $getResponse
     */
    public function __construct(array $createResponse = array(), array $getResponse = array())
    {
        $this->createResponse = $createResponse ?: array(
            'invoice_id' => 'inv_123',
            'payment_url' => 'https://paymos.test/pay/inv_123',
            'status' => 'awaiting_client',
        );
        // Server trims trailing zeros on the wire ("100.00" -> "100"); the
        // snapshot keeps "100.00". Reverse-verify must treat them equal.
        $this->getResponse = $getResponse ?: array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array(
                'external_id' => '100000042-0',
                'amount' => '100',
                'currency' => 'USD',
            ),
        );
    }

    /** @var array<int, string> every call in order: "create", "get <id>", "cancel <id>" */
    public $calls = array();

    /** @var \Exception|null thrown by cancel() instead of answering */
    public $cancelException;

    /** @var \Exception|null thrown by get() instead of answering */
    public $getException;

    public function create(array $payload)
    {
        $this->calls[] = 'create';
        $this->createPayloads[] = $payload;
        return $this->createResponse;
    }

    public function get($invoiceId)
    {
        $this->calls[] = 'get ' . $invoiceId;
        if ($this->getException !== null) {
            throw $this->getException;
        }

        return $this->getResponse;
    }

    /**
     * Like the server (CancelInvoiceHandler): awaiting_client becomes
     * cancelled, a cancelled invoice answers again, anything else is a 409.
     */
    public function cancel($invoiceId, $reason)
    {
        $this->calls[] = 'cancel ' . $invoiceId;
        if ($this->cancelException !== null) {
            throw $this->cancelException;
        }
        $status = isset($this->getResponse['status']) ? (string) $this->getResponse['status'] : '';
        if ($status !== 'awaiting_client' && $status !== 'cancelled') {
            throw paymos_m2_api_error(409, 'invoice_cannot_be_cancelled', 'Invoice cannot be cancelled in status ' . $status . '.');
        }
        $this->getResponse['status'] = 'cancelled';

        return $this->getResponse;
    }
}

/** @return array<int, string> */
function paymos_m2_calls(FakeInvoices $invoices)
{
    return $invoices->calls;
}

function paymos_m2_api_error($status, $code, $detail)
{
    return \Paymos\Exception\ApiException::fromResponse($status, json_encode(array(
        'type' => 'https://paymos.io/errors/' . $code,
        'title' => 'Error',
        'status' => $status,
        'detail' => $detail,
        'code' => $code,
    )), array());
}

/**
 * Fake SDK Client exposing the fake Invoices resource.
 */
final class FakeClient
{
    /** @var FakeInvoices */
    public $invoices;

    public function __construct(?FakeInvoices $invoices = null)
    {
        $this->invoices = $invoices ?: new FakeInvoices();
    }

    public function invoices()
    {
        return $this->invoices;
    }
}


/**
 * ScopeConfig double with per-store overrides: values["<path>|<storeId>"]
 * win over values["<path>"] for the default scope.
 */
final class FakeScopeConfig implements \Magento\Framework\App\Config\ScopeConfigInterface
{
    /** @var array<string, mixed> */
    private $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values = array())
    {
        $this->values = $values;
    }

    public function getValue($path, $scope = null, $scopeId = null)
    {
        if ($scope === \Magento\Store\Model\ScopeInterface::SCOPE_WEBSITES && $scopeId !== null
            && array_key_exists($path . '|website:' . $scopeId, $this->values)) {
            return $this->values[$path . '|website:' . $scopeId];
        }
        if ($scopeId !== null && array_key_exists($path . '|' . $scopeId, $this->values)) {
            return $this->values[$path . '|' . $scopeId];
        }

        return array_key_exists($path, $this->values) ? $this->values[$path] : null;
    }

    public function isSetFlag($path, $scope = null, $scopeId = null)
    {
        return (bool) $this->getValue($path, $scope, $scopeId);
    }
}

final class FakeCredentialStore extends \Paymos\Payment\Service\CredentialStore
{
    public function __construct()
    {
        // deliberately skip the Magento-typed parent constructor
    }

    public function loadCredentials(): array
    {
        return array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.io',
                'api_key' => 'pk_test_abcdefghij',
                'api_secret' => 'rk_test_abcdefghij',
                'project_id' => 'prj_test123',
                'webhook_secret' => 'whsec_test_secret',
            ),
        );
    }

    public function loadState(): array
    {
        return array();
    }
}
