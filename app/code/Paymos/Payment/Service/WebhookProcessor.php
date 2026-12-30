<?php

declare(strict_types=1);

namespace Paymos\Payment\Service;

use Paymos\Client;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\EventStoreInterface;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

/**
 * Orchestrates a Paymos webhook for Magento, end to end:
 *
 *   verify (HMAC across sandbox+live secrets) + dedup
 *     -> non-invoice event? commit + 200 "ignored"
 *     -> assert payload environment matches the matched secret's environment
 *     -> find the order snapshot by external_order_id; assert it matches
 *     -> reverse-verify terminal events against the live API (anti-spoof)
 *     -> OrderMapper (StatusMapper -> roll-back guard -> AmountGuard -> mutate)
 *     -> commit dedup on success, release on failure (so the server retries)
 *
 * HTTP codes are the retry contract: duplicate->200, event still being
 * processed by another delivery->409, signature mismatch->401, timestamp
 * skew->401, invalid payment evidence->400, internal/config error->500. There is no 202 — a
 * 2xx tells the server to stop retrying.
 */
class WebhookProcessor
{
    /** @var Config */
    private $config;

    /** @var SnapshotRepositoryInterface */
    private $snapshots;

    /** @var EventStoreInterface */
    private $eventStore;

    /** @var OrderMapper */
    private $orderMapper;

    /** @var callable|null */
    private $clientFactory;

    private $refunds;

    public function __construct(
        Config $config,
        SnapshotRepositoryInterface $snapshots,
        EventStoreInterface $eventStore,
        OrderMapper $orderMapper,
        ?callable $clientFactory = null,
        ?RefundAdapter $refunds = null
    ) {
        $this->config = $config;
        $this->snapshots = $snapshots;
        $this->eventStore = $eventStore;
        $this->orderMapper = $orderMapper;
        $this->clientFactory = $clientFactory;
        $this->refunds = $refunds;
    }

    public function handle($rawBody, $signatureHeader, bool $notifyCustomer, $now = null): CallbackResult
    {
        try {
            $verified = (new MultiEnvironmentWebhookVerifier($this->config->webhookSecrets(), $this->eventStore))
                ->process($signatureHeader, $rawBody, $now);
            $environment = $verified->environment();
            $event = $verified->event();

            if (strpos($event->type(), 'withdrawal.') === 0 && $this->refunds !== null) {
                $handled = $this->refunds->handleEvent($event, $environment);
                $this->commitEvent();
                return new CallbackResult(200, $handled ? 'OK' : 'Ignored');
            }

            if (!$event->isInvoiceEvent()) {
                $this->commitEvent();
                return new CallbackResult(200, 'OK');
            }

            $this->assertPayloadEnvironment($event, $environment);
            $mismatchOutcome = null;
            $this->applyVerifiedEvent($event, $environment, $notifyCustomer, $mismatchOutcome);
            $this->commitEvent();

            if ($mismatchOutcome === 'manual_review') {
                return new CallbackResult(200, 'Manual review: environment_mismatch');
            }
            if ($mismatchOutcome === 'ignored') {
                return new CallbackResult(200, 'Ignored: environment_mismatch');
            }

            return new CallbackResult(200, 'OK');
        } catch (DuplicateEventException $e) {
            return new CallbackResult(200, 'OK', true);
        } catch (EventInProgressException $e) {
            // Another delivery of this event holds the lock and has not finished.
            // Not a duplicate: a 2xx would mark it delivered even if that delivery
            // then fails. 409 makes the server retry; the lock is not ours to drop.
            return new CallbackResult(409, 'In progress');
        } catch (SignatureMismatchException $e) {
            return new CallbackResult(401, 'Bad signature');
        } catch (TimestampSkewException $e) {
            return new CallbackResult(401, 'Bad timestamp');
        } catch (\InvalidArgumentException $e) {
            $this->releaseEvent();
            $this->orderMapper->gateway()->logFailure('Paymos Magento configuration error.', ['error' => $e->getMessage()]);
            return new CallbackResult(500, 'Configuration error');
        } catch (\UnexpectedValueException $e) {
            $released = $this->releaseEvent();
            $this->orderMapper->gateway()->logFailure('Paymos Magento webhook processing failed: evidence mismatch.', ['error' => $e->getMessage()]);
            return new CallbackResult($released ? 400 : 500, 'Invalid payment evidence');
        } catch (\Throwable $e) {
            // A RuntimeException (snapshot/order/reverse-verify/amount) OR any
            // PHP Error during mutation must still release the in-flight dedup
            // lock, otherwise the event is durably marked seen and never retried.
            $this->releaseEvent();
            $this->orderMapper->gateway()->logFailure('Paymos Magento webhook processing failed.', ['error' => $e->getMessage()]);
            return new CallbackResult(500, 'Processing failed');
        }
    }

