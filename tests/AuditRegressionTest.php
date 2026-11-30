<?php

declare(strict_types=1);

use Magento\Backend\App\Action\Context as BackendActionContext;
use Magento\Backend\Block\Template\Context as BlockContext;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Escaper;
use Magento\Framework\Url\Url;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Payment\Gateway\Validator\ResultInterfaceFactory;
use Magento\Sales\Model\Order;
use Paymos\Payment\Block\Adminhtml\Refund\Panel as RefundPanelBlock;
use Paymos\Payment\Block\Adminhtml\System\Config\ConnectionStatus;
use Paymos\Payment\Controller\Adminhtml\Connect\Poll as ConnectPollController;
use Paymos\Payment\Controller\Adminhtml\Connect\Start as ConnectStartController;
use Paymos\Payment\Controller\Adminhtml\Refund\Panel as RefundPanelController;
use Paymos\Payment\Controller\Payment\Callback;
use Paymos\Payment\Controller\Payment\Redirect;
use Paymos\Payment\Gateway\Config\Config as PaymosGatewayConfig;
use Paymos\Payment\Gateway\Validator\AvailabilityValidator;
use Paymos\Payment\Model\Adminhtml\Source\PendingPaymentStatus;
use Paymos\Payment\Model\Ui\ConfigProvider;
use Paymos\Payment\Plugin\RefundEntry;
use Paymos\Payment\Plugin\RefundGuard;
use Paymos\Payment\Service\Config;
use Paymos\Payment\Service\CredentialStore;
use Paymos\Payment\Service\EventStore;
use Paymos\Payment\Service\GeneratedConfigProvider;
use Paymos\Payment\Service\InvoiceSnapshotRepository;
use Paymos\Payment\Service\OrderMapper;
use Paymos\Payment\Service\PaymosClientFactory;
use Paymos\Payment\Service\Reconciler;
use Paymos\Payment\Service\RefundAdapter;
use Paymos\Payment\Service\RefundIntentStore;
use Paymos\Payment\Service\RefundNativeGateway;
use Paymos\Payment\Service\Settings;
use Paymos\Payment\Tests\FakeClient;
use Paymos\Payment\Tests\FakeCredentialStore;
use Paymos\Payment\Tests\FakeDbConnection;
use Paymos\Payment\Tests\FakeInvoices;
use Paymos\Payment\Tests\FakeOrderGateway;
use Paymos\Payment\Tests\FakeScopeConfig;
use Paymos\Payment\Tests\InMemorySnapshotRepository;
use Paymos\Payment\Tests\RefundClients;
use Paymos\Payment\Tests\RefundCredentials;
use Paymos\Payment\Tests\RefundDb;
use Paymos\Payment\Tests\RefundFinancialService;
use Paymos\Payment\Tests\RefundMemoFactory;
use Paymos\Payment\Tests\RefundModel;
use Paymos\Payment\Tests\RefundModelFactory;
use Paymos\Payment\Tests\RefundResource;

// ── Bug #1: STATE_PAYMENT_REVIEW cancellation (Gateway + Redirect) ──────────

function test_magento_audit_bug01_gateway_cancels_payment_review_order()
{
    $order = new PaymosF01Order();
    $order->state = Order::STATE_PAYMENT_REVIEW;
    $order->status = 'payment_review';
    assertFalseValue($order->canCancel(), 'Precondition: Magento Order::canCancel() is false in STATE_PAYMENT_REVIEW.');

    [$gateway] = paymos_f01_native_gateway($order);
    $gateway->cancelOrder(42, 'Paymos invoice expired.');

    assertSameValue(Order::STATE_CANCELED, $order->state, 'Gateway must lift payment_review and cancel the order.');
    assertSameValue('canceled', $order->status, 'Canceled status must be applied.');
    assertSameValue(1, $order->canceledCount, 'Order::cancel() must run once.');
    assertFalseValue($order->payment->pending, 'Pending transaction flag must be cleared.');
    assertSameValue([false], $order->notifiedFlags, 'Cancel comment must not falsely mark customer notified.');
}

function test_magento_audit_bug01_redirect_cancels_payment_review_order_before_restoring_quote()
{
    $order = new RedirectTestOrder();
    assertSameValue(Order::STATE_PAYMENT_REVIEW, $order->state, 'Precondition: AuthorizeCommand parks order in payment_review.');
    assertFalseValue($order->canCancel(), 'Precondition: canCancel() is false while in payment_review.');

    $session = new RedirectTestSession($order);
    $messages = new RedirectTestMessages();
    $savedOrders = [];
    $orderRepo = new class($savedOrders) implements \Magento\Sales\Api\OrderRepositoryInterface {
        public $saved;
        public function __construct(&$saved) { $this->saved = &$saved; }
        public function save($order) { $this->saved[] = $order; $order->timeline[] = 'repoSave'; return $order; }
    };

    $controller = new Redirect(
        new \Magento\Framework\Controller\ResultFactory(),
        $session,
        new RedirectTestConfigProvider(),
        new RedirectTestSnapshots(new InMemorySnapshotRepository()),
        new RedirectTestClientFactory(static function () {
            throw new \RuntimeException('Upstream unavailable');
        }),
        paymos_m2_settings(),
        $messages,
        new \Paymos\Payment\Service\Logger(),
        null,
        null,
        $orderRepo
    );

    $result = $controller->execute();

    assertSameValue('checkout/cart', $result->path, 'Failed checkout redirects to cart.');
    assertTrueValue($order->cancelled, 'Redirect failOrder must lift payment_review and cancel.');
    assertTrueValue($order->cancelEventFired, 'Redirect failOrder must call Order::cancel() so order_cancel_after fires for MSI.');
    assertSameValue(['cancel', 'repoSave', 'restoreQuote'], $order->timeline, 'Order must be canceled and saved BEFORE restoreQuote().');
    assertSameValue(1, $session->restoreCount, 'Quote must be restored once.');
    assertSameValue(0, $order->saves, 'Deprecated Order::save() must not be called when repository is injected.');
}

// ── Bug #2: MSI boundary, versions, store credit / gift card, RefundEntry ──

function test_magento_audit_bug02_versions_and_entry_error_message()
{
    list($db, $store, $http, $native, $credentials, $adapter) = magento_refund_fixture();
    magento_refund_native_rows($db);

    foreach (['2.4.7-p3', '2.4.8-beta1', '2.4.9', '2.4.9-p2-hotfix', '1.0.5'] as $version) {
        $gw = magento_refund_inject(RefundNativeGateway::class, [
            'resource' => new RefundResource($db),
            'store' => $store,
            'metadata' => new class($version) {
                private $v;
                public function __construct(string $v) { $this->v = $v; }
                public function getVersion() { return $this->v; }
            },
        ]);
        assertSameValue($version, $gw->assertBoundary(true), 'Valid version ' . $version . ' must pass boundary.');
    }

    // RefundEntry surfaces a clear message for boundary/balance errors (not the misleading "partial/comment" text).
    $boundaryAdapter = new class {
        public function submit($orderId, $mode, $token, $input, $invoiceId)
        {
            throw new \RuntimeException('refund_native_resource_requires_verification');
        }
    };
    $messages = new class {
        public $errors = [];
        public function addErrorMessage($m) { $this->errors[] = (string) $m; }
    };
    $entry = magento_refund_inject(RefundEntry::class, [
        'request' => new class {
            public function isPost() { return true; }
            public function getParam($k) { return ['order_id' => '42', 'paymos_refund_token' => 'request-boundary-001'][$k] ?? null; }
            public function getPost($k) { return []; }
        },
        'authorization' => new class { public function isAllowed($r) { return true; } },
        'formKey' => new class { public function validate($r) { return true; } },
        'redirects' => new class {
            public function create() { return $this; }
            public function setPath($p, $params) { return ['path' => $p, 'params' => $params]; }
        },
        'adapter' => $boundaryAdapter,
        'native' => $native,
        'messages' => $messages,
        'logger' => new \Paymos\Payment\Service\Logger(),
    ]);
    $entry->aroundExecute(null, static function () { return 'native'; });
    assertContainsValue('store credit / gift card', $messages->errors[0], 'Boundary error must display explicit explanation.');
}

// ── Bug #3: memoTotals() vs inspect() with null DataObject fields + email ───

