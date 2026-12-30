<?php

declare(strict_types=1);

namespace Paymos\Payment\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Locale\FormatInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Email\Sender\CreditmemoSender;
use Magento\Sales\Model\Order\InvoiceFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Invoice as InvoiceResource;
use Magento\Sales\Model\Service\CreditmemoService;
use Magento\Store\Model\ScopeInterface;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\NativeProjectionResult;
use Paymos\Plugin\RefundIntent;
use Paymos\Plugin\RefundStates;
use Paymos\Plugin\VerifiedRefund;

class RefundNativeGateway
{
    private const TOTAL_FIELDS = [
        'grand_total',
        'base_grand_total',
        'subtotal',
        'base_subtotal',
        'tax_amount',
        'base_tax_amount',
        'discount_amount',
        'base_discount_amount',
        'shipping_amount',
        'base_shipping_amount',
        'shipping_tax_amount',
        'base_shipping_tax_amount',
        'adjustment_positive',
        'adjustment_negative',
    ];

    private $resource;
    private $store;
    private $orders;
    private $invoices;
    private $creditmemos;
    private $service;
    private $sender;
    private $metadata;
    private $memoRepository;
    private $scopeConfig;
    private $localeFormat;
    private $orderResource;
    private $invoiceResource;
    private $historyRepository;
    private $finalizing;
    private $sending;

    public function __construct(
        ResourceConnection $resource,
        RefundIntentStore $store,
        OrderFactory $orders,
        InvoiceFactory $invoices,
        CreditmemoFactory $creditmemos,
        CreditmemoService $service,
        CreditmemoSender $sender,
        ProductMetadataInterface $metadata,
        CreditmemoRepositoryInterface $memoRepository,
        ScopeConfigInterface $scopeConfig,
        ?FormatInterface $localeFormat = null,
        ?OrderResource $orderResource = null,
        ?InvoiceResource $invoiceResource = null,
        ?OrderStatusHistoryRepositoryInterface $historyRepository = null
    ) {
        $this->resource = $resource;
        $this->store = $store;
        $this->orders = $orders;
        $this->invoices = $invoices;
        $this->creditmemos = $creditmemos;
        $this->service = $service;
        $this->sender = $sender;
        $this->metadata = $metadata;
        $this->memoRepository = $memoRepository;
        $this->scopeConfig = $scopeConfig;
        $this->localeFormat = $localeFormat;
        $this->orderResource = $orderResource;
        $this->invoiceResource = $invoiceResource;
        $this->historyRepository = $historyRepository;
    }