    private function applyVerifiedEvent(WebhookEvent $event, string $environment, bool $notifyCustomer, ?string &$mismatchOutcome = null): void
    {
        $externalOrderId = $event->externalOrderId();
        if ($externalOrderId === '') {
            throw new \UnexpectedValueException('Paymos webhook payload is missing the external order id.');
        }

        $row = $this->snapshots->findByExternalOrderId($externalOrderId);
        if (!is_array($row)) {
            throw new \UnexpectedValueException('Paymos Magento invoice snapshot was not found.');
        }

        $this->snapshots->synchronized((int) $row['order_id'], function () use ($event, $environment, $notifyCustomer, &$mismatchOutcome): void {
            $this->applyOwnedEvent($event, $environment, $notifyCustomer, $mismatchOutcome);
        });
    }

    private function applyOwnedEvent(WebhookEvent $event, string $environment, bool $notifyCustomer, ?string &$mismatchOutcome = null): void
    {
        $row = $this->snapshots->findByExternalOrderId($event->externalOrderId());
        if (!is_array($row)) {
            throw new \UnexpectedValueException('Paymos Magento invoice snapshot was not found.');
        }

        $this->assertRowMatchesEvent($row, $event, $environment);
        $order = $this->orderMapper->loadSnapshotOrder($row);
        $activeEnvironment = $this->orderMapper->activeMode((int) $order['store_id']);
        $action = StatusMapper::invoiceAction($event->type(), $event->status());

        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)) {
            $this->snapshots->assertLocked((int) $row['order_id']);
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                $this->orderMapper->noteEnvironmentMismatch(
                    (int) $order['order_id'],
                    $event->invoiceId(),
                    $environment,
                    $activeEnvironment
                );
                $this->snapshots->updateStatus($event->invoiceId(), 'payment_review');
                $mismatchOutcome = 'manual_review';
            } else {
                $this->orderMapper->gateway()->log(
                    'Paymos ignored webhook due to environment mismatch.',
                    [
                        'reason' => 'environment_mismatch',
                        'order_id' => (int) $order['order_id'],
                        'paymos_invoice_id' => $event->invoiceId(),
                        'attempt_environment' => EnvironmentGuard::normalize($environment),
                        'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
                        'event_type' => $event->type(),
                    ]
                );
                $mismatchOutcome = 'ignored';
            }
            return;
        }

        if ($this->requiresReverseVerify($event)) {
            $result = (new InvoiceReverseVerifier($this->client($environment)))->verify($event, [
                'invoice_id' => (string) $row['paymos_invoice_id'],
                'project_id' => (string) $row['project_id'],
                'external_order_id' => (string) $row['external_order_id'],
                'amount' => (string) $row['amount'],
                'currency' => (string) $row['currency'],
                'environment' => $environment,
            ]);

            if (!$result->isVerified()) {
                throw new \UnexpectedValueException('Paymos reverse verification failed: ' . $result->reason());
            }
        }

        $this->snapshots->assertLocked((int) $row['order_id']);
        // Nothing leaves a final status on the server (Invoice.IsTerminal), so an
        // event that arrives after one is an out-of-order redelivery. It must not
        // comment on or move the order, nor overwrite the final status — that
        // would put the row back into the reconciler's window.

        // invoice-late-payment: money crossed the invoice's total AFTER it closed. The order keeps
        // its decision — one native status-history comment (no state change) plus a per-invoice
        // marker in the snapshot store, decided BEFORE the stale-after-final guard above (a late
        // event arrives after a terminal status by definition). No invoice, state or stock action;
        // the marker makes a sequential duplicate or a redelivery silent.
        if (StatusMapper::invoiceAction($event->type(), $event->status()) === StatusMapper::ACTION_NOTE_PAID_LATE) {
            $orderId = (int) $row['order_id'];
            $flagKey = 'paymos_paid_late' . ($event->invoiceId() !== '' ? ':' . $event->invoiceId() : '');
            if ($this->orderMapper->gateway()->hasPaymentFlag($orderId, $flagKey)) {
                $this->orderMapper->gateway()->log(
                    'Paymos paid-late note already recorded. Invoice: ' . $event->invoiceId()
                );
                return;
            }

            $this->orderMapper->gateway()->addComment(
                $orderId,
                'Paymos: the customer finished paying for this order after the invoice closed. Check stock, then fulfil the order manually or refund the payment. Invoice: ' . $event->invoiceId()
            );
            // The snapshot store is INSERT-only by design (a renewed invoice is a new row), so the
            // marker lives on the ORDER's payment KV — one note per invoice, whatever the redelivery.
            $this->orderMapper->gateway()->setPaymentFlag($orderId, $flagKey, $event->id() !== '' ? $event->id() : '1');
            return;
        }

        if (($row['status'] ?? '') === 'payment_review'
            && StatusMapper::invoiceAction($event->type(), $event->status()) !== StatusMapper::ACTION_PAYMENT_COMPLETE) {
            return;
        }
        if (StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '')) {
            $this->orderMapper->gateway()->log(
                'Paymos ignored an invoice status that arrived after a final one. Invoice: ' . $event->invoiceId(),
                ['final_status' => (string) $row['status'], 'event_type' => $event->type()]
            );
            return;
        }


        // Mutate the order first; only then persist the last-known status. If
        // apply() throws (e.g. AmountGuard holds the order for manual review), the
        // event is released for retry and the snapshot status must NOT be advanced
        // to a terminal value the order never actually reached.
        if ($this->orderMapper->wouldRollBackPaidOrder($this->orderMapper->loadSnapshotOrder($row),
            StatusMapper::invoiceAction($event->type(), $event->status()))) {
            return;
        }
        $applied = $this->orderMapper->apply($event, $row, $notifyCustomer);
        if (StatusMapper::invoiceAction($event->type(), $event->status()) === StatusMapper::ACTION_PAYMENT_COMPLETE && !$applied) {
            $this->snapshots->updateStatus($event->invoiceId(), 'payment_review');
            throw new \RuntimeException('Paymos payment is awaiting native order review.');
        }

        $this->snapshots->updateStatus($event->invoiceId(), $event->status());
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertRowMatchesEvent(array $row, WebhookEvent $event, string $environment): void
    {
        if ((string) $row['environment'] !== $environment) {
            throw new \UnexpectedValueException('Paymos event environment does not match the Magento invoice snapshot.');
        }
        if ((string) $row['project_id'] === '' || $event->projectId() === '' || (string) $row['project_id'] !== $event->projectId()) {
            throw new \UnexpectedValueException('Paymos event project does not match the Magento invoice snapshot.');
        }
        if ((string) $row['external_order_id'] === '' || $event->externalOrderId() === '' || (string) $row['external_order_id'] !== $event->externalOrderId()) {
            throw new \UnexpectedValueException('Paymos event external order does not match the Magento invoice snapshot.');
        }
        if ((string) $row['paymos_invoice_id'] === '' || $event->invoiceId() === '' || (string) $row['paymos_invoice_id'] !== $event->invoiceId()) {
            throw new \UnexpectedValueException('Paymos event invoice id does not match the Magento invoice snapshot.');
        }
    }

    private function assertPayloadEnvironment(WebhookEvent $event, string $environment): void
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $isTest = array_key_exists('is_test', $data) ? $data['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $environment)) {
            throw new \UnexpectedValueException('Webhook payload is_test does not match verified environment.');
        }
    }

    private function requiresReverseVerify(WebhookEvent $event): bool
    {
        $action = StatusMapper::invoiceAction($event->type(), $event->status());

        return in_array($action, [
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
            StatusMapper::ACTION_NOTE_PAID_LATE,
        ], true);
    }

    private function client(string $environment): Client
    {
        if ($this->clientFactory !== null) {
            return call_user_func($this->clientFactory, $environment);
        }

        return new Client($this->config->clientConfigForEnvironment($environment));
    }

    private function commitEvent(): void
    {
        if (method_exists($this->eventStore, 'commit')) {
            if ($this->eventStore->commit() === false) {
                throw new \RuntimeException('Paymos event reservation could not be committed.');
            }
        }
    }

    private function releaseEvent(): bool
    {
        try {
            if (method_exists($this->eventStore, 'release')) {
                $this->eventStore->release();
            }
            return true;
        } catch (\Throwable $error) {
            $this->orderMapper->gateway()->logFailure('Paymos Magento event release failed.', ['error' => $error->getMessage()]);
            return false;
        }
    }
}