function test_magento_audit_bug03_null_memo_totals_inspect_and_send_email()
{
    list($db, $store, $http, $unused, $credentials) = magento_refund_fixture();
    magento_refund_native_rows($db);
    $order = new RefundModel($db->tables['sales_order'][0] + ['status' => 'processing'], $db);
    $invoice = new RefundModel($db->tables['sales_invoice'][0]);
    $factory = new RefundMemoFactory();
    $service = new RefundFinancialService($db);
    $sentEmails = 0;
    $sender = new class($sentEmails) {
        public $count;
        public function __construct(&$count) { $this->count = &$count; }
        public function send($memo, $forceSync = false) { $this->count++; return true; }
    };
    $memoRepo = new class($db) {
        private $db;
        public function __construct($db) { $this->db = $db; }
        public function get($id) { return new RefundModel($this->db->tables['sales_creditmemo'][0]); }
    };

    $gateway = magento_refund_inject(RefundNativeGateway::class, [
        'resource' => new RefundResource($db),
        'store' => $store,
        'metadata' => new class { public function getVersion() { return '2.4.9'; } },
        'scopeConfig' => new FakeScopeConfig(),
        'orders' => new RefundModelFactory($order),
        'invoices' => new RefundModelFactory($invoice),
        'creditmemos' => $factory,
        'service' => $service,
        'sender' => $sender,
        'memoRepository' => $memoRepo,
    ]);
    $service->gateway = $gateway;

    // Verify our fixed stub genuinely returns null for unset fields like real Magento DataObject.
    $probe = new RefundModel(['grand_total' => '100.0000']);
    assertSameValue(null, $probe->getData('shipping_tax_amount'), 'Real Magento DataObject::getData() returns null for unset fields.');

    $client = new \Paymos\Client(new \Paymos\ClientConfig('pk_test_key', 'sk_test_key'), $http);
    $adapter = new RefundAdapter($store, $gateway, $credentials, new RefundClients($client));
    $full = $adapter->submit(42, 'full', 'request-bug03-0001', ['send_email' => '1'], 7);
    magento_refund_status($http, $full, 'completed');

    assertSameValue('apply_completed', $adapter->reconcile($full->operationId()), 'Full refund applies cleanly.');
    assertSameValue(1, $sentEmails, 'Credit memo email MUST be sent because inspect() matches null-coalesced totals.');
    assertSameValue('delivered', $store->getIntent($full->operationId())->toArray()['effects']['creditmemo_email:1'], 'Email effect must record delivered.');
    assertSameValue('resume_recovery', $adapter->reconcile($full->operationId()), 'Subsequent reconcile stays exact_match, not NATIVE_REVIEW.');
}

// ── Bug #4: TransactionFactory isolation across multi-order batch ───────────

function test_magento_audit_bug04_batch_reconcile_uses_fresh_transaction_per_order()
{
    $order1 = new PaymosF01Order(42);
    $order2 = new PaymosF01Order(43);
    [$gateway, $service, $repository, $txFactory] = paymos_f01_native_gateway($order1, [42 => $order1, 43 => $order2]);

    $gateway->invoiceOrder(42, 'paid_custom', 'Paid 1', 'inv_42', false);
    $gateway->invoiceOrder(43, 'paid_custom', 'Paid 2', 'inv_43', false);

    assertSameValue(2, count($txFactory->created), 'Two orders must create two distinct DB\\Transaction objects.');
    assertSameValue(2, $txFactory->savedInvoiceCount, 'Order 1 invoice must NEVER be re-saved when saving order 2.');
    assertSameValue(1, count($order1->invoices->items), 'Order 1 has exactly one invoice.');
    assertSameValue(1, count($order2->invoices->items), 'Order 2 has exactly one invoice.');
    assertSameValue('paid_custom', $order1->status, 'Order 1 paid status must not be clobbered by order 2.');
}

// ── Bug #5: Redirect checks Paymos payment method and canceled state ────────

function test_magento_audit_bug05_redirect_rejects_non_paymos_and_canceled_orders()
{
    // Case A: non-Paymos order in session
    $nonPaymos = new RedirectTestOrder('checkmo');
    $nonPaymos->state = Order::STATE_NEW;
    $apiCalls = 0;
    $messages = new RedirectTestMessages();
    $controller = new Redirect(
        new \Magento\Framework\Controller\ResultFactory(),
        new RedirectTestSession($nonPaymos),
        new RedirectTestConfigProvider(),
        new RedirectTestSnapshots(new InMemorySnapshotRepository()),
        new RedirectTestClientFactory(static function () use (&$apiCalls) { $apiCalls++; return new FakeClient(); }),
        paymos_m2_settings(),
        $messages,
        new \Paymos\Payment\Service\Logger()
    );
    $res = $controller->execute();
    assertSameValue('checkout/cart', $res->path, 'Non-Paymos order redirects to cart.');
    assertSameValue(0, $apiCalls, 'Non-Paymos order must never call Paymos API.');
    assertFalseValue($nonPaymos->cancelled, 'Non-Paymos order must never be canceled.');
    assertSameValue(0, $nonPaymos->saves, 'Non-Paymos order must never be mutated.');

    // Case B: already-canceled Paymos order with expired snapshot
    $canceled = new RedirectTestOrder('paymos');
    $canceled->state = Order::STATE_CANCELED;
    $canceled->status = 'canceled';
    $messages2 = new RedirectTestMessages();
    $controller2 = new Redirect(
        new \Magento\Framework\Controller\ResultFactory(),
        new RedirectTestSession($canceled),
        new RedirectTestConfigProvider(),
        new RedirectTestSnapshots(new InMemorySnapshotRepository([paymos_m2_snapshot(['status' => 'expired'])])),
        new RedirectTestClientFactory(static function () use (&$apiCalls) { $apiCalls++; return new FakeClient(); }),
        paymos_m2_settings(),
        $messages2,
        new \Paymos\Payment\Service\Logger()
    );
    $res2 = $controller2->execute();
    assertSameValue('checkout/cart', $res2->path, 'Canceled Paymos order redirects to cart.');
    assertSameValue(0, $apiCalls, 'Canceled Paymos order must never create a new invoice.');
    assertSameValue(0, $canceled->saves, 'Canceled order status must not be overwritten.');
    assertSameValue(['This order has been canceled. Please place a new order.'], $messages2->errors, 'Buyer sees explicit canceled message.');
}

// ── Bug #6: ConfigProvider injects bound Paymos\Payment\Gateway\Config\Config

function test_magento_audit_bug06_config_provider_reads_custom_payment_title()
{
    $ctor = new ReflectionMethod(ConfigProvider::class, '__construct');
    $firstParamType = $ctor->getParameters()[0]->getType()->getName();
    assertSameValue(PaymosGatewayConfig::class, $firstParamType, 'ConfigProvider must inject Paymos\\Payment\\Gateway\\Config\\Config, not unbound base class.');

    $scope = new FakeScopeConfig(['payment/paymos/title' => 'Pay with USDT / USDC']);
    $gatewayConfig = new PaymosGatewayConfig($scope, ConfigProvider::CODE);
    $url = new class implements UrlInterface {
        public function getUrl($route, array $params = []) { return 'https://store.example/' . $route; }
    };
    $provider = new ConfigProvider($gatewayConfig, $url);
    $cfg = $provider->getConfig();
    assertSameValue('Pay with USDT / USDC', $cfg['payment']['paymos']['title'], 'Merchant custom title must flow to checkoutConfig.');

    // Fallback when blank
    $emptyProvider = new ConfigProvider(new PaymosGatewayConfig(new FakeScopeConfig(), ConfigProvider::CODE), $url);
    assertSameValue('Pay with crypto (Paymos)', $emptyProvider->getConfig()['payment']['paymos']['title'], 'Blank title falls back cleanly.');
}

// ── Bug #7 & #8 & #14 & #31: ConnectionStatus CSP, Escaper, Recovery, Scope, Webhook URL, ACL

