<?php

declare(strict_types=1);

namespace Paymos\Payment\Cron;

use Paymos\Payment\Service\EventStore;
use Paymos\Payment\Service\GeneratedConfigProvider;
use Paymos\Payment\Service\InvoiceSnapshotRepository;
use Paymos\Payment\Service\MagentoOrderGateway;
use Paymos\Payment\Service\OrderMapper;
use Paymos\Payment\Service\PaymosClientFactory;
use Paymos\Payment\Service\Reconciler;
use Paymos\Payment\Service\Settings;

/**
 * Cron entry point that reconciles recent non-terminal Paymos invoices against
 * the API (catches any webhook that never arrived). Wired in etc/crontab.xml.
 * No-op when no credentials are configured.
 */
class ReconcileInvoices
{
    /** @var GeneratedConfigProvider */
    private $configProvider;

    /** @var InvoiceSnapshotRepository */
    private $snapshots;

    /** @var MagentoOrderGateway */
    private $orderGateway;

    /** @var PaymosClientFactory */
    private $clientFactory;

    /** @var Settings */
    private $settings;

    /** @var EventStore|null */
    private $eventStore;

    public function __construct(
        GeneratedConfigProvider $configProvider,
        InvoiceSnapshotRepository $snapshots,
        MagentoOrderGateway $orderGateway,
        PaymosClientFactory $clientFactory,
        Settings $settings,
        ?EventStore $eventStore = null
    ) {
        $this->configProvider = $configProvider;
        $this->snapshots = $snapshots;
        $this->orderGateway = $orderGateway;
        $this->clientFactory = $clientFactory;
        $this->settings = $settings;
        $this->eventStore = $eventStore;
    }

    public function execute(): void
    {
        if ($this->eventStore !== null) {
            try {
                $this->eventStore->pruneExpired();
            } catch (\Throwable $e) {
                $this->orderGateway->logFailure('Paymos could not prune expired webhook dedup rows.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $config = $this->configProvider->get();
        if ($config->webhookSecrets() === []) {
            return;
        }

        $reconciler = new Reconciler(
            $config,
            $this->snapshots,
            // Settings goes to the mapper, which resolves the paid status per the
            // order's own store; the reconciler itself no longer reads config.
            new OrderMapper($this->orderGateway, $this->settings),
            $this->clientFactory->asCallable()
        );

        $reconciler->run();
    }
}
