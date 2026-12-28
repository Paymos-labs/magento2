<?php

declare(strict_types=1);

use Paymos\Payment\Service\Config;
use Paymos\Payment\Service\OrderMapper;
use Paymos\Payment\Service\WebhookProcessor;
use Paymos\Payment\Tests\FakeOrderGateway;
use Paymos\Payment\Tests\InMemorySnapshotRepository;
use Paymos\Payment\Tests\RecordingEventStore;
use Paymos\Webhook\InMemoryEventStore;

/**
 * @param array<string, mixed> $opts
 */
function paymos_m2_processor(array $opts = array())
{
    $config = Config::fromArray(paymos_m2_generated_config());
    $snapshots = isset($opts['snapshots']) ? $opts['snapshots'] : new InMemorySnapshotRepository(array(paymos_m2_snapshot()));
    $eventStore = isset($opts['eventStore']) ? $opts['eventStore'] : new InMemoryEventStore(static function () {
        return 1709000000;
    });
    $gateway = isset($opts['gateway']) ? $opts['gateway'] : new FakeOrderGateway();
    $invoiceJson = isset($opts['invoice']) ? $opts['invoice'] : array();
    $settings = isset($opts['settings'])
        ? $opts['settings']
        : paymos_m2_settings(array('payment/paymos/paid_order_status' => 'processing'));

    $processor = new WebhookProcessor(
        $config,
        $snapshots,
        $eventStore,
        new OrderMapper($gateway, $settings),
        isset($opts['clientFactory'])
            ? $opts['clientFactory']
            : static function () use ($invoiceJson) {
                return paymos_m2_reverse_client($invoiceJson);
            }
    );

    return array('processor' => $processor, 'gateway' => $gateway, 'eventStore' => $eventStore, 'snapshots' => $snapshots);
}

function test_magento_webhook_completes_paid_order()
{
    $gateway = new FakeOrderGateway();
    $ctx = paymos_m2_processor(array('gateway' => $gateway));

    $body = json_encode(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(200, $result->httpCode(), 'A valid paid webhook must return 200.');
    assertSameValue(1, count($gateway->opsOfType('invoice')), 'The matching order must be invoiced once.');
    assertSameValue('processing', $gateway->opsOfType('invoice')[0]['paid_status'], 'The configured paid status must be used.');
}

function test_magento_webhook_is_idempotent_for_duplicates()
{
    $gateway = new FakeOrderGateway();
    $eventStore = new InMemoryEventStore(static function () {
        return 1709000000;
    });
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'eventStore' => $eventStore));

    $body = json_encode(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);

    $first = $ctx['processor']->handle($body, $signature, true, 1709000000);
    // A second reverse-verify client is needed for a non-duplicate, but the
    // duplicate short-circuits before any API call, so the single-response mock
    // is fine.
    $second = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(200, $first->httpCode(), 'First webhook must be accepted.');
    assertSameValue(200, $second->httpCode(), 'Duplicate webhook must be acked with 200.');
    assertTrueValue($second->isDuplicate(), 'The second delivery must be flagged a duplicate.');
    assertSameValue(1, count($gateway->opsOfType('invoice')), 'A duplicate must not invoice the order twice.');
}