function test_magento_audit_bug07_08_14_31_connection_status_security_and_resilience()
{
    $secureRenderer = new SecureHtmlRenderer();
    $secureRenderer->nonce = 'csp-nonce-xyz';

    // Website scope (website=2 has mode=live), custom Admin URL vs Storefront URL, allowed creditmemo
    $storeManager = new class implements \Magento\Store\Model\StoreManagerInterface {
        public function getDefaultStoreView()
        {
            return new class {
                public function getBaseUrl($type = null, $secure = null)
                {
                    assertSameValue(UrlInterface::URL_TYPE_LINK, $type, 'Webhook URL must request URL_TYPE_LINK.');
                    assertSameValue(true, $secure, 'Webhook URL must request HTTPS storefront URL.');
                    return 'https://shop.store.example/';
                }
            };
        }
    };
    $request = new class {
        public function getParam($key) { return $key === 'website' ? '2' : null; }
    };
    $authDenied = new class {
        public function isAllowed($resource) { return $resource !== 'Magento_Sales::creditmemo'; }
    };

    $context = new BlockContext(new Url('https://admin.store.example/'), $storeManager, $authDenied, $request, new Escaper());
    $settings = paymos_m2_settings([
        'payment/paymos/mode' => 'sandbox',
        'payment/paymos/mode|website:2' => 'live',
    ]);
    $block = new ConnectionStatus($context, new GeneratedConfigProvider(new FakeCredentialStore()), $settings, [], $secureRenderer);
    $method = new ReflectionMethod($block, '_getElementHtml');
    $html = $method->invoke($block, new AbstractElement());

    assertContainsValue('https://shop.store.example/paymos/payment/callback', $html, 'Webhook URL must use storefront URL, not admin URL.');
    assertFalseValue(strpos($html, 'admin.store.example/paymos/payment/callback') !== false, 'Admin base URL must never leak as webhook URL.');
    assertContainsValue('Not configured', $html, 'Website 2 in live mode (no live creds) must show Not configured, not sandbox Connected.');
    assertContainsValue('<script nonce="csp-nonce-xyz">', $html, 'Inline scripts must use SecureHtmlRenderer CSP nonce.');
    assertContainsValue('<style nonce="csp-nonce-xyz">', $html, 'Styles must use SecureHtmlRenderer CSP nonce.');
    assertFalseValue(strpos($html, ' style="') !== false, 'No inline style attributes allowed under strict CSP.');
    assertContainsValue('"X-Requested-With":"XMLHttpRequest"', $html, 'Connect fetch must send X-Requested-With.');
    assertFalseValue(strpos($html, 'id="paymos-refunds"') !== false, 'Refund fieldset must be hidden when Magento_Sales::creditmemo is denied.');

    // Decryption failure must NOT crash Payment Methods page with HTTP 500
    $brokenCreds = new class extends CredentialStore {
        public function __construct() {}
        public function loadCredentials(): array { throw new \RuntimeException('Decryption failed: rotated crypt.key'); }
    };
    $blockBroken = new ConnectionStatus($context, new GeneratedConfigProvider($brokenCreds), $settings, [], $secureRenderer);
    $htmlBroken = $method->invoke($blockBroken, new AbstractElement());
    assertContainsValue('Credentials unreadable', $htmlBroken, 'Corrupted credentials must render diagnostic error state instead of 500.');
    assertContainsValue('paymos-connect-button', $htmlBroken, 'Connect button must stay available for recovery.');

    // Verify no deprecated $this->escapeHtml( remains in ConnectionStatus.php
    $source = (string) file_get_contents(PAYMOS_M2_MODULE_DIR . 'Block/Adminhtml/System/Config/ConnectionStatus.php');
    assertFalseValue(strpos($source, '$this->escapeHtml(') !== false, 'Deprecated AbstractBlock::escapeHtml() must not be used.');
}

// ── Bug #9: Connect\Start and Connect\Poll POST + form_key + null store + HTTPS

function test_magento_audit_bug09_connect_controllers_post_csrf_and_https()
{
    assertTrueValue(is_subclass_of(ConnectStartController::class, \Magento\Framework\App\Action\HttpPostActionInterface::class), 'Connect\\Start must implement HttpPostActionInterface.');
    assertTrueValue(is_subclass_of(ConnectPollController::class, \Magento\Framework\App\Action\HttpPostActionInterface::class), 'Connect\\Poll must implement HttpPostActionInterface.');

    $getReq = new class {
        public function isPost() { return false; }
        public function getPost($k, $d = '') { return $d; }
    };
    $postReq = new class {
        public function isPost() { return true; }
        public function getPost($k, $d = '') { return $d; }
    };
    $badFormKey = new class extends FormKeyValidator {
        public function validate($r) { return false; }
    };
    $okFormKey = new class extends FormKeyValidator {
        public function validate($r) { return true; }
    };
    $nullStoreManager = new class implements \Magento\Store\Model\StoreManagerInterface {
        public function getDefaultStoreView() { return null; }
    };
    $httpsArgs = [];
    $httpsStoreManager = new class($httpsArgs) implements \Magento\Store\Model\StoreManagerInterface {
        public $args;
        public function __construct(&$args) { $this->args = &$args; }
        public function getDefaultStoreView()
        {
            $args = &$this->args;
            return new class($args) {
                private $args;
                public function __construct(&$args) { $this->args = &$args; }
                public function getBaseUrl($type = null, $secure = null)
                {
                    $this->args[] = [$type, $secure];
                    return 'http://insecure.example/';
                }
            };
        }
    };
    $creds = new FakeCredentialStore();

    foreach ([ConnectStartController::class, ConnectPollController::class] as $cls) {
        // GET rejected 403
        $ctrlGet = new $cls(new BackendActionContext($getReq), new JsonFactory(), $nullStoreManager, $creds, $okFormKey);
        assertSameValue(403, $ctrlGet->execute()->httpCode, $cls . ' must reject GET with 403.');

        // Bad form_key rejected 403
        $ctrlBadFk = new $cls(new BackendActionContext($postReq), new JsonFactory(), $nullStoreManager, $creds, $badFormKey);
        assertSameValue(403, $ctrlBadFk->execute()->httpCode, $cls . ' must reject invalid form_key with 403.');

        // Null default store view handled gracefully with 400 (no fatal)
        $ctrlNullStore = new $cls(new BackendActionContext($postReq), new JsonFactory(), $nullStoreManager, $creds, $okFormKey);
        $res = $ctrlNullStore->execute();
        assertSameValue(400, $res->httpCode, $cls . ' must handle null default store view cleanly.');
        assertContainsValue('Default Magento store view', $res->data['error'], $cls . ' reports missing store view.');

        // Explicitly passes (URL_TYPE_LINK, true) to getBaseUrl()
        $httpsArgs = [];
        $ctrlHttps = new $cls(new BackendActionContext($postReq), new JsonFactory(), $httpsStoreManager, $creds, $okFormKey);
        $ctrlHttps->execute();
        assertSameValue([[UrlInterface::URL_TYPE_LINK, true]], $httpsArgs, $cls . ' must request secure URL_TYPE_LINK base URL.');
    }
}

// ── Bug #10: Renewed invoices (multiple snapshots per order) in identity() ──

function test_magento_audit_bug10_identity_allows_renewed_order_snapshots()
{
    list($db, $store) = magento_refund_fixture();
    magento_refund_native_rows($db);
    // Order had an expired first invoice, then a renewed second invoice that was paid.
    $db->tables['paymos_payment_invoice'] = [
        paymos_m2_snapshot(['entity_id' => 2, 'external_order_id' => '100000042-1', 'paymos_invoice_id' => 'inv_renewed', 'status' => 'paid', 'renew_count' => 1]),
        paymos_m2_snapshot(['entity_id' => 1, 'external_order_id' => '100000042-0', 'paymos_invoice_id' => 'inv_old', 'status' => 'expired', 'renew_count' => 0]),
    ];
    $gateway = magento_refund_inject(RefundNativeGateway::class, ['resource' => new RefundResource($db), 'store' => $store]);

    $store->withPaymentLock('magento2:42:9', static function () use ($gateway, $db) {
        $identity = $gateway->identity(42);
        assertSameValue('inv_renewed', $identity['snapshot']['paymos_invoice_id'], 'Renewed paid snapshot must resolve cleanly.');

        // Two paid snapshots MUST still be rejected as ambiguous.
        $db->tables['paymos_payment_invoice'][1]['status'] = 'paid_over';
        magento_refund_throws(static function () use ($gateway) { $gateway->identity(42); }, 'ambiguous');

        // A non-terminal open snapshot alongside a paid one MUST be rejected as ambiguous.
        $db->tables['paymos_payment_invoice'][1]['status'] = 'awaiting_payment';
        magento_refund_throws(static function () use ($gateway) { $gateway->identity(42); }, 'ambiguous');
    });
}

// ── Bug #11: Configurable & Bundle products in RefundNativeGateway::draft() ─

