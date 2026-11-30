<?php

declare(strict_types=1);

namespace Paymos\Payment\Block\Adminhtml\Refund;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Escaper;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

/**
 * Dedicated adminhtml block for sales/support roles that have
 * Magento_Sales::creditmemo without full System Configuration access.
 */
class Panel extends Template
{
    /** @var Escaper */
    private $escaper;

    /** @var SecureHtmlRenderer|null */
    private $secureRenderer;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null,
        ?Escaper $escaper = null
    ) {
        parent::__construct($context, $data);
        $this->secureRenderer = $secureRenderer;
        $this->escaper = $escaper ?: $context->getEscaper();
    }

    protected function _toHtml(): string
    {
        $html = '';
        $orderId = (int) $this->getRequest()->getParam('paymos_order_id');
        if ($orderId > 0) {
            $orderUrl = $this->getUrl('sales/order/view', ['order_id' => $orderId]);
            $html .= '<p><a href="' . $this->escaper->escapeUrl($orderUrl) . '">'
                . $this->escaper->escapeHtml((string) __('Back to order')) . '</a></p>';
        }

        return $html . PanelRenderer::render(
            $this->getUrl('paymos/refund/manage'),
            $this->escaper,
            $this->secureRenderer
        );
    }
}