function test_magento_webhook_rejects_bad_signature()
{
    $ctx = paymos_m2_processor();

    $body = json_encode(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = paymos_m2_signed_header('whsec_WRONG', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(401, $result->httpCode(), 'A bad signature must return 401.');
}

function test_magento_webhook_rejects_timestamp_skew()
{
    $ctx = paymos_m2_processor();

    $body = json_encode(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    // Sign for a timestamp far outside the 300s tolerance of "now".
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000 + 4000);

    assertSameValue(401, $result->httpCode(), 'A stale timestamp must return 401.');
}

function test_magento_webhook_holds_for_manual_review_on_amount_mismatch()
{
    // Reverse-verify PASSES (invoice matches snapshot), but the live order total
    // Changed totals remain recoverable after the merchant corrects them.
    $gateway = new FakeOrderGateway();
    $gateway->setAmount('250.00');
    $eventStore = new RecordingEventStore();
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'eventStore' => $eventStore));

    $body = json_encode(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(500, $result->httpCode(), 'Unapplied payment must remain retryable.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'A mismatched order must not be invoiced.');
    assertSameValue(1, count($gateway->opsOfType('comment')), 'A mismatch must leave a manual-review comment.');
    assertFalseValue($eventStore->committed, 'Unapplied payment is not committed.');
    assertTrueValue($eventStore->released, 'Review releases the reservation.');
    assertSameValue('payment_review', $ctx['snapshots']->findByOrderId(42)['status'], 'Review remains eligible.');
    $ctx['processor']->handle($body, $signature, true, 1709000000);
    assertSameValue(1, count($gateway->opsOfType('comment')), 'Repeated review does not flood history.');
    $stale = json_encode(paymos_m2_invoice_event('evt_stale_review', 'invoice.confirming', 'confirming'));
    $ctx['processor']->handle($stale, paymos_m2_signed_header('whsec_test_secret', $stale, 1709000000), true, 1709000000);
    assertSameValue('payment_review', $ctx['snapshots']->findByOrderId(42)['status'], 'Stale status cannot erase review.');
    $gateway->setAmount('100.00');
    assertSameValue(200, $ctx['processor']->handle($body, $signature, true, 1709000000)->httpCode(), 'Same event recovers after correction.');
    assertSameValue('paid', $ctx['snapshots']->findByOrderId(42)['status'], 'Paid follows native completion.');
    assertSameValue(1, count($gateway->opsOfType('invoice')), 'Recovery invoices exactly once.');
}

function test_magento_webhook_does_not_roll_back_paid_order_on_late_cancel()
{
    $gateway = new FakeOrderGateway();
    $gateway->setPaid(true); // order already paid
    $cancelledInvoice = array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'cancelled',
        'is_test' => true,
        'order' => array('external_id' => '100000042-0', 'amount' => '100', 'currency' => 'USD'),
    );
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'invoice' => $cancelledInvoice));

    $body = json_encode(paymos_m2_invoice_event('evt_late', 'invoice.cancelled', 'cancelled'));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(200, $result->httpCode(), 'A late cancel after paid must still ack with 200.');
    assertSameValue(0, count($gateway->opsOfType('cancel')), 'A late cancel must NOT downgrade an already-paid order.');
}

function test_magento_webhook_ignores_non_invoice_event()
{
    $gateway = new FakeOrderGateway();
    $ctx = paymos_m2_processor(array('gateway' => $gateway));

    $body = json_encode(array(
        'event_id' => 'evt_wd',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => array('status' => 'completed'),
    ));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(200, $result->httpCode(), 'A non-invoice event must be acked with 200.');
    assertSameValue(0, count($gateway->calls), 'A non-invoice event must not touch any order.');
}

function test_magento_webhook_returns_400_when_snapshot_missing()
{
    $gateway = new FakeOrderGateway();
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'snapshots' => new InMemorySnapshotRepository()));

    $body = json_encode(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(400, $result->httpCode(), 'A missing snapshot must return 400 so the server retries.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'No order must be invoiced without a snapshot.');
}

function test_magento_webhook_reverse_verify_mismatch_returns_400()
{
    // Reverse-verify FAILS: the live invoice reports a different external order.
    $gateway = new FakeOrderGateway();
    $badInvoice = array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'SOMEONE_ELSE-0', 'amount' => '100', 'currency' => 'USD'),
    );
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'invoice' => $badInvoice));

    $body = json_encode(paymos_m2_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(400, $result->httpCode(), 'A reverse-verify mismatch must return 400.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'A spoofed/mismatched invoice must not complete the order.');
}

function test_magento_webhook_failure_logs_unconditional_warning()
{
    // Debug logging is OFF: the old code called log() for failures and left no
    // trace in production. logFailure must record a warning anyway.
    $gateway = new FakeOrderGateway();
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'snapshots' => new InMemorySnapshotRepository(array())));

    $body = json_encode(paymos_m2_invoice_event('evt_none', 'invoice.paid', 'paid'));
    $signature = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $signature, true, 1709000000);

    assertSameValue(400, $result->httpCode(), 'A missing snapshot must fail the webhook.');
    $warnings = array_values(array_filter($gateway->logs, static function ($entry) {
        return $entry['level'] === 'warning';
    }));
    assertSameValue(1, count($warnings), 'The failure must be logged at warning level despite debug being off.');
    assertTrueValue(strpos($warnings[0]['message'], 'webhook processing failed') !== false, 'The failure message must name the webhook failure.');
}

