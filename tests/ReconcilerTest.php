<?php

declare(strict_types=1);

use Paymos\Payment\Service\Config;
use Paymos\Payment\Service\OrderMapper;
use Paymos\Payment\Service\Reconciler;
use Paymos\Payment\Tests\FakeOrderGateway;
use Paymos\Payment\Tests\InMemorySnapshotRepository;
use Paymos\Webhook\WebhookEvent;

/**
 * D5 guard: a reconcile answer that is MISSING a field the snapshot expects
 * must not count as a match. Before the fix, matches() treated an empty actual
 * value as equality, so a changed API response shape would rubber-stamp every
 * snapshot and apply statuses to the wrong orders.
 */
function paymos_m2_reconciler(array $opts = array())
{
    $gateway = isset($opts['gateway']) ? $opts['gateway'] : new FakeOrderGateway();
    $snapshots = isset($opts['snapshots']) ? $opts['snapshots'] : new InMemorySnapshotRepository(array(paymos_m2_snapshot()));
    $invoiceJson = isset($opts['invoice']) ? $opts['invoice'] : array();
    $settings = isset($opts['settings'])
        ? $opts['settings']
        : paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing'));

    return new Reconciler(
        Config::fromArray(paymos_m2_generated_config()),
        $snapshots,
        new OrderMapper($gateway, $settings),
        isset($opts['clientFactory'])
            ? $opts['clientFactory']
            : static function () use ($invoiceJson) {
                return paymos_m2_reverse_client($invoiceJson);
            }
    );
}

function test_magento_reconciler_ignores_answer_missing_order_reference()
{
    $gateway = new FakeOrderGateway();
    // A live invoice whose payload carries NO order block at all — everything
    // the snapshot guard compares against is missing.
    $invoice = array(
        'invoice_id' => paymos_m2_snapshot()['paymos_invoice_id'],
        'project_id' => paymos_m2_snapshot()['project_id'],
        'status' => 'paid',
        'is_test' => true,
    );

    $reconciler = paymos_m2_reconciler(array('gateway' => $gateway, 'invoice' => $invoice));
    $applied = $reconciler->run();

    assertSameValue(0, $applied, 'An answer missing the order reference must not be applied.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'No order may be invoiced from a mismatched answer.');
}

function test_magento_reconciler_applies_paid_answer_that_matches()
{
    $gateway = new FakeOrderGateway();
    $row = paymos_m2_snapshot();
    $invoice = array(
        'invoice_id' => $row['paymos_invoice_id'],
        'project_id' => $row['project_id'],
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => $row['external_order_id'], 'amount' => $row['amount'], 'currency' => $row['currency']),
    );

    $reconciler = paymos_m2_reconciler(array('gateway' => $gateway, 'invoice' => $invoice));
    $applied = $reconciler->run();

    assertSameValue(1, $applied, 'A matching paid answer must be applied.');
    assertSameValue(1, count($gateway->opsOfType('invoice')), 'The order must be invoiced.');
}

function test_magento_reconciler_does_not_complete_without_api_amount()
{
    $gateway = new FakeOrderGateway();
    $row = paymos_m2_snapshot();
    $invoice = array('invoice_id' => $row['paymos_invoice_id'], 'project_id' => $row['project_id'],
        'status' => 'paid', 'is_test' => true,
        'order' => array('external_id' => $row['external_order_id'], 'currency' => $row['currency']));
    $reconciler = paymos_m2_reconciler(array('gateway' => $gateway, 'invoice' => $invoice));
    assertSameValue(0, $reconciler->run(), 'Missing API amount is not sufficient payment evidence.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'Missing amount never invoices the order.');
}

function test_magento_reconciler_recovers_review_after_amount_correction()
{
    $gateway = new FakeOrderGateway();
    $gateway->setAmount('250');
    $snapshots = new InMemorySnapshotRepository(array(paymos_m2_snapshot()));
    $reconciler = paymos_m2_reconciler(array('gateway' => $gateway, 'snapshots' => $snapshots));
    assertSameValue(0, $reconciler->run(), 'Mismatched payment is not applied.');
    assertSameValue('payment_review', $snapshots->findByOrderId(42)['status'], 'Review stays eligible.');
    $gateway->setAmount('100');
    assertSameValue(1, $reconciler->run(), 'Correction is picked up by reconciliation.');
    assertSameValue(0, $reconciler->run(), 'Completed payment is no longer processed.');
    assertSameValue(1, count($gateway->opsOfType('invoice')), 'Exactly one native payment.');
}

function test_magento_reconciler_blocks_cross_environment_rows_per_store()
{
    // 1. Sandbox snapshot on Store 7 configured as live -> blocked before API lookup, never invoiced.
    $gatewayLive = new FakeOrderGateway();
    $gatewayLive->setStoreId(7);
    $snapshotsLive = new InMemorySnapshotRepository(array(paymos_m2_snapshot()));
    $apiCalled = false;
    $reconcilerLive = paymos_m2_reconciler(array(
        'gateway' => $gatewayLive,
        'snapshots' => $snapshotsLive,
        'settings' => paymos_m2_settings(array(
            'payment/paymos/mode' => 'sandbox',
            'payment/paymos/mode|7' => 'live',
            'payment/paymos/paid_order_status' => 'processing',
        )),
        'clientFactory' => static function () use (&$apiCalled) {
            $apiCalled = true;
            return paymos_m2_reverse_client();
        },
    ));

    assertSameValue(0, $reconcilerLive->run(), 'Reconciler must apply 0 sandbox rows on a live store.');
    assertFalseValue($apiCalled, 'Reconciler must skip cross-env rows before API calls.');
    assertSameValue(0, count($gatewayLive->opsOfType('invoice')), 'Sandbox row on a live store must never be invoiced.');
    assertSameValue('awaiting_payment', $snapshotsLive->findByOrderId(42)['status'], 'Skipped sandbox snapshot must stay non-paid.');
    assertSameValue('warning', $gatewayLive->logs[0]['level'], 'Reconciler mismatch must log at warning level.');
    assertSameValue('environment_mismatch', $gatewayLive->logs[0]['context']['reason'], 'Log context must report environment_mismatch.');

    // 2. Live snapshot on Store 8 temporarily switched to sandbox -> blocked, never invoiced.
    $gatewaySbx = new FakeOrderGateway();
    $gatewaySbx->setStoreId(8);
    $snapshotsSbx = new InMemorySnapshotRepository(array(paymos_m2_snapshot(array(
        'paymos_invoice_id' => 'inv_live_8',
        'environment' => 'live',
        'project_id' => 'prj_live',
    ))));
    $reconcilerSbx = paymos_m2_reconciler(array(
        'gateway' => $gatewaySbx,
        'snapshots' => $snapshotsSbx,
        'settings' => paymos_m2_settings(array(
            'payment/paymos/mode' => 'live',
            'payment/paymos/mode|8' => 'sandbox',
            'payment/paymos/paid_order_status' => 'processing',
        )),
        'clientFactory' => static function () {
            throw new RuntimeException('Live row must be skipped while store 8 is in sandbox.');
        },
    ));

    assertSameValue(0, $reconcilerSbx->run(), 'Reconciler must apply 0 live rows on a sandbox store.');
    assertSameValue(0, count($gatewaySbx->opsOfType('invoice')), 'Live row on a sandbox store must never auto-invoice.');
    assertSameValue('awaiting_payment', $snapshotsSbx->findByOrderId(42)['status'], 'Live snapshot stays open.');
    assertSameValue('environment_mismatch', $gatewaySbx->logs[0]['context']['reason'], 'Live-in-sandbox reconcile must log environment_mismatch.');
}
