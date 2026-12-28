<?php

declare(strict_types=1);

namespace Paymos\Payment\Service;

use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\WebhookEvent;

/**
 * Maps a verified Paymos invoice event onto a Magento order. Order state is
 * driven ONLY by StatusMapper::invoiceAction across all 8 events / 9 statuses —
 * never by hardcoded status strings. (`confirmed`/`failed` are NOT invoice
 * statuses — `confirmed` is a transfers[].status sub-value — so they are not
 * mapped here.)
 *
 *   ACTION_PAYMENT_COMPLETE (paid, paid_over)        -> invoice + paid status
 *   ACTION_CONFIRMING (confirming)                   -> keep pending, set status
 *   ACTION_AWAITING_PAYMENT (underpaid_waiting, reorg)-> keep pending
 *   ACTION_FAIL_ORDER (underpaid)                    -> cancel (unless paid)
 *   ACTION_CANCEL_ORDER (expired, cancelled)         -> cancel (unless paid)
 *   ACTION_IGNORE                                    -> nothing
 *
 * A PAYMENT_COMPLETE whose amount no longer matches the order is held (a review
 * comment, no paid transition) and remains retryable until native completion.
 *
 * A roll-back guard stops a late cancelled/confirming/underpaid from
 * downgrading an order that is already paid.
 */
class OrderMapper
{
    /** @var MagentoOrderGatewayInterface */
    private $gateway;

    /** @var Settings */
    private $settings;

    public function __construct(MagentoOrderGatewayInterface $gateway, Settings $settings)
    {
        $this->gateway = $gateway;
        $this->settings = $settings;
    }

    public function gateway(): MagentoOrderGatewayInterface
    {
        return $this->gateway;
    }

    public function activeMode(int $storeId): string
    {
        return $this->settings->mode($storeId);
    }

    public function noteEnvironmentMismatch(int $orderId, string $invoiceId, string $attemptEnvironment, string $activeEnvironment): void
    {
        $note = EnvironmentGuard::mismatchNote($invoiceId, $attemptEnvironment, $activeEnvironment);
        $this->noteReview($orderId, $invoiceId, $note);
        $this->gateway->logFailure(
            'Paymos blocked settlement due to environment mismatch.',
            [
                'reason' => 'environment_mismatch',
                'order_id' => $orderId,
                'paymos_invoice_id' => $invoiceId,
                'attempt_environment' => EnvironmentGuard::normalize($attemptEnvironment),
                'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
            ]
        );
    }

    /** Load the native order and bind the snapshot to its exact increment id. */
    public function loadSnapshotOrder(array $row): array
    {
        $orderId = (int) $row['order_id'];
        $order = $this->gateway->loadOrder($orderId);
        if ($order === null) {
            throw new \RuntimeException('Magento order for the Paymos invoice snapshot was not found.');
        }
        $incrementId = (string) $order['increment_id'];
        $externalId = (string) $row['external_order_id'];
        $renewCount = isset($row['renew_count']) ? (string) $row['renew_count'] : '';
        $renewedId = preg_match('/^(0|[1-9][0-9]*)$/D', $renewCount) === 1
            && $externalId === $incrementId . '-' . $renewCount;
        if ((int) $order['order_id'] !== $orderId || $incrementId === ''
            || ($externalId !== $incrementId && !$renewedId)
            || (isset($row['order_increment_id']) && (string) $row['order_increment_id'] !== $incrementId)
        ) {
            throw new \UnexpectedValueException('Paymos external order id does not belong to the Magento order.');
        }
        return $order;
    }

    /**
     * @param array<string, mixed> $row     Invoice snapshot row.
     * @return bool True when the order was marked paid by this call.
     */
    public function apply(WebhookEvent $event, array $row, bool $notifyCustomer): bool
    {
        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        if ($action === StatusMapper::ACTION_IGNORE) {
            return false;
        }

        $orderId = (int) $row['order_id'];
        $order = $this->loadSnapshotOrder($row);

        $attemptEnvironment = isset($row['environment']) && is_scalar($row['environment'])
            ? (string) $row['environment']
            : '';
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $isTest = array_key_exists('is_test', $data) ? $data['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $attemptEnvironment)) {
            throw new \UnexpectedValueException('Paymos event is_test does not match snapshot environment.');
        }

        $activeEnvironment = $this->activeMode((int) $order['store_id']);
        if (!EnvironmentGuard::isSettlementAllowed($attemptEnvironment, $activeEnvironment)) {
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                $this->noteEnvironmentMismatch($orderId, $event->invoiceId(), $attemptEnvironment, $activeEnvironment);
            } else {
                $this->gateway->log(
                    'Paymos ignored event due to environment mismatch.',
                    [
                        'reason' => 'environment_mismatch',
                        'order_id' => $orderId,
                        'paymos_invoice_id' => $event->invoiceId(),
                        'attempt_environment' => EnvironmentGuard::normalize($attemptEnvironment),
                        'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
                        'action' => $action,
                    ]
                );
            }
            return false;
        }

        // Roll-back guard: out-of-order delivery (a stale confirming, a late
        // cancelled/expired/underpaid after paid) must never downgrade a paid
        // order. Reverse-verify covers forgery, not delivery order.
        if ($this->wouldRollBackPaidOrder($order, $action)) {
            $this->gateway->log(
                'Paymos ignored a stale invoice status after payment completed. Invoice: ' . $event->invoiceId(),
                ['action' => $action, 'order_id' => $orderId]
            );
            return false;
        }

