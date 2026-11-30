<?php

declare(strict_types=1);

namespace Paymos\Payment\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory;

/**
 * Order statuses offered for the "New order status" admin field (while the
 * customer is paying on Paymos hosted checkout). Includes Pending Payment,
 * Payment Review, and New statuses so the default `pending_payment` value from
 * config.xml is always selectable and never silently overwritten on config save.
 */
class PendingPaymentStatus implements OptionSourceInterface
{
    /** @var CollectionFactory */
    private $statusCollectionFactory;

    public function __construct(CollectionFactory $statusCollectionFactory)
    {
        $this->statusCollectionFactory = $statusCollectionFactory;
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function toOptionArray(): array
    {
        $statuses = $this->statusCollectionFactory->create()->joinStates();
        $allowedStates = [
            Order::STATE_PENDING_PAYMENT => 0,
            Order::STATE_PAYMENT_REVIEW => 1,
            Order::STATE_NEW => 2,
        ];

        $buckets = [0 => [], 1 => [], 2 => []];
        $seen = [];
        foreach ($statuses as $status) {
            $state = (string) $status->getState();
            $code = (string) $status->getStatus();
            if (!isset($allowedStates[$state]) || $code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $buckets[$allowedStates[$state]][] = [
                'value' => $code,
                'label' => (string) $status->getLabel(),
            ];
        }

        $options = array_merge($buckets[0], $buckets[1], $buckets[2]);
        if ($options === []) {
            $options[] = ['value' => 'pending_payment', 'label' => (string) __('Pending Payment')];
        }

        return $options;
    }
}
