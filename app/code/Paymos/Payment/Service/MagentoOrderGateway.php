<?php

declare(strict_types=1);

namespace Paymos\Payment\Service;

use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Payment\Transaction as PaymentTransaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\Service\InvoiceService;
use Paymos\Plugin\AmountGuard;

/**
 * Concrete Magento implementation of the order operations the OrderMapper needs.
 * Wraps OrderRepository, InvoiceService, DB\Transaction and InvoiceSender.
 *
 * A paid order is invoiced and moved to the Processing state (NOT Complete —
 * Complete means shipped). Cancellation goes through Order::cancel() so stock is
 * released. All mutations are guarded against an order that no longer permits
 * the transition (idempotent under webhook re-delivery).
 *
 * @see Magento\Sales\Model\Service\InvoiceService::prepareInvoice
 * @see Magento\Sales\Model\Order (STATE_PROCESSING, STATE_CANCELED, cancel())
 */
class MagentoOrderGateway implements MagentoOrderGatewayInterface
{
    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var InvoiceService */
    private $invoiceService;

    /** @var TransactionFactory */
    private $transactionFactory;

    /** @var InvoiceSender */
    private $invoiceSender;

    /** @var Logger */
    private $logger;

    /** @var Settings */
    private $settings;

    /** @var OrderFactory|null */
    private $orderFactory;