        switch ($action) {
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return $this->complete($event, $row, $order, $notifyCustomer);

            case StatusMapper::ACTION_CONFIRMING:
                $this->gateway->setStatus(
                    $orderId,
                    (string) $order['status'],
                    'Paymos payment is confirming. Invoice: ' . $event->invoiceId()
                );
                return false;

            case StatusMapper::ACTION_AWAITING_PAYMENT:
                $this->gateway->setStatus(
                    $orderId,
                    (string) $order['status'],
                    'Awaiting Paymos payment. Invoice: ' . $event->invoiceId()
                );
                return false;

            case StatusMapper::ACTION_FAIL_ORDER:
                $this->gateway->cancelOrder(
                    $orderId,
                    'Paymos payment failed or remained underpaid. Invoice: ' . $event->invoiceId()
                );
                return false;

            case StatusMapper::ACTION_CANCEL_ORDER:
                $this->gateway->cancelOrder(
                    $orderId,
                    'Paymos invoice expired or was cancelled. Invoice: ' . $event->invoiceId()
                );
                return false;
        }

        return false;
    }

    /**
     * @param array{order_id:int, store_id:int, increment_id:string, amount:string, currency:string, state:string, status:string, is_paid:bool} $order
     * @param array<string, mixed> $row
     */
    private function complete(WebhookEvent $event, array $row, array $order, bool $notifyCustomer): bool
    {
        $attemptEnvironment = isset($row['environment']) && is_scalar($row['environment'])
            ? (string) $row['environment']
            : '';
        $activeEnvironment = $this->activeMode((int) $order['store_id']);
        if (!EnvironmentGuard::isSettlementAllowed($attemptEnvironment, $activeEnvironment)) {
            $this->noteEnvironmentMismatch((int) $order['order_id'], $event->invoiceId(), $attemptEnvironment, $activeEnvironment);
            return false;
        }

        $this->gateway->setPaymentFlag((int) $order['order_id'], 'paymos_observed_status:' . $event->invoiceId(), $event->status());
        if (!empty($order['is_paid'])) { return true; }
        if ((string) $order['state'] === 'canceled') {
            $this->noteReview(
                (int) $order['order_id'], $event->invoiceId(),
                'Paymos payment needs manual review: the Magento order is canceled. Invoice: ' . $event->invoiceId()
            );
            return false;
        }
        if (!AmountGuard::isSafeToComplete(
            (string) $row['amount'],
            (string) $row['currency'],
            (string) $order['amount'],
            (string) $order['currency'],
            $event->orderAmount(),
            $event->orderCurrency()
        )) {
            // Record the reason once; a later retry rechecks the corrected order.
            $this->noteReview(
                (int) $order['order_id'], $event->invoiceId(),
                'Paymos payment needs manual review. ' . AmountGuard::mismatchSummary(
                    (string) $row['amount'],
                    (string) $row['currency'],
                    (string) $order['amount'],
                    (string) $order['currency'],
                    $event->orderAmount(),
                    $event->orderCurrency()
                )
            );
            return false;
        }

        // The paid status is read per-store: a multi-store merchant can configure
        // a different status per store view, and the default scope's value would
        // silently leak into every other store.
        $paidStatus = $this->settings->paidOrderStatus((int) $order['store_id']);

        $this->gateway->invoiceOrder(
            (int) $order['order_id'],
            $paidStatus,
            'Paymos payment completed. Invoice: ' . $event->invoiceId(),
            $this->transactionId($event),
            $notifyCustomer
        );

        return !empty($this->loadSnapshotOrder($row)['is_paid']);
    }

    private function noteReview(int $orderId, string $invoiceId, string $message): void
    {
        $key = 'paymos_review:' . $invoiceId . ':' . hash('sha256', $message);
        if (!$this->gateway->hasPaymentFlag($orderId, $key)) {
            $this->gateway->addComment($orderId, $message);
            $this->gateway->setPaymentFlag($orderId, $key, '1');
        }
    }

    /**
     * @param array{is_paid:bool} $order
     */
    public function wouldRollBackPaidOrder(array $order, string $action): bool
    {
        if (empty($order['is_paid'])) {
            return false;
        }

        return in_array($action, [
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ], true);
    }

    /**
     * The on-chain tx hash (last confirmed transfer) is the most meaningful
     * transaction id; fall back to the invoice id when transfers are absent
     * (always the case in sandbox).
     */
    private function transactionId(WebhookEvent $event): string
    {
        $payload = $event->toArray();
        $transfers = $payload['data']['payment']['transfers'] ?? null;

        if (is_array($transfers)) {
            for ($i = count($transfers) - 1; $i >= 0; $i--) {
                $transfer = $transfers[$i];
                if (is_array($transfer)
                    && isset($transfer['status'], $transfer['tx_hash'])
                    && $transfer['status'] === 'confirmed'
                    && is_scalar($transfer['tx_hash'])
                    && (string) $transfer['tx_hash'] !== ''
                ) {
                    return (string) $transfer['tx_hash'];
                }
            }
        }

        return $event->invoiceId();
    }
}