function test_magento_audit_bug11_draft_supports_configurable_and_bundle_products()
{
    // Case A: Configurable product (parent qty_invoiced=1, simple child qty_invoiced=0)
    list($db, $store) = magento_refund_fixture();
    magento_refund_native_rows($db);
    $db->tables['sales_order_item'] = [
        ['item_id' => 11, 'order_id' => 42, 'product_type' => 'configurable', 'parent_item_id' => null,
            'qty_ordered' => '1.0000', 'qty_invoiced' => '1.0000', 'qty_refunded' => null, 'qty_canceled' => null],
        ['item_id' => 12, 'order_id' => 42, 'product_type' => 'simple', 'parent_item_id' => 11,
            'qty_ordered' => '1.0000', 'qty_invoiced' => '0.0000', 'qty_refunded' => null, 'qty_canceled' => null],
    ];
    $order = new RefundModel($db->tables['sales_order'][0], $db);
    $order->items = [
        new RefundModel(['item_id' => 11, 'is_dummy' => false]),
        new RefundModel(['item_id' => 12, 'is_dummy' => true]),
    ];
    $invoice = new RefundModel($db->tables['sales_invoice'][0]);
    $gateway = magento_refund_inject(RefundNativeGateway::class, [
        'resource' => new RefundResource($db), 'store' => $store,
        'metadata' => new class { public function getVersion() { return '2.4.9'; } },
        'scopeConfig' => new FakeScopeConfig(),
        'orders' => new RefundModelFactory($order),
        'invoices' => new RefundModelFactory($invoice),
        'creditmemos' => new RefundMemoFactory(),
    ]);
    $store->withPaymentLock('magento2:42:9', static function () use ($gateway) {
        $mapping = $gateway->mapping(42);
        // Admin creditmemo form only submits parent item 11, omitting configurable child 12.
        $draft = $gateway->draft($mapping, ['items' => [11 => ['qty' => '1', 'back_to_stock' => '1']]], 7);
        assertSameValue(['11' => '1.0000'], $draft['factory_data']['qtys'], 'Configurable parent invoiced cleanly while skipping dummy child.');
        assertSameValue(['11' => true], $draft['restock'], 'Restock tracks parent configurable item.');
    });

    // Case B: Dynamic-price Bundle product (bundle parent dummy qty_invoiced=0, children invoiced)
    $db->tables['sales_order_item'] = [
        ['item_id' => 20, 'order_id' => 42, 'product_type' => 'bundle', 'parent_item_id' => null,
            'qty_ordered' => '1.0000', 'qty_invoiced' => '0.0000', 'qty_refunded' => null, 'qty_canceled' => null],
        ['item_id' => 21, 'order_id' => 42, 'product_type' => 'simple', 'parent_item_id' => 20,
            'qty_ordered' => '2.0000', 'qty_invoiced' => '2.0000', 'qty_refunded' => null, 'qty_canceled' => null],
    ];
    $orderBundle = new RefundModel($db->tables['sales_order'][0], $db);
    $orderBundle->items = [
        new RefundModel(['item_id' => 20, 'is_dummy' => true]),
        new RefundModel(['item_id' => 21, 'is_dummy' => false]),
    ];
    $bundleFactory = new class extends RefundMemoFactory {
        public function createByInvoice($invoice, array $data = [])
        {
            $memo = new RefundModel(['order_id' => 42, 'invoice_id' => 7, 'grand_total' => '100.0000', 'base_grand_total' => '100.0000']);
            $memo->items = [new RefundModel(['order_item_id' => 21, 'qty' => $data['qtys'][21]])];
            return $memo;
        }
    };
    $gatewayBundle = magento_refund_inject(RefundNativeGateway::class, [
        'resource' => new RefundResource($db), 'store' => $store,
        'metadata' => new class { public function getVersion() { return '2.4.9'; } },
        'scopeConfig' => new FakeScopeConfig(),
        'orders' => new RefundModelFactory($orderBundle),
        'invoices' => new RefundModelFactory($invoice),
        'creditmemos' => $bundleFactory,
    ]);
    $store->withPaymentLock('magento2:42:9', static function () use ($gatewayBundle) {
        $mapping = $gatewayBundle->mapping(42);
        $draft = $gatewayBundle->draft($mapping, ['items' => [21 => ['qty' => '2']]], 7);
        assertSameValue(['21' => '2.0000'], $draft['factory_data']['qtys'], 'Dynamic bundle invoices children while skipping dummy parent.');
    });
}

// ── Bug #12: Nullable DB columns, empty adjustments, comma-decimal locales ──

function test_magento_audit_bug12_nullable_qty_empty_adjustments_and_comma_locales()
{
    list($db, $store) = magento_refund_fixture();
    magento_refund_native_rows($db);
    // Nullable qty_refunded/qty_canceled as NULL (real MySQL schema).
    $db->tables['sales_order_item'][0]['qty_refunded'] = null;
    $db->tables['sales_order_item'][0]['qty_canceled'] = null;
    $db->tables['sales_order'][0]['total_refunded'] = null;
    $db->tables['sales_order'][0]['base_total_refunded'] = null;

    $germanLocale = new class implements \Magento\Framework\Locale\FormatInterface {
        public function getPriceFormat($localeCode = null, $currencyCode = null)
        {
            return ['decimalSymbol' => ',', 'groupSymbol' => '.'];
        }
        public function getNumber($value)
        {
            return (float) str_replace([',', '.'], ['.', ''], str_replace('.', '', (string) $value));
        }
    };
    $order = new RefundModel($db->tables['sales_order'][0], $db);
    $invoice = new RefundModel($db->tables['sales_invoice'][0]);
    $gateway = magento_refund_inject(RefundNativeGateway::class, [
        'resource' => new RefundResource($db), 'store' => $store,
        'metadata' => new class { public function getVersion() { return '2.4.9'; } },
        'scopeConfig' => new FakeScopeConfig(),
        'orders' => new RefundModelFactory($order),
        'invoices' => new RefundModelFactory($invoice),
        'creditmemos' => new RefundMemoFactory(),
        'localeFormat' => $germanLocale,
    ]);

    $store->withPaymentLock('magento2:42:9', static function () use ($gateway) {
        $mapping = $gateway->mapping(42);
        // Empty adjustment + German comma decimals ("0,00", "1,00", "10,50")
        $draft = $gateway->draft($mapping, [
            'adjustment_positive' => '',
            'adjustment_negative' => '0,00',
            'shipping_amount' => '10,50',
            'items' => [11 => ['qty' => '1,00']],
        ], 7);
        assertSameValue('10.5', $draft['factory_data']['shipping_amount'], 'Localized comma shipping_amount is normalized to dot decimal.');

        // Non-zero comma adjustment MUST still be rejected!
        magento_refund_throws(static function () use ($gateway, $mapping) {
            $gateway->draft($mapping, ['adjustment_positive' => '1,50'], 7);
        }, 'unsupported');
    });
}

// ── Bug #13: RefundGuard allows non-financial updates on finalized memo ─────

function test_magento_audit_bug13_refund_guard_allows_post_refund_comment_save()
{
    list($db, $store, $http, $unused, $credentials) = magento_refund_fixture();
    magento_refund_native_rows($db);
    $order = new RefundModel($db->tables['sales_order'][0] + ['status' => 'processing'], $db);
    $invoice = new RefundModel($db->tables['sales_invoice'][0]);
    $service = new RefundFinancialService($db);
    $gateway = magento_refund_inject(RefundNativeGateway::class, [
        'resource' => new RefundResource($db), 'store' => $store,
        'metadata' => new class { public function getVersion() { return '2.4.9'; } },
        'scopeConfig' => new FakeScopeConfig(),
        'orders' => new RefundModelFactory($order),
        'invoices' => new RefundModelFactory($invoice),
        'creditmemos' => new RefundMemoFactory(),
        'service' => $service,
    ]);
    $service->gateway = $gateway;
    $guard = new RefundGuard($gateway);
    $client = new \Paymos\Client(new \Paymos\ClientConfig('pk_test_key', 'sk_test_key'), $http);
    $adapter = new RefundAdapter($store, $gateway, $credentials, new RefundClients($client));

    $full = $adapter->submit(42, 'full', 'request-bug13-0001', [], 7);
    magento_refund_status($http, $full, 'completed');
    assertSameValue('apply_completed', $adapter->reconcile($full->operationId()), 'Finalize credit memo.');

    // Reload persisted credit memo and simulate Admin "Submit Comment" / email_sent save
    $persisted = new RefundModel($db->tables['sales_creditmemo'][0]);
    $persisted->setData('email_sent', 1);
    $saved = 0;
    $proceed = static function ($m) use (&$saved) { $saved++; return $m; };
    $guard->aroundSave(null, $proceed, $persisted);
    assertSameValue(1, $saved, 'Non-financial save on already-finalized Paymos credit memo must succeed.');

    // Mutating grand_total on that same credit memo MUST still be blocked!
    $mutated = clone $persisted;
    $mutated->setData('grand_total', '50.0000');
    magento_refund_throws(static function () use ($guard, $proceed, $mutated) {
        $guard->aroundSave(null, $proceed, $mutated);
    }, 'paid with Paymos');
    assertSameValue(1, $saved, 'Financial mutation on finalized Paymos credit memo must remain blocked.');
}

