<?php

declare(strict_types=1);

namespace Paymos\Payment\Controller\Payment;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw as RawResult;
use Magento\Framework\Controller\Result\RawFactory;
use Paymos\Payment\Service\CallbackResult;
use Paymos\Payment\Service\EventStore;
use Paymos\Payment\Service\GeneratedConfigProvider;
use Paymos\Payment\Service\InvoiceSnapshotRepository;
use Paymos\Payment\Service\MagentoOrderGateway;
use Paymos\Payment\Service\OrderMapper;
use Paymos\Payment\Service\PaymosClientFactory;
use Paymos\Payment\Service\RefundAdapter;
use Paymos\Payment\Service\Settings;
use Paymos\Payment\Service\WebhookProcessor;

/**
 * Receives signed Paymos webhooks at paymos/payment/callback.
 *
 * Implements HttpPostActionInterface (POST marker) and CsrfAwareActionInterface
 * so the external webhook is exempt from Magento's form-key CSRF check. The
 * exemption only lets the request through — the Paymos HMAC signature
 * (verified in WebhookProcessor) is the sole trust boundary, and an invalid
 * signature returns 401.
 *
 * Webhook signature algorithm (handled by the SDK, NOT this controller): hex
 * HMAC-SHA256 over "{ts}.{rawBody}" in the X-Webhook-Signature header. This is
 * different from the base64 API request signing — never conflate the two.
 *
 * @see Magento\Framework\App\CsrfAwareActionInterface
 */
/**
 * NOT final — and no class in this module may be.
 *
 * Magento generates an Interceptor subclass for every DI-resolved class so its
 * plugins can wrap it; a final class makes that generated file fatal at include
 * time. On a controller the fatal is served as HTTP 200, so Paymos reads a webhook
 * delivery as successful and never retries — a payment is lost in silence.
 */
class Callback implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /** @var HttpRequest */
    private $request;

    /** @var RawFactory */
    private $rawFactory;

    /** @var GeneratedConfigProvider */
    private $configProvider;

    /** @var InvoiceSnapshotRepository */
    private $snapshots;

    /** @var EventStore */
    private $eventStore;

    /** @var MagentoOrderGateway */
    private $orderGateway;

    /** @var PaymosClientFactory */
    private $clientFactory;

    /** @var Settings */
    private $settings;

    /** @var RefundAdapter|null */
    private $refunds;

    public function __construct(
        HttpRequest $request,
        RawFactory $rawFactory,
        GeneratedConfigProvider $configProvider,
        InvoiceSnapshotRepository $snapshots,
        EventStore $eventStore,
        MagentoOrderGateway $orderGateway,
        PaymosClientFactory $clientFactory,
        Settings $settings,
        ?RefundAdapter $refunds = null
    ) {
        $this->request = $request;
        $this->rawFactory = $rawFactory;
        $this->configProvider = $configProvider;
        $this->snapshots = $snapshots;
        $this->eventStore = $eventStore;
        $this->orderGateway = $orderGateway;
        $this->clientFactory = $clientFactory;
        $this->settings = $settings;
        $this->refunds = $refunds;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // Allow the request through; Paymos signature verification is the trust
        // boundary, not the Magento form key.
        return true;
    }

    /**
     * @return RawResult
     */
    public function execute()
    {
        $rawBody = (string) $this->request->getContent();
        $signature = $this->signatureHeader();

        try {
            $processor = new WebhookProcessor(
                $this->configProvider->get(),
                $this->snapshots,
                $this->eventStore,
                new OrderMapper($this->orderGateway, $this->settings),
                $this->clientFactory->asCallable(),
                $this->refunds
            );

            // Always notify the customer on the paid invoice — this is the buyer's
            // payment receipt. It must NOT be tied to the diagnostics flag.
            $result = $processor->handle(
                $rawBody,
                $signature,
                true
            );
        } catch (\Throwable $e) {
            $this->orderGateway->logFailure('Paymos webhook bootstrap failed.', ['error' => $e->getMessage()]);
            $result = new CallbackResult(500, 'Configuration error');
        }

        return $this->rawFactory->create()
            ->setHttpResponseCode($result->httpCode())
            ->setHeader('Content-Type', 'text/plain; charset=utf-8', true)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setContents($result->message());
    }

    /**
     * The server sends X-Webhook-Signature; Magento header lookup is
     * case-insensitive but be explicit about the canonical name.
     */
    private function signatureHeader(): string
    {
        $value = $this->request->getHeader('X-Webhook-Signature');

        return $value === false || $value === null ? '' : (string) $value;
    }
}