    /** @var OrderResource|null */
    private $orderResource;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        InvoiceService $invoiceService,
        TransactionFactory $transactionFactory,
        InvoiceSender $invoiceSender,
        Logger $logger,
        Settings $settings,
        ?OrderFactory $orderFactory = null,
        ?OrderResource $orderResource = null
    ) {
        $this->orderRepository = $orderRepository;
        $this->invoiceService = $invoiceService;
        $this->transactionFactory = $transactionFactory;
        $this->invoiceSender = $invoiceSender;
        $this->logger = $logger;
        $this->settings = $settings;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
    }

    /**
     * @return array{order_id:int, increment_id:string, amount:string, currency:string, state:string, status:string, is_paid:bool}|null
     */
    public function loadOrder(int $orderId)
    {
        $order = $this->getOrder($orderId);
        if ($order === null) {
            return null;
        }

        $totalPaid = (float) $order->getTotalPaid();

        return [
            'order_id' => (int) $order->getEntityId(),
            'store_id' => (int) $order->getStoreId(),
            'increment_id' => (string) $order->getIncrementId(),
            'amount' => (string) $order->getGrandTotal(),
            'currency' => strtoupper((string) $order->getOrderCurrencyCode()),
            'state' => (string) $order->getState(),
            'status' => (string) $order->getStatus(),
            'is_paid' => $totalPaid > 0.0 || $order->getState() === Order::STATE_PROCESSING || $order->getState() === Order::STATE_COMPLETE,
        ];
    }

    public function invoiceOrder(int $orderId, string $paidStatus, string $comment, string $transactionId, bool $notifyCustomer): void
    {
        $order = $this->getOrder($orderId);
        if ($order === null) {
            throw new \RuntimeException('Magento order to invoice was not found.');
        }
        if ($order->getState() === Order::STATE_CANCELED) {
            throw new \RuntimeException('A canceled Magento order cannot be invoiced automatically.');
        }

        // A redirect gateway parks the order in "payment review" while the buyer
        // pays, and Magento refuses to invoice an order in that state. This webhook
        // IS the outcome of that review, so lift the order out of it BEFORE asking
        // canInvoice() — otherwise the invoice is silently skipped and the order
        // ends up in a paid status with no payment recorded and no invoice
        // document at all, which is what a live 2.4.7-p3 store did on every order.
        if ($order->isPaymentReview()) {
            $order->setState(Order::STATE_PROCESSING);
        }

        // A retry after the native transaction committed must reuse that exact
        // paid invoice. A state label or canInvoice() === false is not proof.
        $alreadyInvoiced = false;
        foreach ($order->getInvoiceCollection()->clear() as $existingInvoice) {
            if ((int) $existingInvoice->getState() === \Magento\Sales\Model\Order\Invoice::STATE_PAID
                && (string) $existingInvoice->getTransactionId() === $transactionId
                && AmountGuard::amountsEqual($existingInvoice->getGrandTotal(), $order->getGrandTotal())
                && strtoupper((string) $existingInvoice->getOrderCurrencyCode()) === strtoupper((string) $order->getOrderCurrencyCode())
            ) {
                $alreadyInvoiced = true;
                break;
            }
        }
        if (!$alreadyInvoiced) {
            if (!$order->canInvoice()) {
                throw new \RuntimeException('Magento order cannot be invoiced and has no matching paid invoice.');
            }
            $payment = $order->getPayment();
            if ($payment === null) {
                throw new \RuntimeException('Magento order has no payment to invoice.');
            }
            $payment->setLastTransId($transactionId);
            $payment->setTransactionId($transactionId);
            // This verified settlement completes the redirect authorization.
            // Otherwise Magento register() may leave an offline invoice open.
            $payment->setIsTransactionPending(false);
            $payment->setIsTransactionClosed(true);

            $invoice = $this->invoiceService->prepareInvoice($order);
            if (!$invoice || (float) $invoice->getTotalQty() <= 0
                || !AmountGuard::amountsEqual($invoice->getGrandTotal(), $order->getGrandTotal())
            ) {
                throw new \RuntimeException('Magento could not prepare a full invoice for the Paymos payment.');
            }
            $invoice->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_OFFLINE);
            $invoice->setTransactionId($transactionId);
            $invoice->register();
            if ((int) $invoice->getState() !== \Magento\Sales\Model\Order\Invoice::STATE_PAID) {
                throw new \RuntimeException('Magento did not register the Paymos invoice as paid.');
            }
            if (method_exists($payment, 'addTransaction')) {
                $paymentTransaction = $payment->addTransaction(
                    PaymentTransaction::TYPE_CAPTURE,
                    $invoice,
                    false
                );
                if (is_object($paymentTransaction) && method_exists($paymentTransaction, 'setIsClosed')) {
                    $paymentTransaction->setIsClosed(true);
                }
            }

            $transactionSave = $this->transactionFactory->create()
                ->addObject($invoice)
                ->addObject($invoice->getOrder());
            $transactionSave->save();

            if ($notifyCustomer) {
                try {
                    $this->invoiceSender->send($invoice);
                } catch (\Exception $e) {
                    $this->logFailure('Paymos could not send the invoice email.', ['error' => $e->getMessage()]);
                }
            }
        }

        // Virtual/downloadable orders transition straight to COMPLETE during
        // invoice save, and a delayed snapshot retry must not undo fulfilment or
        // a later refund. Preserve COMPLETE/CLOSED instead of overwriting to PROCESSING.
        if (in_array((string) $order->getState(), [Order::STATE_COMPLETE, Order::STATE_CLOSED], true)) {
            if (!$alreadyInvoiced) {
                $order->addCommentToStatusHistory($comment, $order->getStatus())->setIsCustomerNotified(false);
                $this->orderRepository->save($order);
            }
            return;
        }

        $order->setState(Order::STATE_PROCESSING);
        $order->setStatus($paidStatus !== '' ? $paidStatus : Order::STATE_PROCESSING);
        $order->addCommentToStatusHistory($comment, $order->getStatus())->setIsCustomerNotified(false);
        $this->orderRepository->save($order);
    }

    public function cancelOrder(int $orderId, string $comment): void
    {
        $order = $this->getOrder($orderId);
        if ($order === null) {
            return;
        }

        if ((method_exists($order, 'isCanceled') && $order->isCanceled())
            || (string) $order->getState() === Order::STATE_CANCELED) {
            return;
        }

        // Never cancel an order that already received payment or reached a paid state.
        if ((float) $order->getTotalPaid() > 0.0
            || in_array((string) $order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE, Order::STATE_CLOSED], true)) {
            return;
        }

        // AuthorizeCommand marks redirect orders pending, placing them in
        // STATE_PAYMENT_REVIEW where Magento's Order::canCancel() always returns
        // false. Lift payment_review before cancelling so Order::cancel() runs
        // and fires order_cancel_after to release MSI/legacy stock reservations.
        if ((method_exists($order, 'isPaymentReview') && $order->isPaymentReview())
            || (string) $order->getState() === Order::STATE_PAYMENT_REVIEW) {
            $payment = $order->getPayment();
            if ($payment !== null && method_exists($payment, 'setIsTransactionPending')) {
                $payment->setIsTransactionPending(false);
            }
            $order->setState(Order::STATE_PENDING_PAYMENT);
        }

        if (!$order->canCancel()) {
            throw new \RuntimeException('Magento order cannot be canceled.');
        }

        $order->cancel();
        if (!((method_exists($order, 'isCanceled') && $order->isCanceled())
            || (string) $order->getState() === Order::STATE_CANCELED)) {
            throw new \RuntimeException('Magento order did not transition to canceled.');
        }

        $order->addCommentToStatusHistory($comment, $order->getStatus())->setIsCustomerNotified(false);
        $this->orderRepository->save($order);
    }

    public function setStatus(int $orderId, string $status, string $comment): void
    {
        $order = $this->getOrder($orderId);
        if ($order === null) {
            return;
        }

        if ($status !== '') {
            $order->setStatus($status);
        }
        $order->addCommentToStatusHistory($comment, $order->getStatus());
        $this->orderRepository->save($order);
    }

    public function hasPaymentFlag(int $orderId, string $key): bool
    {
        $order = $this->getOrder($orderId);
        if ($order === null || $order->getPayment() === null) {
            return false;
        }

        $value = $order->getPayment()->getAdditionalInformation($key);

        return $value !== null && $value !== '';
    }

    public function setPaymentFlag(int $orderId, string $key, string $value): void
    {
        $order = $this->getOrder($orderId);
        if ($order === null || $order->getPayment() === null) {
            return;
        }

        $order->getPayment()->setAdditionalInformation($key, $value);
        $this->orderRepository->save($order);
    }

    public function addComment(int $orderId, string $comment): void
    {
        $order = $this->getOrder($orderId);
        if ($order === null) {
            return;
        }

        $order->addCommentToStatusHistory($comment, $order->getStatus());
        $this->orderRepository->save($order);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $message, array $context = []): void
    {
        if (!$this->settings->debugEnabled()) {
            return;
        }

        $this->logger->info($message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function logFailure(string $message, array $context = []): void
    {
        $this->logger->warning($message, $context);
    }

    private function getOrder(int $orderId): ?Order
    {
        // Load a fresh isolated Order instance instead of resetting OrderRepository's
        // cached singleton in place (which strips extension_attributes like
        // shipping_assignments on the shared registry instance).
        if ($this->orderFactory !== null && $this->orderResource !== null) {
            $order = $this->orderFactory->create();
            $this->orderResource->load($order, $orderId);
            return ($order instanceof Order && $order->getEntityId()) ? $order : null;
        }

        try {
            $order = $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException $e) {
            return null;
        }

        if (!$order instanceof Order) {
            return null;
        }

        return $order->getEntityId() ? $order : null;
    }
}