function test_magento_webhook_ignores_a_stale_event_after_a_final_status()
{
    // BUG-135: the invoice already ended expired and the order is canceled. A
    // delayed confirming must neither comment on the order nor overwrite the
    // recorded final status (which would put the row back in the reconciler).
    $gateway = new FakeOrderGateway();
    $snapshots = new InMemorySnapshotRepository(array(paymos_m2_snapshot(array('status' => 'expired'))));
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'snapshots' => $snapshots));

    $body = json_encode(paymos_m2_invoice_event('evt_stale', 'invoice.confirming', 'confirming'));
    $result = $ctx['processor']->handle($body, paymos_m2_signed_header('whsec_test_secret', $body, 1709000000), true, 1709000000);

    assertSameValue(200, $result->httpCode(), 'a stale event is acknowledged, not retried.');
    assertSameValue(0, count($gateway->opsOfType('status')), 'a stale event after a final status must not touch the order.');
    assertSameValue('expired', $snapshots->findByExternalOrderId('100000042-0')['status'], 'the final status must stay recorded.');
}

function test_magento_webhook_answers_409_while_the_event_is_still_being_processed()
{
    // BUG-103: another delivery of this event holds the lock and has not
    // finished. A 200 "duplicate" would mark it delivered — lost if that
    // delivery then fails. Answer 409 and leave the lock alone.
    $connection = new Paymos\Payment\Tests\FakeDbConnection();
    $events = new Paymos\Payment\Service\EventStore(new Magento\Framework\App\ResourceConnection($connection));
    assertTrueValue($events->remember('evt_inflight', 604800), 'the first delivery holds the lock.');
    $gateway = new FakeOrderGateway();
    $ctx = paymos_m2_processor(array('gateway' => $gateway, 'eventStore' => new Paymos\Payment\Service\EventStore(new Magento\Framework\App\ResourceConnection($connection))));

    $body = json_encode(paymos_m2_invoice_event('evt_inflight', 'invoice.paid', 'paid'));
    $result = $ctx['processor']->handle($body, paymos_m2_signed_header('whsec_test_secret', $body, 1709000000), true, 1709000000);

    assertSameValue(409, $result->httpCode(), 'an event still in flight must be answered non-2xx so the server retries.');
    assertTrueValue(isset($connection->rows['evt_inflight']), 'the retry must not release the lock the first delivery still holds.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'nothing may be applied while the event is in flight.');
}

function test_magento_webhook_blocks_sandbox_in_live_per_store_without_retry_storm()
{
    $gateway = new FakeOrderGateway();
    $gateway->setStoreId(7);
    $eventStore = new RecordingEventStore();
    $snapshots = new InMemorySnapshotRepository(array(paymos_m2_snapshot()));
    // Default scope is sandbox, but Store 7 (owner of order #42) is live.
    $settings = paymos_m2_settings(array(
        'payment/paymos/mode' => 'sandbox',
        'payment/paymos/mode|7' => 'live',
        'payment/paymos/paid_order_status' => 'processing',
    ));
    $ctx = paymos_m2_processor(array(
        'gateway' => $gateway,
        'eventStore' => $eventStore,
        'snapshots' => $snapshots,
        'settings' => $settings,
        'clientFactory' => static function () {
            throw new RuntimeException('Cross-env mismatch must block before reverse verification.');
        },
    ));

    $body = json_encode(paymos_m2_invoice_event('evt_sbx_in_live_store7', 'invoice.paid', 'paid'));
    $sig = paymos_m2_signed_header('whsec_test_secret', $body, 1709000000);
    $result = $ctx['processor']->handle($body, $sig, true, 1709000000);

    assertSameValue(200, $result->httpCode(), 'Sandbox paid on a live store must return non-5xx 200 (never 500 retry storm).');
    assertContainsValue('environment_mismatch', $result->message(), 'Response must report environment_mismatch.');
    assertTrueValue($eventStore->committed, 'Mismatch event must commit dedup.');
    assertFalseValue($eventStore->released, 'Mismatch event must not release for infinite retry.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'Sandbox paid on a live store must NEVER call invoiceOrder.');
    assertSameValue('payment_review', $snapshots->findByOrderId(42)['status'], 'Snapshot must move to payment_review, never paid.');
    $comments = $gateway->opsOfType('comment');
    assertSameValue(1, count($comments), 'Mismatch must leave one manual-review comment.');
    assertContainsValue('sandbox', $comments[0]['comment'], 'Review comment must name attempt environment.');
    assertContainsValue('live', $comments[0]['comment'], 'Review comment must name active environment.');

    // A second distinct settlement event must not duplicate the review comment or invoice the order.
    $bodyOver = json_encode(paymos_m2_invoice_event('evt_sbx_over_store7', 'invoice.paid_over', 'paid_over'));
    $resOver = $ctx['processor']->handle($bodyOver, paymos_m2_signed_header('whsec_test_secret', $bodyOver, 1709000000), true, 1709000000);
    assertSameValue(200, $resOver->httpCode(), 'Second mismatch event must also return 200.');
    assertSameValue(1, count($gateway->opsOfType('comment')), 'Review comment must remain idempotent.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'Order must remain uninvoiced.');

    // Non-settlement sandbox event on a live store is ignored cleanly without calling setStatus or cancel.
    $bodyConf = json_encode(paymos_m2_invoice_event('evt_sbx_conf_store7', 'invoice.confirming', 'confirming'));
    $resConf = $ctx['processor']->handle($bodyConf, paymos_m2_signed_header('whsec_test_secret', $bodyConf, 1709000000), true, 1709000000);
    assertSameValue(200, $resConf->httpCode(), 'Non-settlement mismatch must return 200.');
    assertSameValue(0, count($gateway->opsOfType('status')), 'Non-settlement mismatch must not mutate order status.');
}

function test_magento_webhook_holds_live_in_sandbox_per_store()
{
    $gateway = new FakeOrderGateway();
    $gateway->setStoreId(7);
    $eventStore = new RecordingEventStore();
    $snapshots = new InMemorySnapshotRepository(array(paymos_m2_snapshot(array(
        'paymos_invoice_id' => 'inv_live_7',
        'environment' => 'live',
        'project_id' => 'prj_live',
    ))));
    // Default scope is live, but Store 7 was temporarily switched to sandbox.
    $settings = paymos_m2_settings(array(
        'payment/paymos/mode' => 'live',
        'payment/paymos/mode|7' => 'sandbox',
        'payment/paymos/paid_order_status' => 'processing',
    ));
    $ctx = paymos_m2_processor(array(
        'gateway' => $gateway,
        'eventStore' => $eventStore,
        'snapshots' => $snapshots,
        'settings' => $settings,
    ));

    $body = json_encode(paymos_m2_invoice_event('evt_live_in_sbx_store7', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_live_7',
            'project_id' => 'prj_live',
            'is_test' => false,
        ),
    )));
    $result = $ctx['processor']->handle($body, paymos_m2_signed_header('whsec_live_secret', $body, 1709000000), true, 1709000000);

    assertSameValue(200, $result->httpCode(), 'Live payment during sandbox mode must return non-5xx 200.');
    assertContainsValue('environment_mismatch', $result->message(), 'Response must report environment_mismatch.');
    assertTrueValue($eventStore->committed, 'Held event must commit dedup.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'Live payment during sandbox mode must not auto-invoice.');
    assertSameValue(0, count($gateway->opsOfType('cancel')), 'Live payment during sandbox mode must not cancel order.');
    $comments = $gateway->opsOfType('comment');
    assertSameValue(1, count($comments), 'Live-in-sandbox must record a manual-review comment.');
    assertContainsValue('inv_live_7', $comments[0]['comment'], 'Review comment must name live Paymos invoice.');
}

function test_magento_webhook_rejects_non_boolean_is_test_values()
{
    foreach (array('null' => null, 'string_true' => 'true', 'string_false' => 'false', 'int_one' => 1, 'int_zero' => 0) as $label => $badValue) {
        $gateway = new FakeOrderGateway();
        $ctx = paymos_m2_processor(array('gateway' => $gateway));
        $event = paymos_m2_invoice_event('evt_bad_bool_' . $label, 'invoice.paid', 'paid');
        $event['data']['is_test'] = $badValue;
        $body = json_encode($event);

        $res = $ctx['processor']->handle($body, paymos_m2_signed_header('whsec_test_secret', $body, 1709000000), true, 1709000000);
        assertSameValue(400, $res->httpCode(), $label . ': non-boolean is_test must be rejected with 400.');
        assertSameValue(0, count($gateway->opsOfType('invoice')), $label . ': non-boolean is_test must never invoice.');
    }
}
