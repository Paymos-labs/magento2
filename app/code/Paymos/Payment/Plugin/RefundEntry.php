<?php

declare(strict_types=1);

namespace Paymos\Payment\Plugin;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Paymos\Payment\Service\RefundAdapter;
use Paymos\Payment\Service\RefundIntentStore;
use Paymos\Payment\Service\RefundNativeGateway;
use Paymos\Payment\Service\Logger;

class RefundEntry
{
    private $request;
    private $authorization;
    private $formKey;
    private $redirects;
    private $adapter;
    private $native;
    private $messages;
    private $logger;

    public function __construct(RequestInterface $request, AuthorizationInterface $authorization, Validator $formKey,
        RedirectFactory $redirects, RefundAdapter $adapter, RefundNativeGateway $native, ManagerInterface $messages, Logger $logger)
    {
        $this->request = $request;
        $this->authorization = $authorization;
        $this->formKey = $formKey;
        $this->redirects = $redirects;
        $this->adapter = $adapter;
        $this->native = $native;
        $this->messages = $messages;
        $this->logger = $logger;
    }

    public function aroundExecute($subject, callable $proceed)
    {
        $invoice = $this->request->getParam('invoice_id');
        $invoiceId = $invoice ? (int) $invoice : null;
        $orderId = $this->native->entryOrderId((int) $this->request->getParam('order_id'), $invoiceId);
        if (!$this->native->isPaymos($orderId)) {
            return $proceed();
        }
        try {
            $this->assertProtected();
            $input = $this->request->getPost('creditmemo');
            if (!is_array($input) || $this->request->getParam('creditmemo_id')) {
                throw new \RuntimeException('refund_native_new_draft_required');
            }
            $this->adapter->submit($orderId, 'full', (string) $this->request->getParam('paymos_refund_token'), $input, $invoiceId);
        } catch (\Throwable $error) {
            $this->logger->warning('Paymos credit memo refused', ['order_id' => $orderId, 'reason' => $error->getMessage()]);
            $reason = $error->getMessage();
            if (in_array($reason, ['refund_reconnect_required', 'refunds_not_enabled'], true)) {
                $message = __('Refunds through Paymos are not available for this connection right now. Click Connect Paymos below to reconnect, then create the credit memo again.');
            } elseif (in_array($reason, ['refund_native_connection_unsupported', 'refund_native_requires_innodb', 'refund_native_resource_requires_verification'], true)) {
                $message = __('Magento did not save this credit memo because this order or store database configuration cannot be refunded automatically through Paymos (for example, split database or store credit / gift card balance applied to the order).');
            } else {
                $message = __('Magento did not save this credit memo. To go through Paymos, the credit memo must cover the full order, with no adjustments and no comment. Refunds already started for this order are listed under Paymos refunds below.');
            }
            $this->messages->addErrorMessage($message);
            // Pending and refusal both return to the Paymos panel; native Save never runs.
            [$path, $params] = $this->redirectTarget($orderId);
            return $this->redirects->create()->setPath($path, $params);
        }
        $this->messages->addNoticeMessage(__('Full refund requested through Paymos. Magento saves the credit memo only after the refund completes. See its status under Paymos refunds below.'));
        [$path, $params] = $this->redirectTarget($orderId);
        return $this->redirects->create()->setPath($path, $params);
    }

    /**
     * Route creditmemo-only admins (without Magento_Config::config) to the
     * dedicated Magento_Sales::creditmemo refund panel instead of 403ing on
     * System Configuration.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function redirectTarget(int $orderId): array
    {
        if ($this->authorization->isAllowed('Magento_Config::config')) {
            return ['adminhtml/system_config/edit', ['section' => 'payment', 'paymos_order_id' => $orderId]];
        }
        if ($this->authorization->isAllowed('Magento_Sales::creditmemo')) {
            return ['paymos/refund/panel', ['paymos_order_id' => $orderId]];
        }
        return ['sales/order/view', ['order_id' => $orderId]];
    }

    public function afterToHtml($subject, string $html): string
    {
        $invoice = $this->request->getParam('invoice_id');
        $orderId = $this->native->entryOrderId((int) $this->request->getParam('order_id'), $invoice ? (int) $invoice : null);
        if (!$this->native->isPaymos($orderId)) {
            return $html;
        }
        return $html . '<input type="hidden" name="paymos_refund_token" value="' . RefundIntentStore::uuid() . '" />';
    }

    public function assertProtected(): void
    {
        if (!$this->request->isPost() || !$this->authorization->isAllowed('Magento_Sales::creditmemo')
            || !$this->formKey->validate($this->request)) {
            throw new \RuntimeException('refund_access_denied');
        }
    }
}