// ── Bug #14: Creditmemo-only role redirects to paymos/refund/panel (no 403) ─

function test_magento_audit_bug14_creditmemo_only_admin_routes_to_dedicated_panel()
{
    list($db, $store, $http, $native, $credentials, $adapter) = magento_refund_fixture();
    $creditmemoOnlyAuth = new class {
        public function isAllowed($resource) { return $resource === 'Magento_Sales::creditmemo'; }
    };
    $entry = magento_refund_inject(RefundEntry::class, [
        'request' => new class {
            public function isPost() { return true; }
            public function getParam($k) { return ['order_id' => '42', 'invoice_id' => '7', 'paymos_refund_token' => 'request-bug14-0001'][$k] ?? null; }
            public function getPost($k) { return []; }
        },
        'authorization' => $creditmemoOnlyAuth,
        'formKey' => new class { public function validate($r) { return true; } },
        'redirects' => new class {
            public function create() { return $this; }
            public function setPath($p, $params) { return ['path' => $p, 'params' => $params]; }
        },
        'adapter' => $adapter,
        'native' => $native,
        'messages' => new class {
            public function addErrorMessage($m) {}
            public function addNoticeMessage($m) {}
        },
        'logger' => new \Paymos\Payment\Service\Logger(),
    ]);

    $response = $entry->aroundExecute(null, static function () { return 'native'; });
    assertSameValue('paymos/refund/panel', $response['path'], 'Creditmemo-only admin must go to paymos/refund/panel instead of 403 on system_config.');
    assertSameValue('Magento_Sales::creditmemo', RefundPanelController::ADMIN_RESOURCE, 'Panel controller requires only Magento_Sales::creditmemo.');

    // Verify Panel controller + block render cleanly with CSP nonce and Back to order link
    $pageCtrl = new RefundPanelController(new BackendActionContext(), new \Magento\Framework\View\Result\PageFactory());
    $page = $pageCtrl->execute();
    assertSameValue(['Paymos refunds'], $page->titles, 'Panel page sets Paymos refunds title.');

    $req = new class { public function getParam($k) { return $k === 'paymos_order_id' ? '42' : null; } };
    $panelBlock = new RefundPanelBlock(new BlockContext(new Url('https://store.example/'), null, $creditmemoOnlyAuth, $req, new Escaper()), [], new SecureHtmlRenderer());
    $panelHtml = $panelBlock->toHtml();
    assertContainsValue('id="paymos-refunds"', $panelHtml, 'Dedicated panel renders refunds fieldset.');
    assertContainsValue('Back to order', $panelHtml, 'Dedicated panel renders Back to order link.');
    assertContainsValue('<script nonce="test-csp-nonce">', $panelHtml, 'Dedicated panel script carries CSP nonce.');
}

// ── Bug #15: PendingPaymentStatus source model includes pending_payment ─────

function test_magento_audit_bug15_pending_payment_status_source_and_system_xml()
{
    $xml = simplexml_load_file(PAYMOS_M2_MODULE_DIR . 'etc/adminhtml/system.xml');
    $sourceModel = (string) $xml->xpath('//field[@id="order_status"]/source_model')[0];
    assertSameValue(PendingPaymentStatus::class, $sourceModel, 'system.xml must use PendingPaymentStatus source model.');

    $collectionFactory = new class extends \Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory {
        public function create()
        {
            return new class {
                public function joinStates()
                {
                    $make = static function (string $state, string $status, string $label) {
                        return new class($state, $status, $label) {
                            private $st; private $co; private $lb;
                            public function __construct($st, $co, $lb) { $this->st = $st; $this->co = $co; $this->lb = $lb; }
                            public function getState() { return $this->st; }
                            public function getStatus() { return $this->co; }
                            public function getLabel() { return $this->lb; }
                        };
                    };
                    return [
                        $make(Order::STATE_NEW, 'pending', 'Pending'),
                        $make(Order::STATE_PENDING_PAYMENT, 'pending_payment', 'Pending Payment'),
                        $make(Order::STATE_PAYMENT_REVIEW, 'payment_review', 'Payment Review'),
                        $make(Order::STATE_PROCESSING, 'processing', 'Processing'),
                    ];
                }
            };
        }
    };

    $options = (new PendingPaymentStatus($collectionFactory))->toOptionArray();
    $values = array_column($options, 'value');
    assertSameValue(['pending_payment', 'payment_review', 'pending'], $values, 'pending_payment must be first and processing excluded.');
}

// ── Bug #16: Virtual/Downloadable COMPLETE preserved + capture tx + notify=false

function test_magento_audit_bug16_virtual_order_complete_preserved_and_capture_tx_added()
{
    $order = new PaymosF01Order();
    $order->state = Order::STATE_PAYMENT_REVIEW;
    $order->completeOnInvoice = true; // Simulates virtual/downloadable Magento State Handler
    [$gateway] = paymos_f01_native_gateway($order);

    $gateway->invoiceOrder(42, 'processing', 'Paid via Paymos', '0xtxhash', true);

    assertSameValue(Order::STATE_COMPLETE, $order->state, 'Virtual/downloadable COMPLETE state must NOT be downgraded to processing.');
    assertSameValue('complete', $order->status, 'Virtual/downloadable complete status must be preserved.');
    assertSameValue(1, count($order->payment->transactions), 'Capture transaction must be recorded in sales_payment_transaction.');
    assertSameValue(\Magento\Sales\Model\Order\Payment\Transaction::TYPE_CAPTURE, $order->payment->transactions[0]->type, 'Transaction type must be capture.');
    assertTrueValue($order->payment->transactions[0]->closed, 'Capture transaction must be closed.');
    assertSameValue([false], $order->notifiedFlags, 'Status history comment must set is_customer_notified = false.');
}

// ── Bug #18: paid_late reverse-verify, strict is_test in Webhook & Reconciler

function test_magento_audit_bug18_paid_late_reverse_verify_and_strict_is_test()
{
    // Forged invoice.paid_late (API says status is still awaiting_payment, not expired/underpaid) -> 400!
    $forgedInvoice = [
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'awaiting_payment',
        'is_test' => true,
        'order' => ['external_id' => '100000042-0', 'amount' => '100', 'currency' => 'USD'],
    ];
    $ctx = paymos_m2_late_processor(['invoice' => $forgedInvoice]);
    $body = paymos_m2_late_body('evt_forged_late');
    $res = $ctx['processor']->handle($body, paymos_m2_signed_header('whsec_test_secret', $body, 1709000000), true, 1709000000);
    assertSameValue(400, $res->httpCode(), 'Forged invoice.paid_late must fail reverse verification with 400.');
    assertSameValue(0, count($ctx['gateway']->opsOfType('comment')), 'Forged invoice.paid_late must not add any comment.');

    // Missing is_test in webhook payload -> 400!
    $payload = paymos_m2_invoice_event('evt_no_istest', 'invoice.paid', 'paid');
    unset($payload['data']['is_test']);
    $bodyNoTest = json_encode($payload);
    $ctx2 = paymos_m2_processor();
    $res2 = $ctx2['processor']->handle($bodyNoTest, paymos_m2_signed_header('whsec_test_secret', $bodyNoTest, 1709000000), true, 1709000000);
    assertSameValue(400, $res2->httpCode(), 'Webhook missing is_test must be rejected with 400.');

    // Reconciler rejects live (is_test=false) API answer for sandbox snapshot!
    $gateway = new FakeOrderGateway();
    $wrongEnvInvoice = [
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => false,
        'order' => ['external_id' => '100000042-0', 'amount' => '100.00', 'currency' => 'USD'],
    ];
    $reconciler = paymos_m2_reconciler(['gateway' => $gateway, 'invoice' => $wrongEnvInvoice]);
    assertSameValue(0, $reconciler->run(), 'Reconciler must reject mismatched is_test environment.');
    assertSameValue(0, count($gateway->opsOfType('invoice')), 'Mismatched is_test must not invoice.');
}

// ── Bug #19: CredentialStore calls reinit() & idle loadState() doesn't flush

