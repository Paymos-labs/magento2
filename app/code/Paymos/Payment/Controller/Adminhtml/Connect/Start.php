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

class Start extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Paymos_Payment::connect';

    private $jsonFactory;
    private $storeManager;
    private $credentialStore;
    private $formKeyValidator;

    public function __construct(
        Action\Context $context,
        JsonFactory $jsonFactory,
        StoreManagerInterface $storeManager,
        CredentialStore $credentialStore,
        ?Validator $formKeyValidator = null
    ) {
        parent::__construct($context);
        $this->jsonFactory = $jsonFactory;
        $this->storeManager = $storeManager;
        $this->credentialStore = $credentialStore;
        $this->formKeyValidator = $formKeyValidator;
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
            if (stripos($sourceUrl, 'https://') !== 0) {
                throw new \RuntimeException((string) __('Magento base URL must use HTTPS.'));
            }
            // The admin page posts its own URL so approval can return the merchant to it.
            // Paymos drops it unless it shares an origin with the base URL above.
            $returnUrl = (string) $request->getPost('paymos_return_url', '');
            $state = (new DeviceConnectClient('https://app.paymos.io'))->start('magento2', $sourceUrl, $returnUrl);
            $this->credentialStore->saveState($state);
            return $json->setData([
                'verification_url' => $state['verification_url'],
                'user_code' => $state['user_code'],
                'interval' => $state['interval'],
            ]);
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
            (string) __('Magento base URL must use HTTPS.'),
            'Paymos CMS and HTTPS store URL are required.',
            'Paymos connection could not be started.',
            'Paymos returned an invalid device authorization response.',
            'Paymos returned an untrusted verification URL.',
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
