<?php

declare(strict_types=1);

namespace Paymos\Payment\Service;

use Paymos\Client;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\WebhookEvent;

/**
 * Safety net for missed webhooks: pulls recent non-terminal invoices from the
 * Paymos API and re-applies their current status through the same OrderMapper.
 *
 * Because the status comes straight from the authoritative API (a GET on the
 * invoice), reverse-verification is unnecessary here — but the snapshot is still
 * cross-checked against the live invoice before applying, and the roll-back
 * guard + AmountGuard inside OrderMapper still protect the order.
 */
class Reconciler
{
    /** @var Config */
    private $config;

    /** @var SnapshotRepositoryInterface */
    private $snapshots;

    /** @var OrderMapper */
    private $orderMapper;

    /** @var callable|null */
    private $clientFactory;

    public function __construct(
        Config $config,
        SnapshotRepositoryInterface $snapshots,
        OrderMapper $orderMapper,
        ?callable $clientFactory = null
    ) {
        $this->config = $config;
        $this->snapshots = $snapshots;
        $this->orderMapper = $orderMapper;
        $this->clientFactory = $clientFactory;
    }

    public function run($now = null, int $maxRows = 500): int
    {
        $now = $now === null ? time() : (int) $now;
        $applied = 0;
        $processed = 0;
        $pageSize = 50;
        $lastEntityId = 0;
        $paginated = method_exists($this->snapshots, 'findUnpaidRecentPage');

        while ($processed < $maxRows) {
            $batchLimit = min($pageSize, $maxRows - $processed);
            $rows = $paginated
                ? $this->snapshots->findUnpaidRecentPage($batchLimit, $now - 86400, $lastEntityId)
                : $this->snapshots->findUnpaidRecent($batchLimit, $now - 86400);

            if ($rows === []) {
                break;
            }

            $batchMaxId = $lastEntityId;
            foreach ($rows as $row) {
                $processed++;
                if (isset($row['entity_id']) && (int) $row['entity_id'] > $batchMaxId) {
                    $batchMaxId = (int) $row['entity_id'];
                }
                try {
                    $applied += $this->snapshots->synchronized((int) $row['order_id'], function () use ($row, $now): int {
                        $row = $this->snapshots->findByExternalOrderId((string) $row['external_order_id']);
                        if (!is_array($row) || StatusMapper::isFinalStatus((string) $row['status'])) { return 0; }
                        $order = $this->orderMapper->loadSnapshotOrder($row);
                        $rowEnvironment = isset($row['environment']) && is_scalar($row['environment']) ? (string) $row['environment'] : '';
                        $activeEnvironment = $this->orderMapper->activeMode((int) $order['store_id']);
                        if (!EnvironmentGuard::isSettlementAllowed($rowEnvironment, $activeEnvironment)) {
                            $this->orderMapper->gateway()->logFailure(
                                'Paymos reconcile skipped row due to environment mismatch.',
                                [
                                    'reason' => 'environment_mismatch',
                                    'order_id' => (int) $order['order_id'],
                                    'store_id' => (int) $order['store_id'],
                                    'paymos_invoice_id' => (string) $row['paymos_invoice_id'],
                                    'attempt_environment' => EnvironmentGuard::normalize($rowEnvironment),
                                    'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
                                    'note' => EnvironmentGuard::mismatchNote(
                                        (string) $row['paymos_invoice_id'],
                                        $rowEnvironment,
                                        $activeEnvironment
                                    ),
                                ]
                            );
                            return 0;
                        }
                        $invoice = $this->client($rowEnvironment)->invoices()->get((string) $row['paymos_invoice_id']);
                        $this->snapshots->assertLocked((int) $row['order_id']);
                        if (!$this->snapshotMatches($row, $invoice, $activeEnvironment)) {
                            $this->orderMapper->gateway()->log('Paymos reconcile skipped a snapshot mismatch.', [
                                'paymos_invoice_id' => (string) $row['paymos_invoice_id'],
                            ]);
                            return 0;
                        }

                        $status = $this->field($invoice, ['status']);
                        $event = new WebhookEvent([
                            'event_id' => 'reconcile_' . (string) $row['paymos_invoice_id'] . '_' . $status,
                            'event_type' => $this->eventTypeForStatus($status),
                            'occurred_at' => $now,
                            'data' => $invoice,
                        ]);

                        if ($this->orderMapper->wouldRollBackPaidOrder($this->orderMapper->loadSnapshotOrder($row),
                            StatusMapper::invoiceAction($event->type(), $event->status()))) {
                            return 0;
                        }
                        $payment = StatusMapper::invoiceAction($event->type(), $status) === StatusMapper::ACTION_PAYMENT_COMPLETE;
                        if (($row['status'] ?? '') === 'payment_review' && !$payment) { return 0; }
                        // Send the invoice email receipt for cron-recovered payments just like webhooks do.
                        $paid = $this->orderMapper->apply($event, $row, true);
                        // A terminal snapshot is an applied decision, not merely an API
                        // observation. Keep it retryable when the native save fails.
                        $this->snapshots->updateStatus((string) $row['paymos_invoice_id'], $payment && !$paid ? 'payment_review' : $status);
                        return $paid ? 1 : 0;
                    });
                } catch (\Throwable $e) {
                    $this->orderMapper->gateway()->logFailure('Paymos reconcile failed for an invoice.', [
                        'paymos_invoice_id' => (string) $row['paymos_invoice_id'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if (!$paginated || count($rows) < $batchLimit || $batchMaxId <= $lastEntityId) {
                break;
            }
            $lastEntityId = $batchMaxId;
        }

        return $applied;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $invoice
     */
    private function snapshotMatches(array $row, array $invoice, ?string $activeEnvironment = null): bool
    {
        $rowEnvironment = isset($row['environment']) && is_scalar($row['environment']) ? (string) $row['environment'] : '';
        $isTest = array_key_exists('is_test', $invoice) ? $invoice['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $rowEnvironment)) {
            return false;
        }
        if ($activeEnvironment !== null && !EnvironmentGuard::isSettlementAllowed($rowEnvironment, $activeEnvironment)) {
            return false;
        }

        return $this->matches((string) $row['paymos_invoice_id'], $this->field($invoice, ['invoice_id']))
            && $this->matches((string) $row['project_id'], $this->field($invoice, ['project_id']))
            && $this->matches((string) $row['external_order_id'], $this->field($invoice, ['order', 'external_id']))
            && $this->matches(strtoupper((string) $row['currency']), strtoupper($this->field($invoice, ['order', 'currency'])))
            && StatusMapper::invoiceAction('', $this->field($invoice, ['status'])) !== StatusMapper::ACTION_IGNORE;
    }

    private function matches(string $expected, string $actual): bool
    {
        $expected = trim($expected);
        $actual = trim($actual);

        return $expected !== '' && $actual !== '' && $expected === $actual;
    }

    private function eventTypeForStatus(string $status): string
    {
        switch (StatusMapper::invoiceAction('', $status)) {
            case StatusMapper::ACTION_CONFIRMING:
                return 'invoice.confirming';
            case StatusMapper::ACTION_AWAITING_PAYMENT:
                // Both underpaid_waiting and the reorg-regression awaiting_payment
                // map to ACTION_AWAITING_PAYMENT; label each with its own real
                // event type rather than collapsing both to underpaid_waiting.
                return $status === 'awaiting_payment' ? 'invoice.awaiting_payment' : 'invoice.underpaid_waiting';
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return $status === 'paid_over' ? 'invoice.paid_over' : 'invoice.paid';
            case StatusMapper::ACTION_FAIL_ORDER:
                return 'invoice.underpaid';
            case StatusMapper::ACTION_CANCEL_ORDER:
                return $status === 'expired' ? 'invoice.expired' : 'invoice.cancelled';
        }

        // Unknown status: leave the synthetic event type empty rather than invent a
        // non-existent type. StatusMapper's status fallback still classifies it,
        // and an unmapped status resolves to ACTION_IGNORE. (snapshotMatches has
        // already filtered ACTION_IGNORE statuses before we build the event, so
        // this branch is defensive.)
        return '';
    }

    /**
     * @return Client|object An SDK client (or a duck-typed test double exposing
     *                       invoices()->get()).
     */
    private function client(string $environment)
    {
        if ($this->clientFactory !== null) {
            return call_user_func($this->clientFactory, $environment);
        }

        return new Client($this->config->clientConfigForEnvironment($environment));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $path
     */
    private function field(array $payload, array $path): string
    {
        $current = $payload;
        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return '';
            }
            $current = $current[$segment];
        }

        return is_scalar($current) ? (string) $current : '';
    }
}
