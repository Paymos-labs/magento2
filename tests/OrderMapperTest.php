<?php

declare(strict_types=1);

use Paymos\Payment\Service\OrderMapper;
use Paymos\Payment\Tests\FakeOrderGateway;
use Paymos\Webhook\WebhookEvent;

function test_magento_mapper_invoices_order_on_paid()
{
    $gateway = new FakeOrderGateway();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $paid = $mapper->apply($event, paymos_m2_snapshot(), true);

    assertTrueValue($paid, 'invoice.paid must report a completed payment.');
    $invoiced = $gateway->opsOfType('invoice');
    assertSameValue(1, count($invoiced), 'The order must be invoiced exactly once.');
    assertSameValue('processing', $invoiced[0]['paid_status'], 'The configured paid status must be applied.');
    assertSameValue('inv_123', $invoiced[0]['transaction_id'], 'The invoice id is the transaction id when transfers are absent.');
}

function test_magento_mapper_uses_confirmed_transfer_hash_as_transaction_id()
{
    $gateway = new FakeOrderGateway();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid', array(
        'data' => array(
            'payment' => array(
                'transfers' => array(
                    array('tx_hash' => '0xolder', 'status' => 'confirmed'),
                    array('tx_hash' => '0xlatest', 'status' => 'confirmed'),
                ),
            ),
        ),
    )));
    $mapper->apply($event, paymos_m2_snapshot(), true);

    $invoiced = $gateway->opsOfType('invoice');
    assertSameValue('0xlatest', $invoiced[0]['transaction_id'], 'The last confirmed transfer hash must be the transaction id.');
}

function test_magento_mapper_invoices_order_on_paid_over()
{
    $gateway = new FakeOrderGateway();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_over', 'invoice.paid_over', 'paid_over'));
    $paid = $mapper->apply($event, paymos_m2_snapshot(), true);

    assertTrueValue($paid, 'invoice.paid_over must also complete the order.');
    assertSameValue(1, count($gateway->opsOfType('invoice')), 'paid_over must invoice the order.');
}

function test_magento_mapper_holds_order_on_amount_mismatch()
{
    $gateway = new FakeOrderGateway();
    $gateway->setAmount('250.00'); // order total changed after invoice creation
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));

    // An amount mismatch must NOT throw (that would 400 and the server would retry
    // forever, re-adding the comment each time). It holds for manual review and
    // returns false so the webhook is acknowledged.
    $paid = $mapper->apply($event, paymos_m2_snapshot(), true);

    assertFalseValue($paid, 'An amount mismatch must not mark the order paid.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'A mismatched order must NOT be invoiced.');
    assertSameValue(1, count($gateway->opsOfType('comment')), 'A mismatch must leave a manual-review comment.');
}

function test_magento_mapper_confirming_sets_status_without_invoicing()
{
    $gateway = new FakeOrderGateway();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_conf', 'invoice.confirming', 'confirming'));
    $paid = $mapper->apply($event, paymos_m2_snapshot(), true);

    assertFalseValue($paid, 'confirming must not complete the order.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'confirming must not invoice.');
    assertSameValue(1, count($gateway->opsOfType('status')), 'confirming must set the order status.');
}

function test_magento_mapper_expired_cancels_unpaid_order()
{
    $gateway = new FakeOrderGateway();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_exp', 'invoice.expired', 'expired'));
    $mapper->apply($event, paymos_m2_snapshot(), true);

    assertSameValue(1, count($gateway->opsOfType('cancel')), 'expired must cancel an unpaid order.');
}

function test_magento_mapper_underpaid_fails_order()
{
    $gateway = new FakeOrderGateway();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_under', 'invoice.underpaid', 'underpaid'));
    $mapper->apply($event, paymos_m2_snapshot(), true);

    assertSameValue(1, count($gateway->opsOfType('cancel')), 'underpaid must cancel the order.');
}

function test_magento_mapper_roll_back_guard_ignores_late_cancel_after_paid()
{
    $gateway = new FakeOrderGateway();
    $gateway->setPaid(true); // order already paid
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_late', 'invoice.cancelled', 'cancelled'));
    $paid = $mapper->apply($event, paymos_m2_snapshot(), true);

    assertFalseValue($paid, 'A late cancel must not report a completion.');
    assertSameValue(0, count($gateway->opsOfType('cancel')), 'A late cancel must NOT downgrade an already-paid order.');
    assertSameValue(1, count($gateway->logs), 'The roll-back guard must log that it ignored the stale status.');
}

function test_magento_mapper_ignore_does_nothing()
{
    $gateway = new FakeOrderGateway();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    // An unknown event type maps to ACTION_IGNORE.
    $event = new WebhookEvent(paymos_m2_invoice_event('evt_x', 'invoice.unknown', ''));
    $paid = $mapper->apply($event, paymos_m2_snapshot(), true);

    assertFalseValue($paid, 'An ignored event must not complete the order.');
    assertSameValue(0, count($gateway->calls), 'An ignored event must not mutate the order.');
}

function test_magento_mapper_missing_order_throws()
{
    $gateway = new FakeOrderGateway();
    $gateway->clearOrder();
    $mapper = new OrderMapper($gateway, paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing')));

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));

    $threw = false;
    try {
        $mapper->apply($event, paymos_m2_snapshot(), true);
    } catch (\RuntimeException $e) {
        $threw = true;
    }

    assertTrueValue($threw, 'A missing order must throw so the server retries.');
}

