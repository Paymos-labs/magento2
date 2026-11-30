<?php

declare(strict_types=1);

namespace Paymos\Payment\Gateway\Validator;

use Magento\Payment\Gateway\Validator\AbstractValidator;
use Magento\Payment\Gateway\Validator\ResultInterface;
use Magento\Payment\Gateway\Validator\ResultInterfaceFactory;
use Paymos\Payment\Service\GeneratedConfigProvider;
use Paymos\Payment\Service\Settings;

/**
 * Ensures Paymos is only offered at checkout when credentials for the active
 * mode (sandbox or live) are present and readable.
 */
class AvailabilityValidator extends AbstractValidator
{
    /** @var GeneratedConfigProvider */
    private $configProvider;

    /** @var Settings */
    private $settings;

    public function __construct(
        ResultInterfaceFactory $resultFactory,
        GeneratedConfigProvider $configProvider,
        Settings $settings
    ) {
        parent::__construct($resultFactory);
        $this->configProvider = $configProvider;
        $this->settings = $settings;
    }

    /**
     * @param array<string, mixed> $validationSubject
     */
    public function validate(array $validationSubject): ResultInterface
    {
        $storeId = $validationSubject['storeId'] ?? null;
        if ($storeId === null && isset($validationSubject['quote']) && is_object($validationSubject['quote'])
            && method_exists($validationSubject['quote'], 'getStoreId')) {
            $storeId = $validationSubject['quote']->getStoreId();
        }

        try {
            $mode = $this->settings->mode($storeId);
            $isValid = $this->configProvider->get()->environment($mode)->isConfigured();
        } catch (\Throwable $e) {
            $isValid = false;
        }

        return $this->createResult($isValid);
    }
}
