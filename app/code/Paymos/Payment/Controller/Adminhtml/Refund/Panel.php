<?php

declare(strict_types=1);

namespace Paymos\Payment\Controller\Adminhtml\Refund;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * Dedicated Paymos refunds status/overpayment page authorized by
 * Magento_Sales::creditmemo so non-config admins never hit 403 after
 * requesting a Paymos refund from the Credit Memo screen.
 */
class Panel extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Sales::creditmemo';

    /** @var PageFactory */
    private $pageFactory;

    public function __construct(Action\Context $context, PageFactory $pageFactory)
    {
        parent::__construct($context);
        $this->pageFactory = $pageFactory;
    }

    public function execute()
    {
        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->prepend(__('Paymos refunds'));
        return $page;
    }
}