function test_magento_mapper_paid_status_is_store_scoped()
{
    $gateway = new FakeOrderGateway();
    $gateway->setStoreId(7);
    $settings = paymos_m2_settings(array(
        'payment/paymos/paid_order_status' => 'processing',        // default scope
        'payment/paymos/paid_order_status|7' => 'complete_store7', // store 7 override
    ));
    $mapper = new OrderMapper($gateway, $settings);

    $event = new WebhookEvent(paymos_m2_invoice_event('evt_paid7', 'invoice.paid', 'paid'));
    $mapper->apply($event, paymos_m2_snapshot(), true);

    $invoiced = $gateway->opsOfType('invoice');
    assertSameValue('complete_store7', $invoiced[0]['paid_status'], 'The paid status must come from the order\'s own store scope, not the default scope.');
}

function test_magento_mapper_active_mode_and_environment_guard_protect_direct_apply()
{
    $gateway = new FakeOrderGateway();
    $gateway->setStoreId(7);
    $settings = paymos_m2_settings(array(
        'payment/paymos/mode' => 'sandbox',
        'payment/paymos/mode|7' => 'live',
        'payment/paymos/paid_order_status' => 'processing',
    ));
    $mapper = new OrderMapper($gateway, $settings);

    // 1. activeMode() resolves per store via already-injected Settings.
    assertSameValue('sandbox', $mapper->activeMode(1), 'Default store resolves sandbox mode.');
    assertSameValue('live', $mapper->activeMode(7), 'Store 7 resolves per-store live mode.');

    // 2. Sandbox paid event on live Store 7 is blocked with idempotent review comment and 0 invoiceOrder calls.
    $paidEvent = new WebhookEvent(paymos_m2_invoice_event('evt_map_sbx_live', 'invoice.paid', 'paid'));
    assertFalseValue($mapper->apply($paidEvent, paymos_m2_snapshot(), true), 'Sandbox paid on live store must return false.');
    assertFalseValue($mapper->apply($paidEvent, paymos_m2_snapshot(), true), 'Repeated sandbox paid must remain blocked.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'OrderMapper must never invoice on environment mismatch.');
    assertSameValue(1, count($gateway->opsOfType('comment')), 'Environment mismatch review comment must be deduplicated.');
    assertContainsValue('sandbox', $gateway->opsOfType('comment')[0]['comment'], 'Comment must name attempt environment.');
    assertContainsValue('live', $gateway->opsOfType('comment')[0]['comment'], 'Comment must name active environment.');

    // 3. Sandbox cancel event on live Store 7 must NOT cancel the order.
    $cancelEvent = new WebhookEvent(paymos_m2_invoice_event('evt_map_cancel', 'invoice.cancelled', 'cancelled'));
    assertFalseValue($mapper->apply($cancelEvent, paymos_m2_snapshot(), true), 'Cross-env cancel returns false.');
    assertSameValue(0, count($gateway->opsOfType('cancel')), 'Cross-env cancel must never cancel the order.');

    // 4. Live paid event on sandbox Store 1 is held without invoicing.
    $gatewaySbx = new FakeOrderGateway();
    $gatewaySbx->setStoreId(1);
    $mapperSbx = new OrderMapper($gatewaySbx, $settings);
    $liveSnapshot = paymos_m2_snapshot(array(
        'paymos_invoice_id' => 'inv_live_1',
        'environment' => 'live',
        'project_id' => 'prj_live',
    ));
    $liveEvent = new WebhookEvent(paymos_m2_invoice_event('evt_map_live_sbx', 'invoice.paid', 'paid', array(
        'data' => array('invoice_id' => 'inv_live_1', 'project_id' => 'prj_live', 'is_test' => false),
    )));
    assertFalseValue($mapperSbx->apply($liveEvent, $liveSnapshot, true), 'Live paid on sandbox store must return false.');
    assertSameValue(0, count($gatewaySbx->opsOfType('invoice')), 'Live paid on sandbox store must never auto-invoice.');
    assertSameValue(1, count($gatewaySbx->opsOfType('comment')), 'Live-in-sandbox must record review comment.');

    // 5. Strict boolean is_test guard rejects omitted/null/string/int is_test even on direct OrderMapper::apply().
    foreach (array('missing' => '__MISSING__', 'null' => null, 'string_true' => 'true', 'int_one' => 1) as $label => $badIsTest) {
        $raw = paymos_m2_invoice_event('evt_map_bad_' . $label, 'invoice.paid', 'paid');
        if ($badIsTest === '__MISSING__') {
            unset($raw['data']['is_test']);
        } else {
            $raw['data']['is_test'] = $badIsTest;
        }
        $threw = false;
        try {
            $mapperSbx->apply(new WebhookEvent($raw), paymos_m2_snapshot(), true);
        } catch (\UnexpectedValueException $e) {
            $threw = true;
        }
        assertTrueValue($threw, $label . ': OrderMapper::apply() must reject non-boolean/missing is_test.');
    }
}
