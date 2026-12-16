<?php

declare(strict_types=1);

namespace Paymos\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Paymos\Connect\DeviceConnectClient;
use Paymos\Payment\Service\CredentialStore;
use Paymos\Payment\Service\GeneratedConfigProvider;

class Poll extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Paymos_Payment::connect';

    private $jsonFactory;
    private $storeManager;
    private $credentialStore;
    private $formKeyValidator;
    private $configProvider;

    public function __construct(
        Action\Context $context,
        JsonFactory $jsonFactory,
        StoreManagerInterface $storeManager,
        CredentialStore $credentialStore,
        ?Validator $formKeyValidator = null,
        ?GeneratedConfigProvider $configProvider = null
    ) {
        parent::__construct($context);
        $this->jsonFactory = $jsonFactory;
        $this->storeManager = $storeManager;
        $this->credentialStore = $credentialStore;
        $this->formKeyValidator = $formKeyValidator;
        $this->configProvider = $configProvider;
    }

    public function execute()
    {
        $json = $this->jsonFactory->create();
        $request = $this->getRequest();
        if (!$request->isPost()
            || ($this->formKeyValidator !== null && !$this->formKeyValidator->validate($request))) {
            return $json->setHttpResponseCode(403)->setData([
                'error' => (string) __('Invalid form key or request method.'),
            ]);
        }

        try {
            $defaultStore = $this->storeManager->getDefaultStoreView();
            if ($defaultStore === null) {
                throw new \RuntimeException((string) __('Default Magento store view was not found.'));
            }
            $sourceUrl = rtrim((string) $defaultStore->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), '/');
            $state = $this->credentialStore->loadState();
            if (!isset($state['device_code'])) {
                throw new \RuntimeException((string) __('No active Paymos connection request.'));
            }
            $result = (new DeviceConnectClient('https://app.paymos.io'))->poll((string) $state['device_code']);
            if ($result['status'] === 'connected') {
                if ($result['plugin'] !== 'magento2' || rtrim((string) $result['source_url'], '/') !== $sourceUrl) {
                    throw new \RuntimeException((string) __('Paymos connection response does not match this Magento store.'));
                }
                $this->credentialStore->saveCredentials($result['credentials']);
                $this->credentialStore->clearState();
                if ($this->configProvider !== null) {
                    $this->configProvider->reset();
                }
                return $json->setData(['status' => 'connected']);
            }
            if (in_array($result['status'], ['authorization_pending', 'slow_down'], true)) {
                return $json->setData(['status' => $result['status']]);
            }
            $this->credentialStore->clearState();
            throw new \RuntimeException((string) __('Paymos connection was denied or expired.'));
        } catch (\Throwable $exception) {
            return $json->setHttpResponseCode(400)->setData(['error' => self::safeConnectError($exception)]);
        }
    }

    private static function safeConnectError(\Throwable $exception): string
    {
        $fallback = 'Paymos connection failed.';
        if (!$exception instanceof \RuntimeException && !$exception instanceof \InvalidArgumentException) {
            return $fallback;
        }

        $message = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $exception->getMessage()));
        $allowedExact = [
            (string) __('Default Magento store view was not found.'),
            (string) __('No active Paymos connection request.'),
            (string) __('Paymos connection response does not match this Magento store.'),
            (string) __('Paymos connection was denied or expired.'),
            'Paymos device code is required.',
            'Paymos returned no CMS configuration.',
            'Paymos returned an invalid CMS configuration.',
            'Paymos connection failed.',
        ];
        if (in_array($message, $allowedExact, true)) {
            return $message;
        }
        if (strpos($message, 'Paymos connection failed: ') === 0) {
            $detail = trim(substr($message, strlen('Paymos connection failed: ')));
            if ($detail !== '' && strlen($detail) <= 240) {
                return 'Paymos connection failed: ' . $detail;
            }
        }

        return $fallback;
    }
}