function test_magento_audit_bug19_credential_store_reinit_and_no_idle_flush()
{
    $stored = [];
    $reinits = 0;
    $cleans = 0;
    $deletes = 0;

    $scope = new class($stored, $reinits) implements \Magento\Framework\App\Config\ReinitableConfigInterface {
        public $stored;
        public $reinits;
        public function __construct(&$stored, &$reinits) { $this->stored = &$stored; $this->reinits = &$reinits; }
        public function getValue($path, $scope = null, $scopeId = null) { return $this->stored[$path] ?? null; }
        public function isSetFlag($path, $scope = null, $scopeId = null) { return !empty($this->stored[$path]); }
        public function reinit() { $this->reinits++; }
    };
    $writer = new class($stored, $deletes) implements \Magento\Framework\App\Config\Storage\WriterInterface {
        public $stored;
        public $deletes;
        public function __construct(&$stored, &$deletes) { $this->stored = &$stored; $this->deletes = &$deletes; }
        public function save($path, $value) { $this->stored[$path] = $value; }
        public function delete($path) { $this->deletes++; unset($this->stored[$path]); }
    };
    $encryptor = new class implements \Magento\Framework\Encryption\EncryptorInterface {
        public function encrypt($v) { return base64_encode((string) $v); }
        public function decrypt($v) { return (string) base64_decode((string) $v, true); }
    };
    $cache = new class($cleans) implements \Magento\Framework\App\Cache\TypeListInterface {
        public $cleans;
        public function __construct(&$cleans) { $this->cleans = &$cleans; }
        public function cleanType($type) { $this->cleans++; }
    };

    $store = new CredentialStore($scope, $writer, $encryptor, $cache, $scope);

    // Idle loadState() when connect_state_v1 is empty MUST NOT delete or flush cache!
    assertSameValue([], $store->loadState(), 'Empty state returns [].');
    assertSameValue(0, $cleans, 'Idle loadState() must NOT flush Magento config cache.');
    assertSameValue(0, $deletes, 'Idle loadState() must NOT delete from core_config_data.');
    assertSameValue(0, $reinits, 'Idle loadState() must NOT reinit config.');

    // saveState() and clearState() must both cleanType() AND reinit()
    $store->saveState(['device_code' => 'dev_1', 'expires_in' => 600]);
    assertSameValue(1, $cleans, 'saveState() cleans config cache.');
    assertSameValue(1, $reinits, 'saveState() calls reinit().');
    assertSameValue('dev_1', $store->loadState()['device_code'], 'Saved state reads back immediately.');

    $store->clearState();
    assertSameValue(2, $cleans, 'clearState() cleans config cache.');
    assertSameValue(2, $reinits, 'clearState() calls reinit().');

    // GeneratedConfigProvider::reset() drops cached config
    $provider = new GeneratedConfigProvider($store);
    $first = $provider->get();
    $provider->reset();
    $second = $provider->get();
    assertTrueValue($first !== $second, 'GeneratedConfigProvider::reset() clears cached instance.');
}

// ── Bug #20: AvailabilityValidator in PaymosValidatorPool ───────────────────

function test_magento_audit_bug20_availability_validator_and_di_pool()
{
    $di = simplexml_load_file(PAYMOS_M2_MODULE_DIR . 'etc/di.xml');
    $items = $di->xpath('//virtualType[@name="PaymosValidatorPool"]//item[@name="availability"]');
    assertSameValue(1, count($items), 'PaymosValidatorPool must register availability validator.');
    assertSameValue(AvailabilityValidator::class, (string) $items[0], 'Availability validator class matches.');

    $validatorConfigured = new AvailabilityValidator(
        new ResultInterfaceFactory(),
        new GeneratedConfigProvider(new FakeCredentialStore()),
        paymos_m2_settings(['payment/paymos/mode' => 'sandbox'])
    );
    assertTrueValue($validatorConfigured->validate(['storeId' => 1])->isValid(), 'Configured sandbox mode is available.');

    $validatorLiveMissing = new AvailabilityValidator(
        new ResultInterfaceFactory(),
        new GeneratedConfigProvider(new FakeCredentialStore()),
        paymos_m2_settings(['payment/paymos/mode' => 'live'])
    );
    assertFalseValue($validatorLiveMissing->validate(['storeId' => 1])->isValid(), 'Unconfigured live mode hides Paymos at checkout.');

    $brokenCreds = new class extends CredentialStore {
        public function __construct() {}
        public function loadCredentials(): array { throw new \RuntimeException('Decryption broken'); }
    };
    $validatorBroken = new AvailabilityValidator(
        new ResultInterfaceFactory(),
        new GeneratedConfigProvider($brokenCreds),
        paymos_m2_settings(['payment/paymos/mode' => 'sandbox'])
    );
    assertFalseValue($validatorBroken->validate(['storeId' => 1])->isValid(), 'Unreadable credentials hide Paymos cleanly instead of crashing checkout.');
}

// ── Bug #21: Explicit uncheck of Return to Stock & live auto_return toggle ──

function test_magento_audit_bug21_restock_uncheck_and_auto_return_toggle()
{
    list($db, $store, $http, $unused, $credentials) = magento_refund_fixture();
    magento_refund_native_rows($db);
    $autoReturnVal = '1';
    $dynamicScope = new class($autoReturnVal) implements \Magento\Framework\App\Config\ScopeConfigInterface {
        public $val;
        public function __construct(&$val) { $this->val = &$val; }
        public function getValue($path, $scope = null, $scopeId = null) { return $this->val; }
        public function isSetFlag($path, $scope = null, $scopeId = null) { return (bool) $this->val; }
    };
    $order = new RefundModel($db->tables['sales_order'][0] + ['status' => 'processing'], $db);
    $invoice = new RefundModel($db->tables['sales_invoice'][0]);
    $service = new RefundFinancialService($db);
    $gateway = magento_refund_inject(RefundNativeGateway::class, [
        'resource' => new RefundResource($db), 'store' => $store,
        'metadata' => new class { public function getVersion() { return '2.4.9'; } },
        'scopeConfig' => $dynamicScope,
        'orders' => new RefundModelFactory($order),
        'invoices' => new RefundModelFactory($invoice),
        'creditmemos' => new RefundMemoFactory(),
        'service' => $service,
    ]);
    $service->gateway = $gateway;
    $client = new \Paymos\Client(new \Paymos\ClientConfig('pk_test_key', 'sk_test_key'), $http);
    $adapter = new RefundAdapter($store, $gateway, $credentials, new RefundClients($client));

    // auto_return = 1, but merchant explicitly submits items WITHOUT back_to_stock (unchecked!)
    $full = $adapter->submit(42, 'full', 'request-bug21-0001', ['items' => [11 => ['qty' => '1']]], 7);
    assertSameValue(['11' => false], $full->fullDraft()['restock'], 'Unchecking Return to Stock must set restock=false even when auto_return=1.');

    // Now admin toggles auto_return to 0 while refund is in flight on-chain!
    $autoReturnVal = '0';
    magento_refund_status($http, $full, 'completed');
    assertSameValue('apply_completed', $adapter->reconcile($full->operationId()), 'Toggling auto_return mid-flight must NOT strand refund in NATIVE_REVIEW.');
}

// ── Bug #22: paymos_payment_invoice read on default connection ──────────────

function test_magento_audit_bug22_invoice_table_uses_default_connection()
{
    $salesDb = new RefundDb();
    $defaultDb = new RefundDb();
    $salesDb->tables['sales_order_payment'] = [['entity_id' => 9, 'parent_id' => 42, 'method' => 'paymos']];
    $salesDb->tables['sales_order'] = [['entity_id' => 42, 'store_id' => 1, 'grand_total' => '100.0000', 'total_paid' => '100.0000',
        'base_grand_total' => '100.0000', 'base_total_paid' => '100.0000', 'state' => 'processing', 'order_currency_code' => 'USD']];
    // paymos_payment_invoice ONLY lives on defaultDb (split-DB scenario), NOT salesDb!
    $defaultDb->tables['paymos_payment_invoice'] = [paymos_m2_snapshot(['status' => 'paid'])];

    $resource = new RefundResource($salesDb, $defaultDb, $salesDb);
    $store = new RefundIntentStore($resource);
    $gateway = magento_refund_inject(RefundNativeGateway::class, ['resource' => $resource, 'store' => $store]);

    assertSameValue(42, $gateway->orderForProviderInvoice('inv_123'), 'orderForProviderInvoice must query default connection.');
    $store->withPaymentLock('magento2:42:9', static function () use ($gateway) {
        $id = $gateway->identity(42);
        assertSameValue('inv_123', $id['snapshot']['paymos_invoice_id'], 'identity() must query paymos_payment_invoice on default connection.');
    });
}

// ── Bug #23: EventStore explicit is_committed & singleton state reset ───────