    public static function units($value): string
    {
        $value = AmountGuard::normalizeDecimal((string) $value);
        if ($value === null || !preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,4}))?$/D', $value, $parts)) {
            throw new \RuntimeException('refund_native_decimal_invalid');
        }
        $units = ltrim($parts[1] . str_pad($parts[2] ?? '', 4, '0'), '0');
        return $units === '' ? '0' : $units;
    }

    public function paymentKey(int $orderId): string
    {
        $payment = $this->row('sales_order_payment', 'parent_id = ?', [$orderId]);
        if ($payment === null || $payment['method'] !== 'paymos') {
            throw new \RuntimeException('refund_payment_mapping_invalid');
        }
        return 'magento2:' . $orderId . ':' . $payment['entity_id'];
    }

    public function isPaymos(int $orderId): bool
    {
        $payment = $this->row('sales_order_payment', 'parent_id = ?', [$orderId]);
        return $payment !== null && $payment['method'] === 'paymos';
    }

    public function entryOrderId(int $orderId, ?int $invoiceId): int
    {
        if ($orderId > 0 || $invoiceId === null) {
            return $orderId;
        }
        $invoice = $this->row('sales_invoice', 'entity_id = ?', [$invoiceId]);
        return $invoice === null ? 0 : (int) $invoice['order_id'];
    }

    public function findOrderForProviderInvoice(string $invoiceId): ?int
    {
        $row = $this->defaultDb()->fetchRow(
            'SELECT * FROM ' . $this->defaultTable('paymos_payment_invoice') . ' WHERE paymos_invoice_id = ?',
            [$invoiceId]
        );
        if (!is_array($row) || !isset($row['order_id'])) {
            return null;
        }
        return (int) $row['order_id'];
    }

    public function orderForProviderInvoice(string $invoiceId): int
    {
        $orderId = $this->findOrderForProviderInvoice($invoiceId);
        if ($orderId === null) {
            throw new \RuntimeException('refund_unbound_mapping_missing');
        }
        return $orderId;
    }

    public function identity(int $orderId): array
    {
        $key = $this->paymentKey($orderId);
        $this->store->assertLock($key);
        $order = $this->row('sales_order', 'entity_id = ?', [$orderId]);
        $snapshots = $this->defaultDb()->fetchAll(
            'SELECT * FROM ' . $this->defaultTable('paymos_payment_invoice') . ' WHERE order_id = ? ORDER BY entity_id DESC',
            [$orderId]
        );
        if ($order === null || !is_array($snapshots) || $snapshots === []) {
            throw new \RuntimeException('refund_mapping_ambiguous');
        }
        $paidSnapshots = [];
        foreach ($snapshots as $snapshot) {
            $status = (string) ($snapshot['status'] ?? '');
            if (in_array($status, ['paid', 'paid_over'], true)) {
                $paidSnapshots[] = $snapshot;
            } elseif (!in_array($status, ['expired', 'cancelled', 'underpaid'], true)) {
                throw new \RuntimeException('refund_mapping_ambiguous');
            }
        }
        if (count($paidSnapshots) !== 1) {
            throw new \RuntimeException('refund_mapping_ambiguous');
        }
        return ['order' => $order, 'snapshot' => $paidSnapshots[0], 'payment_key' => $key];
    }

    public function mapping(int $orderId): array
    {
        $mapping = $this->identity($orderId);
        $order = $mapping['order'];
        $snapshot = $mapping['snapshot'];
        $key = $mapping['payment_key'];
        $db = $this->store->connection();
        if (!in_array($snapshot['status'], ['paid', 'paid_over'], true)
            || self::units($order['total_paid'] ?? '0') === '0'
            || self::units($order['total_paid'] ?? '0') !== self::units($order['grand_total'] ?? '0')
            || self::units($order['base_total_paid'] ?? '0') !== self::units($order['base_grand_total'] ?? '0')
            || self::units($order['total_refunded'] ?? '0') !== '0'
            || self::units($order['base_total_refunded'] ?? '0') !== '0'
            || !in_array($order['state'], ['processing', 'complete'], true)
            || !AmountGuard::amountsEqual($snapshot['amount'], $order['grand_total'] ?? '0')
            || $snapshot['currency'] !== $order['order_currency_code']) {
            throw new \RuntimeException('refund_native_payment_not_original_full');
        }
        if ($db->fetchOne('SELECT COUNT(*) FROM ' . $this->table('sales_creditmemo') . ' WHERE order_id = ?', [$orderId])) {
            throw new \RuntimeException('refund_manual_creditmemo_present');
        }
        $invoices = $db->fetchAll('SELECT * FROM ' . $this->table('sales_invoice') . ' WHERE order_id = ?', [$orderId]);
        if (count($invoices) !== 1 || (string) $invoices[0]['state'] !== '2'
            || self::units($invoices[0]['grand_total'] ?? '0') !== self::units($order['total_paid'] ?? '0')
            || self::units($invoices[0]['base_grand_total'] ?? '0') !== self::units($order['base_total_paid'] ?? '0')
            || self::units($invoices[0]['base_total_refunded'] ?? '0') !== '0') {
            throw new \RuntimeException('refund_native_invoice_ambiguous');
        }
        return ['order' => $order, 'invoice' => $invoices[0], 'snapshot' => $snapshot, 'payment_key' => $key];
    }

    /**
     * @param array<string, mixed>|null $order
     */
    public function assertBoundary(bool $financial = true, ?array $order = null): string
    {
        $version = (string) $this->metadata->getVersion();
        if ($version === ''
            || !preg_match('/^(?:2\.4\.[0-9]+|1\.[0-9]+\.[0-9]+)(?:[-+][A-Za-z0-9._-]+)?$/D', $version)
            || $this->resource->getConnection() !== $this->store->connection()
            || $this->resource->getConnection('checkout') !== $this->store->connection()) {
            throw new \RuntimeException('refund_native_connection_unsupported');
        }

        $salesTables = [
            'sales_order',
            'sales_order_item',
            'sales_order_payment',
            'sales_invoice',
            'sales_invoice_item',
            'sales_creditmemo',
            'sales_creditmemo_item',
            'sales_creditmemo_comment',
            'sales_order_status_history',
            'sales_payment_transaction',
            'paymos_refund_installation',
            'paymos_refund_intent',
            'paymos_refund_projection',
            'paymos_refund_observation',
        ];
        foreach ($salesTables as $table) {
            $engine = $this->store->connection()->fetchOne(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$this->table($table)]
            );
            if (strcasecmp((string) $engine, 'InnoDB') !== 0) {
                throw new \RuntimeException('refund_native_requires_innodb');
            }
        }

        $defaultTables = [
            'cataloginventory_stock_item',
            'cataloginventory_stock_status',
            'paymos_payment_invoice',
        ];
        foreach ($defaultTables as $table) {
            $engine = $this->defaultDb()->fetchOne(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$this->defaultTable($table)]
            );
            if (strcasecmp((string) $engine, 'InnoDB') !== 0) {
                throw new \RuntimeException('refund_native_requires_innodb');
            }
        }

        if ($financial) {
            // Standard MSI writes inventory_reservation on the default connection,
            // which we already verified above is identical to the sales connection.
            // Verify inventory_reservation is also InnoDB when present so it participates
            // atomically in the same DB transaction as sales_creditmemo.
            $msiTable = $this->defaultTable('inventory_reservation');
            if ($this->defaultDb()->isTableExists($msiTable)) {
                $msiEngine = $this->defaultDb()->fetchOne(
                    'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                    [$msiTable]
                );
                if (strcasecmp((string) $msiEngine, 'InnoDB') !== 0) {
                    throw new \RuntimeException('refund_native_requires_innodb');
                }
            }

            // On Adobe Commerce, reject only orders that actually applied store credit
            // or gift card balances (not the mere presence of those tables).
            if (is_array($order)) {
                foreach ([
                    'customer_balance_amount',
                    'base_customer_balance_amount',
                    'gift_cards_amount',
                    'base_gift_cards_amount',
                ] as $balanceField) {
                    if (self::units($order[$balanceField] ?? '0') !== '0') {
                        throw new \RuntimeException('refund_native_resource_requires_verification');
                    }
                }
            }
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $mapping
     * @param array<string, mixed> $input
     * @param array<string, bool>|null $lockedRestock
     * @return array<string, mixed>
     */
    public function draft(array $mapping, array $input, ?int $invoiceId, ?array $lockedRestock = null): array
    {
        $version = $this->assertBoundary(true, $mapping['order']);
        if ($invoiceId !== null && $invoiceId !== (int) $mapping['invoice']['entity_id']) {
            throw new \RuntimeException('refund_native_invoice_mismatch');
        }
        foreach ($input as $name => $value) {
            if (!in_array($name, ['items', 'shipping_amount', 'adjustment_positive', 'adjustment_negative',
                'send_email', 'do_offline', 'comment_text', 'comment_customer_notify', 'is_visible_on_front'], true)) {
                throw new \RuntimeException('refund_native_draft_unsupported');
            }
        }
        $adjPos = $this->normalizeAdminNumber($input['adjustment_positive'] ?? '0', true);
        $adjNeg = $this->normalizeAdminNumber($input['adjustment_negative'] ?? '0', true);
        if (!empty($input['comment_text']) || !empty($input['comment_customer_notify']) || !empty($input['is_visible_on_front'])
            || self::units($adjPos) !== '0'
            || self::units($adjNeg) !== '0') {
            throw new \RuntimeException('refund_native_draft_unsupported');
        }

        $orderId = (int) $mapping['order']['entity_id'];
        $items = $this->store->connection()->fetchAll(
            'SELECT * FROM ' . $this->table('sales_order_item') . ' WHERE order_id = ? ORDER BY item_id',
            [$orderId]
        );
        $dummyMap = $this->resolveDummyItems($orderId, $items);

        $qtys = [];
        $restock = [];
        $nativeItems = [];
        $requested = $input['items'] ?? [];
        $explicitItems = array_key_exists('items', $input);
        $autoReturn = (bool) $this->scopeConfig->getValue(
            'cataloginventory/item_options/auto_return',
            ScopeInterface::SCOPE_STORE,
            (int) $mapping['order']['store_id']
        );
        if (!is_array($requested)) {
            throw new \RuntimeException('refund_native_items_invalid');
        }

        foreach ($items as $item) {
            $id = (string) $item['item_id'];
            if (!empty($dummyMap[$id])) {
                if (array_key_exists($id, $requested)) {
                    $dummyData = $requested[$id];
                    if (!is_array($dummyData) || array_diff(array_keys($dummyData), ['qty', 'back_to_stock'])) {
                        throw new \RuntimeException('refund_native_partial_rejected');
                    }
                    $dummyQty = $this->normalizeAdminNumber($dummyData['qty'] ?? '0', true);
                    if (self::units($dummyQty) !== '0') {
                        throw new \RuntimeException('refund_native_partial_rejected');
                    }
                    unset($requested[$id]);
                }
                continue;
            }

            if ($explicitItems && !array_key_exists($id, $requested)) {
                throw new \RuntimeException('refund_native_partial_rejected');
            }
            $qtyOrdered = $item['qty_ordered'] ?? '0';
            $qtyInvoiced = $item['qty_invoiced'] ?? '0';
            $qtyRefunded = $item['qty_refunded'] ?? '0';
            $qtyCanceled = $item['qty_canceled'] ?? '0';
            if (self::units($qtyRefunded) !== '0' || self::units($qtyCanceled) !== '0'
                || !AmountGuard::amountsEqual($qtyOrdered, $qtyInvoiced)) {
                throw new \RuntimeException('refund_native_items_changed');
            }
            $data = $requested[$id] ?? ['qty' => $qtyInvoiced];
            if (!is_array($data) || array_diff(array_keys($data), ['qty', 'back_to_stock'])) {
                throw new \RuntimeException('refund_native_partial_rejected');
            }
            $requestedQty = $this->normalizeAdminNumber($data['qty'] ?? '', false);
            if (!AmountGuard::amountsEqual($requestedQty, $qtyInvoiced)) {
                throw new \RuntimeException('refund_native_partial_rejected');
            }
            $qtys[$id] = (string) $qtyInvoiced;
            if ($lockedRestock !== null) {
                $restock[$id] = !empty($lockedRestock[$id]);
            } elseif ($explicitItems) {
                // Respect explicit checkbox submission even when auto_return is enabled.
                $restock[$id] = !empty($data['back_to_stock']);
            } else {
                $restock[$id] = $autoReturn;
            }
            $nativeItems[$id] = array_intersect_key($item, array_flip([
                'product_id', 'sku', 'product_type', 'parent_item_id',
                'qty_ordered', 'qty_invoiced', 'row_total', 'base_row_total', 'tax_amount', 'base_tax_amount',
                'discount_amount', 'base_discount_amount', 'row_total_incl_tax', 'base_row_total_incl_tax',
            ]));
            unset($requested[$id]);
        }
        if ($requested !== [] || $qtys === []) {
            throw new \RuntimeException('refund_native_items_invalid');
        }
        $factoryData = ['qtys' => $qtys, 'adjustment_positive' => '0', 'adjustment_negative' => '0'];
        if (array_key_exists('shipping_amount', $input) && $input['shipping_amount'] !== null && trim((string) $input['shipping_amount']) !== '') {
            if (!is_scalar($input['shipping_amount'])) {
                throw new \RuntimeException('refund_native_shipping_invalid');
            }
            $factoryData['shipping_amount'] = $this->normalizeAdminNumber($input['shipping_amount'], false);
        }
        $memo = $this->build($orderId, (int) $mapping['invoice']['entity_id'], $factoryData, $restock);
        if (self::units($memo->getGrandTotal() ?? '0') !== self::units($mapping['order']['total_paid'] ?? '0')
            || self::units($memo->getBaseGrandTotal() ?? '0') !== self::units($mapping['order']['base_total_paid'] ?? '0')) {
            throw new \RuntimeException('refund_native_partial_rejected');
        }
        return [
            'amount_minor' => self::units($mapping['order']['total_paid'] ?? '0'),
            'currency' => $mapping['order']['order_currency_code'],
            'scale' => 4,
            'auto_return' => $autoReturn,
            'order_id' => $orderId,
            'invoice_id' => (int) $mapping['invoice']['entity_id'],
            'store_id' => (int) $mapping['order']['store_id'],
            'version' => $version,
            'factory_data' => $factoryData,
            'restock' => $restock,
            'send_email' => !empty($input['send_email']),
            'items' => $nativeItems,
            'base_amount_minor' => self::units($mapping['order']['base_total_paid'] ?? '0'),
            'totals' => $this->memoTotals($memo),
        ];
    }

    /**
     * Re-verify a locked refund draft against the current database state without
     * letting live auto_return config changes strand an already-committed refund.
     *
     * @param array<string, mixed> $mapping
     * @param array<string, mixed> $savedDraft
     */
    public function draftMatchesLocked(array $mapping, array $savedDraft): bool
    {
        $expected = $savedDraft;
        unset($expected['request_input'], $expected['entry_invoice_id'], $expected['auto_return']);
        $lockedRestock = isset($savedDraft['restock']) && is_array($savedDraft['restock'])
            ? $savedDraft['restock']
            : null;
        $current = $this->draft(
            $mapping,
            $savedDraft['request_input'],
            $savedDraft['entry_invoice_id'],
            $lockedRestock
        );
        unset($current['auto_return']);
        return $current === $expected;
    }

    private function memoTotals($memo): array
    {
        $totals = [];
        foreach (self::TOTAL_FIELDS as $name) {
            $raw = $memo->getData($name);
            $rawStr = ($raw === null || trim((string) $raw) === '') ? '0' : (string) $raw;
            $totals[$name] = AmountGuard::normalizeDecimal($rawStr);
        }
        return $totals;
    }

    private function build(int $orderId, int $invoiceId, array $data, array $restock)
    {
        $order = $this->loadOrderModel($orderId);
        $invoice = $this->loadInvoiceModel($invoiceId);
        if (!$order->getId() || (int) $invoice->getOrderId() !== $orderId) {
            throw new \RuntimeException('refund_native_mapping_missing');
        }
        $invoice->setOrder($order);
        $memo = $this->creditmemos->createByInvoice($invoice, $data);
        foreach ($memo->getAllItems() as $item) {
            $orderItemId = (string) $item->getOrderItemId();
            if (array_key_exists($orderItemId, $restock)) {
                $item->setBackToStock($restock[$orderItemId]);
            } elseif (method_exists($item, 'getOrderItem') && is_object($item->getOrderItem())
                && method_exists($item->getOrderItem(), 'getParentItemId')
                && $item->getOrderItem()->getParentItemId()) {
                $parentId = (string) $item->getOrderItem()->getParentItemId();
                $item->setBackToStock($restock[$parentId] ?? false);
            } else {
                $item->setBackToStock(false);
            }
        }
        $memo->setSendEmail(false);
        $memo->setCustomerNoteNotify(false);
        return $memo;
    }

    public function inspect(RefundIntent $intent): NativeProjectionResult
    {
        $marker = $this->store->marker($intent->operationId());
        $mode = $intent->mode();
        $documents = $this->store->connection()->fetchAll('SELECT * FROM ' . $this->table('sales_creditmemo') . ' WHERE paymos_refund_operation_id = ?', [$intent->operationId()]);
        $notes = $this->store->connection()->fetchAll('SELECT * FROM ' . $this->table('sales_order_status_history') . ' WHERE paymos_refund_operation_id = ?', [$intent->operationId()]);
        if ($marker === null) {
            $partial = count($documents) || count($notes);
            return new NativeProjectionResult($partial ? NativeProjectionResult::AMBIGUOUS : NativeProjectionResult::ABSENT,
                $mode, null, null, null, null, null, $partial ? 'refund_native_marker_partial' : null);
        }
        if ($marker['payment_key'] !== $intent->paymentKey()) {
            return new NativeProjectionResult(NativeProjectionResult::AMBIGUOUS, $mode, null, null, null, null, null, 'refund_native_parent_mismatch');
        }
        $result = NativeProjectionResult::fromStorage(json_decode($marker['result'], true, 512, JSON_THROW_ON_ERROR));
        if ($mode === RefundStates::FULL) {
            $draft = $intent->fullDraft();
            $order = $this->row('sales_order', 'entity_id = ?', [$draft['order_id']]);
            if (count($notes) || count($documents) !== 1 || (string) $documents[0]['entity_id'] !== $result->nativeId()
                || (int) $documents[0]['order_id'] !== $draft['order_id'] || (int) $documents[0]['invoice_id'] !== $draft['invoice_id']
                || (string) $documents[0]['state'] !== '2'
                || self::units($documents[0]['grand_total'] ?? '0') !== $draft['amount_minor']
                || self::units($documents[0]['base_grand_total'] ?? '0') !== $draft['base_amount_minor']
                || $documents[0]['order_currency_code'] !== $draft['currency'] || $order === null
                || self::units($order['total_refunded'] ?? '0') !== $draft['amount_minor']
                || self::units($order['total_paid'] ?? '0') !== $draft['amount_minor']
                || self::units($order['base_total_refunded'] ?? '0') !== $draft['base_amount_minor']) {
                return new NativeProjectionResult(NativeProjectionResult::AMBIGUOUS, $mode, null, null, null, null, null, 'refund_native_document_changed');
            }
            foreach ($draft['totals'] as $field => $value) {
                $rawDoc = $documents[0][$field] ?? null;
                $docStr = ($rawDoc === null || trim((string) $rawDoc) === '') ? '0' : (string) $rawDoc;
                $expStr = ($value === null || trim((string) $value) === '') ? '0' : (string) $value;
                if (AmountGuard::normalizeDecimal($docStr) !== AmountGuard::normalizeDecimal($expStr)) {
                    return new NativeProjectionResult(NativeProjectionResult::AMBIGUOUS, $mode, null, null, null, null, null, 'refund_native_totals_changed');
                }
            }
        } else {
            $history = $this->row('sales_order_status_history', 'entity_id = ?', [$result->nativeId()]);
            $parts = explode(':', $intent->paymentKey());
            if (count($documents) || count($notes) !== 1 || $history === null || (string) $history['parent_id'] !== $parts[1]
                || $history['comment'] !== $this->note($intent)) {
                return new NativeProjectionResult(NativeProjectionResult::AMBIGUOUS, $mode, null, null, null, null, null, 'refund_native_note_changed');
            }
        }
        return $result;
    }

    public function apply(RefundIntent $intent, VerifiedRefund $refund): NativeProjectionResult
    {
        $parts = explode(':', $intent->paymentKey());
        $mapping = $this->mapping((int) $parts[1]);
        $this->assertBoundary($intent->mode() === RefundStates::FULL, $mapping['order']);
        if ($intent->mode() === RefundStates::OVERPAYMENT) {
            $order = $this->loadOrderModel((int) $parts[1]);
            $history = $order->addCommentToStatusHistory($this->note($intent), $order->getStatus());
            $history->setData('paymos_refund_operation_id', $intent->operationId());
            $history->setIsCustomerNotified(false)->setIsVisibleOnFront(false);
            $this->saveStatusHistory($history);
            $result = new NativeProjectionResult(NativeProjectionResult::EXACT_MATCH, $intent->mode(), (string) $history->getId(),
                null, null, $refund->principalDecimal(), $refund->currency() . '/' . $refund->network());
        } else {
            $draft = $intent->fullDraft();
            if (!$this->draftMatchesLocked($mapping, $draft)) {
                throw new \RuntimeException('refund_native_draft_changed');
            }
            $memo = $this->build($draft['order_id'], $draft['invoice_id'], $draft['factory_data'], $draft['restock']);
            $memo->setData('paymos_refund_operation_id', $intent->operationId());
            $this->finalizing = $memo;
            try {
                $this->service->refund($memo, true);
            } finally {
                $this->finalizing = null;
            }
            $result = new NativeProjectionResult(NativeProjectionResult::EXACT_MATCH, $intent->mode(), (string) $memo->getId(),
                $draft['amount_minor'], $draft['currency']);
        }
        $this->store->saveMarker($intent, $result);
        return $result;
    }

    private function note(RefundIntent $intent): string
    {
        $refund = $intent->observation();
        return 'Paymos overpayment refund completed. The order stays paid and stock is unchanged. [paymos_refund:' . $intent->operationId() . '] ' . $refund->principalDecimal()
            . ' ' . $refund->currency() . '/' . $refund->network() . ' ' . $refund->withdrawalId();
    }

    public function observeUnbound(int $orderId, VerifiedRefund $refund): void
    {
        $key = $this->paymentKey($orderId);
        $this->assertBoundary(false);
        $this->store->transaction(function () use ($orderId, $refund, $key) {
            $old = $this->store->unbound($refund->withdrawalId());
            $historyId = $old === null ? null : $old['history_id'];
            $reason = $refund->mode() === RefundStates::FULL && !in_array($refund->status(), ['failed', 'cancelled'], true)
                ? 'refund_unbound_full_requires_draft' : null;
            $this->store->saveUnbound($key, $refund, $historyId, $reason);
            if ($refund->mode() === RefundStates::OVERPAYMENT) {
                $marker = substr(hash('sha256', 'unbound:' . $refund->withdrawalId()), 0, 32);
                $histories = $this->store->connection()->fetchAll('SELECT * FROM ' . $this->table('sales_order_status_history')
                    . ' WHERE paymos_refund_operation_id = ?', [$marker]);
                $text = 'Paymos overpayment refund completed. It was started outside this store. The order stays paid and stock is unchanged. [paymos_refund:' . $marker . '] ' . $refund->principalDecimal()
                    . ' ' . $refund->currency() . '/' . $refund->network() . ' ' . $refund->withdrawalId();
                if ($historyId !== null) {
                    if (count($histories) !== 1 || (string) $histories[0]['entity_id'] !== $historyId
                        || (int) $histories[0]['parent_id'] !== $orderId || $histories[0]['comment'] !== $text) {
                        $reason = 'refund_native_note_changed';
                    } elseif ($refund->status() !== 'completed') {
                        $reason = 'cash_rewound';
                    }
                } elseif (count($histories)) {
                    $reason = 'refund_native_marker_partial';
                } elseif ($refund->status() === 'completed') {
                    $order = $this->loadOrderModel($orderId);
                    $history = $order->addCommentToStatusHistory($text, $order->getStatus());
                    $history->setData('paymos_refund_operation_id', $marker);
                    $history->setIsCustomerNotified(false)->setIsVisibleOnFront(false);
                    $this->saveStatusHistory($history);
                    $historyId = (string) $history->getId();
                }
                $this->store->saveUnbound($key, $refund, $historyId, $reason);
            }
        });
    }

    public function permits($memo, bool $offline): bool
    {
        return $offline && $this->finalizing === $memo;
    }

    /**
     * Allow non-financial post-refund updates (such as Admin Credit Memo comments
     * or email_sent updates) on a credit memo that was already finalized by Paymos,
     * while rejecting new credit memos, forged markers, or financial mutations.
     */
    public function permitsPersistedUpdate($memo): bool
    {
        if (!is_object($memo)) {
            return false;
        }
        $entityId = method_exists($memo, 'getEntityId') ? (int) $memo->getEntityId()
            : (method_exists($memo, 'getId') ? (int) $memo->getId() : 0);
        if ($entityId <= 0) {
            return false;
        }
        $persisted = $this->row('sales_creditmemo', 'entity_id = ?', [$entityId]);
        if ($persisted === null) {
            return false;
        }
        $operationId = (string) ($persisted['paymos_refund_operation_id'] ?? '');
        if ($operationId === '') {
            return false;
        }
        $memoOpId = method_exists($memo, 'getData') ? (string) ($memo->getData('paymos_refund_operation_id') ?? '') : '';
        if ($memoOpId !== $operationId) {
            return false;
        }
        $marker = $this->store->marker($operationId);
        if ($marker === null) {
            return false;
        }
        try {
            $result = NativeProjectionResult::fromStorage(json_decode($marker['result'], true, 512, JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            return false;
        }
        if ($result->kind() !== NativeProjectionResult::EXACT_MATCH
            || $result->mode() !== RefundStates::FULL
            || $result->nativeId() !== (string) $entityId) {
            return false;
        }
        if ((int) $memo->getOrderId() !== (int) ($persisted['order_id'] ?? 0)
            || (int) $memo->getInvoiceId() !== (int) ($persisted['invoice_id'] ?? 0)
            || (string) $memo->getState() !== (string) ($persisted['state'] ?? '')) {
            return false;
        }
        try {
            foreach (self::TOTAL_FIELDS as $field) {
                $rawMemo = $memo->getData($field);
                $memoVal = ($rawMemo === null || trim((string) $rawMemo) === '') ? '0' : (string) $rawMemo;
                $rawRow = $persisted[$field] ?? null;
                $rowVal = ($rawRow === null || trim((string) $rawRow) === '') ? '0' : (string) $rawRow;
                if (self::units($memoVal) !== self::units($rowVal)) {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    public function permitsMail($memo): bool
    {
        return $this->sending === (string) $memo->getId();
    }

    public function send(RefundIntent $intent): bool
    {
        $result = $this->inspect($intent);
        if ($result->kind() !== NativeProjectionResult::EXACT_MATCH || $intent->mode() !== RefundStates::FULL) {
            throw new \RuntimeException('refund_mail_projection_missing');
        }
        $memo = $this->memoRepository->get((int) $result->nativeId());
        $this->sending = $result->nativeId();
        try {
            return $this->sender->send($memo, true) === true;
        } finally {
            $this->sending = null;
        }
    }

    /**
     * Resolve which sales_order_item rows are non-invoiced composite dummy rows
     * (configurable children, fixed-price bundle children, dynamic-price bundle parents)
     * matching Magento's Order\Item::isDummy(false) semantics.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, bool>
     */
    private function resolveDummyItems(int $orderId, array $rows): array
    {
        if ($this->orders !== null) {
            try {
                $order = $this->loadOrderModel($orderId);
                if (is_object($order) && $order->getId() && method_exists($order, 'getAllItems')) {
                    $orderItems = $order->getAllItems();
                    if (is_iterable($orderItems)) {
                        $map = [];
                        foreach ($orderItems as $orderItem) {
                            if (is_object($orderItem) && method_exists($orderItem, 'getItemId') && method_exists($orderItem, 'isDummy')) {
                                $itemId = (string) $orderItem->getItemId();
                                if ($itemId !== '') {
                                    $map[$itemId] = (bool) $orderItem->isDummy(false);
                                }
                            }
                        }
                        if ($map !== []) {
                            return $map;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to row-level composite inspection below.
            }
        }

        $childrenByParent = [];
        foreach ($rows as $row) {
            $parentId = isset($row['parent_item_id']) && $row['parent_item_id'] !== null && (string) $row['parent_item_id'] !== ''
                ? (string) $row['parent_item_id']
                : '';
            if ($parentId !== '') {
                $childrenByParent[$parentId][] = $row;
            }
        }

        $parentDummy = [];
        foreach ($rows as $row) {
            $id = (string) $row['item_id'];
            if (!isset($childrenByParent[$id])) {
                continue;
            }
            $parentInvoiced = self::units($row['qty_invoiced'] ?? '0');
            $anyChildInvoiced = false;
            foreach ($childrenByParent[$id] as $child) {
                if (self::units($child['qty_invoiced'] ?? '0') !== '0') {
                    $anyChildInvoiced = true;
                    break;
                }
            }
            // Dynamic bundle: parent has qty_invoiced = 0 and children are invoiced -> parent is dummy.
            // Configurable / fixed bundle: parent is invoiced and children have qty_invoiced = 0 -> children are dummy.
            $parentDummy[$id] = ($parentInvoiced === '0' && $anyChildInvoiced);
        }

        $dummy = [];
        foreach ($rows as $row) {
            $id = (string) $row['item_id'];
            $parentId = isset($row['parent_item_id']) && $row['parent_item_id'] !== null && (string) $row['parent_item_id'] !== ''
                ? (string) $row['parent_item_id']
                : '';
            if (isset($parentDummy[$id])) {
                $dummy[$id] = $parentDummy[$id];
            } elseif ($parentId !== '' && array_key_exists($parentId, $parentDummy)) {
                $dummy[$id] = !$parentDummy[$parentId];
            } else {
                $dummy[$id] = false;
            }
        }

        return $dummy;
    }

    /**
     * Normalize an admin form number, accepting localized comma-decimal inputs
     * (de_DE, ru_RU, es_ES, tr_TR) through Magento's Locale\FormatInterface and
     * treating empty adjustment strings as '0' when allowed.
     *
     * @param mixed $value
     */
    private function normalizeAdminNumber($value, bool $allowEmpty): string
    {
        if ($value === null) {
            if ($allowEmpty) {
                return '0';
            }
            throw new \RuntimeException('refund_native_decimal_invalid');
        }
        if (!is_scalar($value)) {
            throw new \RuntimeException('refund_native_decimal_invalid');
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            if ($allowEmpty) {
                return '0';
            }
            throw new \RuntimeException('refund_native_decimal_invalid');
        }

        $direct = AmountGuard::normalizeDecimal($raw);
        if ($direct !== null) {
            return $direct;
        }

        if ($this->localeFormat !== null) {
            $converted = $this->parseLocalizedDecimal($raw);
            if ($converted !== null) {
                return $converted;
            }
        }

        throw new \RuntimeException('refund_native_decimal_invalid');
    }

    private function parseLocalizedDecimal(string $raw): ?string
    {
        $clean = str_replace(["\xC2\xA0", "\xE2\x80\xAF", ' '], '', $raw);
        if ($clean === '' || !preg_match('/^-?[0-9.,]+$/D', $clean)) {
            return null;
        }

        $format = method_exists($this->localeFormat, 'getPriceFormat')
            ? $this->localeFormat->getPriceFormat()
            : null;
        if (is_array($format) && isset($format['decimalSymbol']) && is_string($format['decimalSymbol']) && $format['decimalSymbol'] !== '') {
            $decimalSymbol = $format['decimalSymbol'];
            $groupSymbol = isset($format['groupSymbol']) && is_string($format['groupSymbol']) ? $format['groupSymbol'] : '';
            $groupSymbol = str_replace(["\xC2\xA0", "\xE2\x80\xAF", ' '], '', $groupSymbol);
            $candidate = $clean;
            if ($groupSymbol !== '' && $groupSymbol !== $decimalSymbol) {
                $candidate = str_replace($groupSymbol, '', $candidate);
            }
            if ($decimalSymbol !== '.') {
                if (substr_count($candidate, $decimalSymbol) > 1) {
                    return null;
                }
                $candidate = str_replace($decimalSymbol, '.', $candidate);
            }
            $normalized = AmountGuard::normalizeDecimal($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        if (method_exists($this->localeFormat, 'getNumber')) {
            $number = $this->localeFormat->getNumber($raw);
            if (is_int($number) || (is_float($number) && is_finite($number))) {
                $formatted = rtrim(rtrim(sprintf('%.4F', (float) $number), '0'), '.');
                return AmountGuard::normalizeDecimal($formatted === '-0' ? '0' : $formatted);
            }
        }

        return null;
    }

    private function loadOrderModel(int $orderId)
    {
        $order = $this->orders->create();
        if ($this->orderResource !== null) {
            $this->orderResource->load($order, $orderId);
            return $order;
        }
        return $order->load($orderId);
    }

    private function loadInvoiceModel(int $invoiceId)
    {
        $invoice = $this->invoices->create();
        if ($this->invoiceResource !== null) {
            $this->invoiceResource->load($invoice, $invoiceId);
            return $invoice;
        }
        return $invoice->load($invoiceId);
    }

    private function saveStatusHistory($history): void
    {
        if ($this->historyRepository !== null) {
            $this->historyRepository->save($history);
            return;
        }
        $history->save();
    }

    private function defaultDb()
    {
        return $this->resource->getConnection('default');
    }

    private function defaultTable(string $name): string
    {
        return $this->resource->getTableName($name, 'default');
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name, 'sales');
    }

    private function row(string $table, string $where, array $bind): ?array
    {
        $row = $this->store->connection()->fetchRow('SELECT * FROM ' . $this->table($table) . ' WHERE ' . $where, $bind);
        return is_array($row) ? $row : null;
    }
}