function test_magento_audit_bug23_event_store_final_5min_and_singleton_reset()
{
    $connection = new FakeDbConnection();
    $store = new EventStore(new ResourceConnection($connection));

    // Short TTL <= 300s (previously ALWAYS failed isCommitted()!)
    assertTrueValue($store->remember('evt_short_ttl', 120), 'Remember with 120s TTL.');
    assertFalseValue($store->isCommitted('evt_short_ttl'), 'Uncommitted row is false.');
    assertTrueValue($store->commit(), 'Commit succeeds.');
    assertTrueValue($store->isCommitted('evt_short_ttl'), 'Committed row must report true even with TTL <= 300s.');

    // Final 10 seconds of a 7-day window must still report committed!
    $connection->rows['evt_short_ttl']['expires_at'] = time() + 10;
    assertTrueValue($store->isCommitted('evt_short_ttl'), 'Committed row in final 5 minutes must still report committed.');

    // Shared singleton: failed duplicate remember() must clear prior pending fields
    assertTrueValue($store->remember('evt_first', 604800), 'Reserve evt_first.');
    assertFalseValue($store->remember('evt_first', 604800), 'Duplicate remember fails and clears pending fields.');
    $store->release();
    assertTrueValue(isset($connection->rows['evt_first']), 'release() after failed remember() must not drop evt_first.');
}

// ── Bug #24: Lock timeout, DB-scoped lock key, RELEASE_LOCK exception safety

function test_magento_audit_bug24_lock_timeout_schema_scope_and_exception_safety()
{
    $dbA = new FakeDbConnection();
    $dbA->databaseName = 'magento_prod';
    $repoA = new InvoiceSnapshotRepository(new ResourceConnection($dbA));
    $repoA->synchronized(42, static function () {});
    assertSameValue(5, $dbA->lastLockTimeout, 'Checkout/order lock must use non-zero 5s wait timeout.');

    $dbB = new FakeDbConnection();
    $dbB->databaseName = 'magento_staging';
    $repoB = new InvoiceSnapshotRepository(new ResourceConnection($dbB));
    $repoB->synchronized(42, static function () {});
    assertTrueValue($dbA->lastLockName !== $dbB->lastLockName, 'Lock key must include database schema name to isolate staging/prod.');

    // Original exception must NOT be masked when RELEASE_LOCK throws
    $dbA->throwOnRelease = true;
    $caught = '';
    try {
        $repoA->synchronized(42, static function () { throw new \RuntimeException('ORIGINAL_WORK_ERROR'); });
    } catch (\RuntimeException $e) {
        $caught = $e->getMessage();
    }
    assertSameValue('ORIGINAL_WORK_ERROR', $caught, 'InvoiceSnapshotRepository must never mask original exception on RELEASE_LOCK failure.');

    // Same for RefundIntentStore::withPaymentLock()
    $rdb = new RefundDb();
    $rdb->throwOnRelease = true;
    $rstore = new RefundIntentStore(new RefundResource($rdb));
    $rcaught = '';
    try {
        $rstore->withPaymentLock('magento2:42:9', static function () { throw new \RuntimeException('ORIGINAL_REFUND_ERROR'); });
    } catch (\RuntimeException $e) {
        $rcaught = $e->getMessage();
    }
    assertSameValue('ORIGINAL_REFUND_ERROR', $rcaught, 'RefundIntentStore must never mask original exception on RELEASE_LOCK failure.');
}

// ── Bug #25: Bounded refund scheduling & paginated RefundAdapter::run() ─────

function test_magento_audit_bug25_terminal_schedule_stops_and_run_paginates()
{
    $fixture = magento_refund_fixture();
    list($db, $store, $http, $native, $credentials, $adapter) = $fixture;
    $clock =& $fixture[6];

    // Failed intent must stop polling immediately (NEVER_DUE)
    $failedIntent = $adapter->submit(42, 'overpayment', 'request-bug25-fail');
    magento_refund_status($http, $failedIntent, 'failed');
    $adapter->reconcile($failedIntent->operationId());
    assertSameValue(RefundIntentStore::NEVER_DUE, $db->tables['paymos_refund_intent'][0]['next_due'], 'Failed refund must stop polling.');

    // Completed+applied intent stops polling after 72h reorg horizon
    $fixture2 = magento_refund_fixture();
    list($db2, $store2, $http2, $native2, $creds2, $adapter2) = $fixture2;
    $clock2 =& $fixture2[6];
    $ok = $adapter2->submit(42, 'overpayment', 'request-bug25-done');
    magento_refund_status($http2, $ok, 'completed');
    $adapter2->reconcile($ok->operationId());
    assertTrueValue($db2->tables['paymos_refund_intent'][0]['next_due'] < RefundIntentStore::NEVER_DUE, 'Within 72h horizon, one reorg check is scheduled.');
    $clock2 = $clock2->modify('+73 hours');
    $store2->withPaymentLock($ok->paymentKey(), static function () use ($store2, $ok) { $store2->schedule($ok->operationId()); });
    assertSameValue(RefundIntentStore::NEVER_DUE, $db2->tables['paymos_refund_intent'][0]['next_due'], 'Past 72h horizon, completed applied refund stops polling forever.');

    // RefundAdapter::run() paginates across >100 due intents using nextCursor()
    $fixture3 = magento_refund_fixture();
    list($db3, $store3, $http3, $native3, $creds3, $adapter3) = $fixture3;
    for ($i = 0; $i < 105; $i++) {
        $key = 'magento2:' . (2000 + $i) . ':9';
        $store3->withPaymentLock($key, static function () use ($store3, $key, $i) {
            $store3->createIntent(new \Paymos\Plugin\RefundIntent([
                'operation_id' => RefundIntentStore::uuid(),
                'request_token' => sprintf('request-run-%04d', $i),
                'installation_id' => $store3->installationId(),
                'platform' => 'magento2',
                'native_payment_key' => $key,
                'invoice_id' => 'inv_123',
                'project_id' => 'prj_123',
                'environment' => 'sandbox',
                'mode' => 'overpayment',
            ]));
        });
    }
    // run() must traverse page 1 (100) AND page 2 (5) -> all 105 scheduled past now
    $adapter3->run(200);
    assertSameValue(0, count($store3->listDue(new DateTimeImmutable('2026-10-28T00:00:00Z'), 100, null)->items()), 'RefundAdapter::run() must process past page 1 via cursor.');
}

// ── Bug #26: Reconciler notifies customer & paginates past 50 rows ──────────

function test_magento_audit_bug26_reconciler_notifies_and_paginates_past_50()
{
    $gateway = new FakeOrderGateway();
    $row = paymos_m2_snapshot();
    $invoice = [
        'invoice_id' => $row['paymos_invoice_id'],
        'project_id' => $row['project_id'],
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => $row['external_order_id'], 'amount' => $row['amount'], 'currency' => $row['currency']],
    ];
    $reconciler = paymos_m2_reconciler(['gateway' => $gateway, 'invoice' => $invoice]);
    assertSameValue(1, $reconciler->run(), 'Reconciler applies paid invoice.');
    assertTrueValue($gateway->opsOfType('invoice')[0]['notify'], 'Cron-recovered payment MUST notify the customer with invoice email.');

    // Pagination past 50 rows
    $rows = [];
    for ($i = 1; $i <= 55; $i++) {
        $rows[] = paymos_m2_snapshot([
            'entity_id' => $i,
            'order_id' => 42,
            'external_order_id' => '100000042-' . $i,
            'paymos_invoice_id' => 'inv_' . $i,
            'renew_count' => $i,
        ]);
    }
    $paginatedRepo = new class($rows) implements \Paymos\Payment\Service\SnapshotRepositoryInterface {
        public $rows;
        public $pagesRequested = 0;
        public function __construct(array $rows) { $this->rows = $rows; }
        public function synchronized(int $orderId, callable $action) { return $action(); }
        public function assertLocked(int $orderId): void {}
        public function save(array $row) {}
        public function findByExternalOrderId(string $ext) {
            foreach ($this->rows as $r) { if ($r['external_order_id'] === $ext) { return $r; } }
            return null;
        }
        public function findByOrderId(int $orderId) { return $this->rows[0] ?? null; }
        public function updateStatus(string $id, string $st) {}
        public function findUnpaidRecent(int $limit, int $createdAfterUnix) { return array_slice($this->rows, 0, $limit); }
        public function findUnpaidRecentPage(int $limit, int $createdAfterUnix, int $lastEntityId = 0): array {
            $this->pagesRequested++;
            $filtered = array_values(array_filter($this->rows, static function ($r) use ($lastEntityId) { return $r['entity_id'] > $lastEntityId; }));
            return array_slice($filtered, 0, $limit);
        }
    };
    $clientCalls = 0;
    $reconcilerPaged = new Reconciler(
        Config::fromArray(paymos_m2_generated_config()),
        $paginatedRepo,
        new OrderMapper(new FakeOrderGateway(), paymos_m2_settings()),
        static function () use (&$clientCalls) {
            $clientCalls++;
            return new FakeClient(new FakeInvoices([], ['invoice_id' => 'mismatch', 'is_test' => true, 'status' => 'awaiting_payment']));
        }
    );
    $reconcilerPaged->run();
    assertSameValue(2, $paginatedRepo->pagesRequested, 'Reconciler must fetch page 2 when >50 rows exist.');
    assertSameValue(55, $clientCalls, 'All 55 rows across both pages must be checked.');
}

// ── Bug #27: Callback catches config failure, returns Raw + no-store, Proxy ─

function test_magento_audit_bug27_callback_safe_bootstrap_raw_result_and_proxy()
{
    $di = simplexml_load_file(PAYMOS_M2_MODULE_DIR . 'etc/di.xml');
    $arg = (string) $di->xpath('//type[@name="Paymos\Payment\Controller\Payment\Callback"]//argument[@name="refunds"]')[0];
    assertSameValue('Paymos\Payment\Service\RefundAdapter\Proxy', $arg, 'Callback must inject RefundAdapter\\Proxy lazily.');

    $request = new class extends \Magento\Framework\App\Request\Http {
        public function getContent() { return '{}'; }
        public function getHeader($name) { return ''; }
    };
    $brokenCreds = new class extends CredentialStore {
        public function __construct() {}
        public function loadCredentials(): array { throw new \RuntimeException('Key rotated'); }
    };
    $logged = [];
    $orderGateway = new class($logged) extends \Paymos\Payment\Service\MagentoOrderGateway {
        public $logged;
        public function __construct(&$logged) { $this->logged = &$logged; }
        public function logFailure(string $message, array $context = []): void { $this->logged[] = $message; }
    };
    $snapshots = new RedirectTestSnapshots(new InMemorySnapshotRepository());
    $eventStore = new EventStore(new ResourceConnection(new FakeDbConnection()));
    $clientFactory = new PaymosClientFactory(new GeneratedConfigProvider(new FakeCredentialStore()));

    $callback = new Callback(
        $request,
        new RawFactory(),
        new GeneratedConfigProvider($brokenCreds),
        $snapshots,
        $eventStore,
        $orderGateway,
        $clientFactory,
        paymos_m2_settings()
    );
    $raw = $callback->execute();
    assertTrueValue($raw instanceof \Magento\Framework\Controller\Result\Raw, 'Callback must return Result\\Raw.');
    assertSameValue(500, $raw->httpCode, 'Credential bootstrap failure must return plain-text 500.');
    assertSameValue('no-store', $raw->headers['Cache-Control'] ?? '', 'Callback response must set Cache-Control: no-store.');
    assertSameValue('Configuration error', $raw->contents, 'Plain-text body returned without HTML stack trace.');
    assertSameValue(1, count($logged), 'Failure must be logged.');
}

// ── Bug #28, #29, #30, #32: CI/packaging, composer/module.xml, Redirect no-leak, mediumtext & whitelist

function test_magento_audit_bug28_29_30_32_packaging_deps_sanitization_and_schema()
{
    // Bug #28: CI runs refund-panel.test.js
    $ci = (string) file_get_contents(dirname(__DIR__) . '/.github/workflows/ci.yml');
    assertContainsValue('node --test tests/refund-panel.test.js', $ci, 'CI workflow must run refund-panel.test.js.');

    // Bug #29: composer.json & module.xml dependencies
    $composer = json_decode((string) file_get_contents(PAYMOS_M2_MODULE_DIR . 'composer.json'), true);
    assertSameValue('>=103.0.7', $composer['require']['magento/framework'], 'magento/framework aligned to 2.4.7+.');
    assertTrueValue(isset($composer['require']['magento/module-backend']), 'magento/module-backend declared.');
    assertTrueValue(isset($composer['require']['monolog/monolog']), 'monolog/monolog declared.');
    $moduleXml = simplexml_load_file(PAYMOS_M2_MODULE_DIR . 'etc/module.xml');
    $seq = array_map(static function ($n) { return (string) $n['name']; }, $moduleXml->xpath('//sequence/module'));
    assertTrueValue(in_array('Magento_Backend', $seq, true), 'Magento_Backend must be in module.xml sequence.');

    // Bug #30: Redirect does not leak ApiException::detail() to storefront customer, and paymos.js uses fullScreenLoader + assign
    list($controller, $order, $messages) = paymos_m2_redirect([], static function () {
        throw \Paymos\Payment\Tests\paymos_m2_api_error(500, 'internal_db', 'SECRET_INTERNAL_STACK_DETAIL');
    });
    $controller->execute();
    assertFalseValue(strpos(implode(' ', $messages->errors), 'SECRET_INTERNAL_STACK_DETAIL') !== false, 'Storefront customer must never see raw ApiException::detail().');
    assertSameValue(['We could not start the crypto payment. Please choose another method.'], $messages->errors, 'Generic translated message shown on API error.');

    $paymosJs = (string) file_get_contents(PAYMOS_M2_MODULE_DIR . 'view/frontend/web/js/view/payment/method-renderer/paymos.js');
    assertContainsValue('fullScreenLoader.startLoader()', $paymosJs, 'paymos.js must start checkout loader before redirect.');
    assertContainsValue('window.location.assign(', $paymosJs, 'paymos.js must use window.location.assign instead of replace.');

    // Bug #32 & #23 & #26: db_schema.xml mediumtext + is_committed + status/created_at index + whitelist exact match
    $schema = simplexml_load_file(PAYMOS_M2_MODULE_DIR . 'etc/db_schema.xml');
    $whitelist = json_decode((string) file_get_contents(PAYMOS_M2_MODULE_DIR . 'etc/db_schema_whitelist.json'), true);
    $xsi = 'http://www.w3.org/2001/XMLSchema-instance';

    foreach ([
        ['paymos_refund_intent', 'payload'],
        ['paymos_refund_projection', 'result'],
        ['paymos_refund_observation', 'payload'],
    ] as [$tbl, $col]) {
        $nodes = $schema->xpath("//table[@name='{$tbl}']/column[@name='{$col}']");
        assertSameValue('mediumtext', (string) $nodes[0]->attributes($xsi)['type'], "{$tbl}.{$col} must be mediumtext.");
    }

    // Verify 100% of db_schema.xml tables, columns, constraints, and indexes are listed in db_schema_whitelist.json
    foreach ($schema->table as $table) {
        $tName = (string) $table['name'];
        assertTrueValue(isset($whitelist[$tName]), "Whitelist must contain table {$tName}.");
        foreach ($table->column as $col) {
            $cName = (string) $col['name'];
            assertTrueValue(!empty($whitelist[$tName]['column'][$cName]), "Whitelist must contain {$tName}.{$cName}.");
        }
        foreach ($table->constraint as $con) {
            $rId = (string) $con['referenceId'];
            assertTrueValue(!empty($whitelist[$tName]['constraint'][$rId]), "Whitelist must contain constraint {$tName}.{$rId}.");
        }
        foreach ($table->index as $idx) {
            $rId = (string) $idx['referenceId'];
            assertTrueValue(!empty($whitelist[$tName]['index'][$rId]), "Whitelist must contain index {$tName}.{$rId}.");
        }
    }
}

// ── Bug #33: EVERY PHP __() string exists in ALL 6 i18n/*.csv packs ─────────

function test_magento_audit_bug33_all_php_phrases_translated_in_all_locales()
{
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        PAYMOS_M2_MODULE_DIR,
        FilesystemIterator::SKIP_DOTS
    ));
    $keys = [];
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $src = (string) file_get_contents($file->getPathname());
        if (preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $src, $matches)) {
            foreach ($matches[1] as $phrase) {
                $keys[stripslashes($phrase)] = true;
            }
        }
        if (preg_match_all('/__\(\s*"((?:[^"\\\\]|\\\\.)*)"/', $src, $matches)) {
            foreach ($matches[1] as $phrase) {
                $keys[stripslashes($phrase)] = true;
            }
        }
    }

    assertTrueValue(count($keys) >= 40, 'Expected at least 40 PHP translation keys.');
    foreach (['en_US', 'ru_RU', 'de_DE', 'es_ES', 'tr_TR', 'zh_Hans_CN'] as $locale) {
        $rows = [];
        $handle = fopen(PAYMOS_M2_MODULE_DIR . 'i18n/' . $locale . '.csv', 'r');
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (isset($row[0], $row[1])) {
                $rows[$row[0]] = $row[1];
            }
        }
        fclose($handle);
        foreach (array_keys($keys) as $key) {
            assertTrueValue(
                isset($rows[$key]) && trim((string) $rows[$key]) !== '',
                "Locale {$locale} is missing translation for: {$key}"
            );
        }
    }
}
