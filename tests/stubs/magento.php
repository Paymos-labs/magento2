<?php

declare(strict_types=1);

/**
 * Minimal Magento framework stubs — only the symbols the crypto-critical Service
 * classes touch when run outside a Magento install (EventStore's
 * ResourceConnection + two DB exception types). NOT a Magento emulation; the
 * Magento-glue classes (MagentoOrderGateway, InvoiceSnapshotRepository) are
 * intentionally NOT exercised by the unit tests. The checkout Redirect
 * controller is, through the bare result/session/order/message types at the
 * end of this file: what the buyer is told after a failed start is decided there.
 */

namespace Magento\Framework\Exception {
    if (!class_exists(AlreadyExistsException::class)) {
        class AlreadyExistsException extends \Exception
        {
        }
    }
}

namespace Magento\Framework\DB\Adapter {
    if (!class_exists(DuplicateException::class)) {
        class DuplicateException extends \Exception
        {
        }
    }
}

namespace Magento\Framework\App {
    if (!class_exists(ResourceConnection::class)) {
        /**
         * In-memory stand-in for ResourceConnection backed by a single fake
         * adapter (see \Paymos\Payment\Tests\FakeDbConnection).
         */
        class ResourceConnection
        {
            /** @var \Paymos\Payment\Tests\FakeDbConnection */
            private $connection;

            public function __construct(?\Paymos\Payment\Tests\FakeDbConnection $connection = null)
            {
                $this->connection = $connection ?: new \Paymos\Payment\Tests\FakeDbConnection();
            }

            public function getConnection($resourceName = 'default')
            {
                return $this->connection;
            }

            public function getTableName($tableName, $connectionName = 'default')
            {
                return (string) $tableName;
            }
        }
    }
}

namespace Magento\Store\Model {
    if (!class_exists(ScopeInterface::class)) {
        class ScopeInterface
        {
            const SCOPE_STORE = 'store';
            const SCOPE_WEBSITES = 'websites';
        }
    }
}

namespace Magento\Framework\App\Config {
    if (!interface_exists(ScopeConfigInterface::class)) {
        interface ScopeConfigInterface
        {
            /**
             * @param string $path
             * @param string|null $scope
             * @param int|string|null $scopeId
             * @return mixed
             */
            public function getValue($path, $scope = null, $scopeId = null);

            /**
             * @param string $path
             * @param string|null $scope
             * @param int|string|null $scopeId
             * @return bool
             */
            public function isSetFlag($path, $scope = null, $scopeId = null);
        }
    }
    if (!interface_exists(ReinitableConfigInterface::class)) {
        interface ReinitableConfigInterface extends ScopeConfigInterface
        {
            public function reinit();
        }
    }
}

namespace Magento\Framework {
    if (!class_exists(Phrase::class)) {
        /**
         * Minimal Phrase: stringifiable, with %1..%n positional substitution.
         */
        class Phrase
        {
            /** @var string */
            private $text;

            /** @var array<int, mixed> */
            private $arguments;

            /**
             * @param string $text
             * @param array<int, mixed> $arguments
             */
            public function __construct($text, array $arguments = [])
            {
                $this->text = (string) $text;
                $this->arguments = $arguments;
            }

            public function __toString()
            {
                $out = $this->text;
                foreach ($this->arguments as $i => $argument) {
                    $out = str_replace('%' . ($i + 1), (string) $argument, $out);
                }

                return $out;
            }

            public function render()
            {
                return $this->__toString();
            }
        }
    }
}

namespace {
    if (!function_exists('__')) {
        /**
         * @param string $text
         * @return \Magento\Framework\Phrase
         */
        function __($text)
        {
            return new \Magento\Framework\Phrase($text, array_slice(func_get_args(), 1));
        }
    }
}

namespace Magento\Framework\Url {
    if (!class_exists(Url::class)) {
        class Url
        {
            /** @var string */
            private $base;

            public function __construct($base = 'https://store.example/')
            {
                $this->base = rtrim((string) $base, '/') . '/';
            }

            public function getBaseUrl()
            {
                return $this->base;
            }

            public function getUrl($path = '')
            {
                return $this->base . ltrim((string) $path, '/');
            }
        }
    }
}

namespace Magento\Framework {
    if (!class_exists(Escaper::class)) {
        class Escaper
        {
            public function escapeHtml($data, $allowedTags = null)
            {
                return htmlspecialchars((string) $data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
            }

            public function escapeUrl($string)
            {
                return htmlspecialchars((string) $string, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
            }
        }
    }
}

namespace Magento\Framework\View\Helper {
    if (!class_exists(SecureHtmlRenderer::class)) {
        class SecureHtmlRenderer
        {
            /** @var string */
            public $nonce = 'test-csp-nonce';

            public function renderTag(string $tagName, array $attributes, ?string $content = null, bool $textContent = true): string
            {
                $attrs = '';
                foreach ($attributes as $k => $v) {
                    $attrs .= ' ' . htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8') . '="' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '"';
                }
                if (in_array(strtolower($tagName), ['script', 'style'], true) && $this->nonce !== '') {
                    $attrs .= ' nonce="' . htmlspecialchars($this->nonce, ENT_QUOTES, 'UTF-8') . '"';
                }
                if ($content === null) {
                    return '<' . $tagName . $attrs . '/>';
                }
                $body = $textContent ? htmlspecialchars($content, ENT_QUOTES, 'UTF-8') : $content;
                return '<' . $tagName . $attrs . '>' . $body . '</' . $tagName . '>';
            }
        }
    }
}

namespace Magento\Backend\Block\Template {
    if (!class_exists(Context::class)) {
        class Context
        {
            /** @var \Magento\Framework\Url\Url */
            public $urlBuilder;
            /** @var \Magento\Framework\Escaper */
            public $escaper;
            /** @var object|null */
            public $storeManager;
            /** @var object|null */
            public $authorization;
            /** @var object|null */
            public $request;

            public function __construct($urlBuilder = null, $storeManager = null, $authorization = null, $request = null, $escaper = null)
            {
                $this->urlBuilder = $urlBuilder ?: new \Magento\Framework\Url\Url();
                $this->storeManager = $storeManager;
                $this->authorization = $authorization;
                $this->request = $request;
                $this->escaper = $escaper ?: new \Magento\Framework\Escaper();
            }

            public function getUrlBuilder()
            {
                return $this->urlBuilder;
            }

            public function getEscaper()
            {
                return $this->escaper;
            }

            public function getStoreManager()
            {
                return $this->storeManager;
            }

            public function getAuthorization()
            {
                return $this->authorization;
            }

            public function getRequest()
            {
                return $this->request;
            }
        }
    }
}

namespace Magento\Backend\Block {
    if (!class_exists(Template::class)) {
        class Template
        {
            /** @var \Magento\Backend\Block\Template\Context */
            protected $context;
            /** @var \Magento\Framework\Url\Url */
            protected $_urlBuilder;
            /** @var object|null */
            protected $_authorization;
            /** @var object|null */
            protected $_request;
            /** @var array<string, mixed> */
            protected $data = [];

            public function __construct($context, array $data = [])
            {
                $this->context = $context;
                $this->_urlBuilder = $context->getUrlBuilder();
                $this->_authorization = $context->getAuthorization();
                $this->_request = $context->getRequest();
                $this->data = $data;
            }

            public function getRequest()
            {
                return $this->_request;
            }

            public function getUrl($path = '', array $params = [])
            {
                return $this->_urlBuilder->getUrl($path);
            }

            public function toHtml()
            {
                return $this->_toHtml();
            }

            protected function _toHtml(): string
            {
                return '';
            }
        }
    }
}

namespace Magento\Framework\Data\Form\Element {
    if (!class_exists(AbstractElement::class)) {
        class AbstractElement
        {
        }
    }
}

namespace Magento\Config\Block\System\Config\Form {
    if (!class_exists(Field::class)) {
        class Field
        {
            /** @var \Magento\Backend\Block\Template\Context */
            protected $context;

            /** @var \Magento\Framework\Url\Url */
            protected $_urlBuilder;

            /** @var object|null */
            protected $_authorization;

            /** @var object|null */
            protected $_request;

            /** @var array<string, mixed> */
            protected $data = [];

            /**
             * @param \Magento\Backend\Block\Template\Context $context
             * @param array<string, mixed> $data
             */
            public function __construct($context, array $data = [])
            {
                $this->context = $context;
                $this->_urlBuilder = $context->getUrlBuilder();
                $this->_authorization = $context->getAuthorization();
                $this->_request = $context->getRequest();
                $this->data = $data;
            }

            public function getRequest()
            {
                return $this->_request;
            }

            protected function escapeHtml($value)
            {
                return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
            }

            public function getUrl($path = '')
            {
                return $this->_urlBuilder->getUrl($path);
            }

            protected function _getElementHtml(\Magento\Framework\Data\Form\Element\AbstractElement $element): string
            {
                return '';
            }
        }
    }
}

namespace Magento\Checkout\Model {
    if (!interface_exists(ConfigProviderInterface::class)) {
        interface ConfigProviderInterface
        {
        }
    }
}

namespace Magento\Backend\App\Action {
    if (!class_exists(Context::class)) {
        class Context
        {
            /** @var object|null */
            public $request;

            public function __construct($request = null)
            {
                $this->request = $request;
            }

            public function getRequest()
            {
                return $this->request;
            }
        }
    }
}

namespace Magento\Backend\App {
    if (!class_exists(Action::class)) {
        class Action
        {
            /** @var object|null */
            protected $_request;

            public function __construct($context = null)
            {
                if (is_object($context) && method_exists($context, 'getRequest')) {
                    $this->_request = $context->getRequest();
                }
            }

            public function getRequest()
            {
                return $this->_request;
            }
        }
    }
}

namespace Magento\Framework\App\Action {
    if (!interface_exists(HttpPostActionInterface::class)) {
        interface HttpPostActionInterface
        {
        }
    }
    if (!interface_exists(HttpGetActionInterface::class)) {
        interface HttpGetActionInterface
        {
        }
    }
}

namespace Magento\Framework\App {
    if (!interface_exists(CsrfAwareActionInterface::class)) {
        interface CsrfAwareActionInterface
        {
        }
    }
    if (!class_exists(Request\Http::class) && !class_exists('Magento\Framework\App\Request\Http')) {
        // placeholder replaced below
    }
}

namespace Magento\Framework\App\Request {
    if (!class_exists(Http::class)) {
        class Http
        {
        }
    }
    if (!class_exists(InvalidRequestException::class)) {
        class InvalidRequestException extends \Exception
        {
        }
    }
}

namespace Magento\Framework\App\Response {
    if (!class_exists(Http::class)) {
        class Http
        {
            public function setHttpResponseCode($code) { return $this; }
            public function setHeader($name, $value, $replace = true) { return $this; }
            public function setBody($body) { return $this; }
        }
    }
}

namespace Magento\Framework\Data {
    if (!interface_exists(OptionSourceInterface::class)) {
        interface OptionSourceInterface
        {
        }
    }
}

namespace Magento\Framework\DB {
    if (!class_exists(Transaction::class)) {
        class Transaction
        {
        }
    }
    if (!class_exists(TransactionFactory::class)) {
        class TransactionFactory
        {
            public function create()
            {
                return new Transaction();
            }
        }
    }
}

namespace Magento\Framework\Logger\Handler {
    if (!class_exists(Base::class)) {
        class Base
        {
        }
    }
}

namespace Magento\Payment\Gateway {
    if (!interface_exists(CommandInterface::class)) {
        interface CommandInterface
        {
        }
    }
}

namespace Magento\Payment\Gateway\Config {
    if (!class_exists(Config::class)) {
        class Config
        {
            /** @var \Magento\Framework\App\Config\ScopeConfigInterface|null */
            private $scopeConfig;
            /** @var string|null */
            private $methodCode;
            /** @var string */
            private $pathPattern;

            const DEFAULT_PATH_PATTERN = 'payment/%s/%s';

            public function __construct(
                ?\Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig = null,
                $methodCode = null,
                $pathPattern = self::DEFAULT_PATH_PATTERN
            ) {
                $this->scopeConfig = $scopeConfig;
                $this->methodCode = $methodCode;
                $this->pathPattern = (string) $pathPattern;
            }

            public function getValue($field, $storeId = null)
            {
                if ($this->methodCode === null || $this->scopeConfig === null) {
                    return null;
                }
                return $this->scopeConfig->getValue(
                    sprintf($this->pathPattern, $this->methodCode, $field),
                    \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                    $storeId
                );
            }
        }
    }
}

namespace Magento\Payment\Gateway\Validator {
    if (!interface_exists(ResultInterface::class)) {
        interface ResultInterface
        {
            public function isValid();
            public function getFailsDescription();
        }
    }
    if (!class_exists(Result::class)) {
        class Result implements ResultInterface
        {
            private $isValid;
            private $failsDescription;

            public function __construct(bool $isValid, array $failsDescription = [])
            {
                $this->isValid = $isValid;
                $this->failsDescription = $failsDescription;
            }

            public function isValid()
            {
                return $this->isValid;
            }

            public function getFailsDescription()
            {
                return $this->failsDescription;
            }
        }
    }
    if (!class_exists(ResultInterfaceFactory::class)) {
        class ResultInterfaceFactory
        {
            public function create(array $data = []): ResultInterface
            {
                return new Result(
                    (bool) ($data['isValid'] ?? false),
                    is_array($data['failsDescription'] ?? null) ? $data['failsDescription'] : []
                );
            }
        }
    }
    if (!class_exists(AbstractValidator::class)) {
        abstract class AbstractValidator
        {
            private $resultFactory;

            public function __construct(ResultInterfaceFactory $resultFactory)
            {
                $this->resultFactory = $resultFactory;
            }

            protected function createResult($isValid, array $fails = [], array $errorCodes = []): ResultInterface
            {
                return $this->resultFactory->create([
                    'isValid' => (bool) $isValid,
                    'failsDescription' => $fails,
                    'errorCodes' => $errorCodes,
                ]);
            }
        }
    }
}

namespace Magento\Payment\Gateway\Helper {
    if (!class_exists(SubjectReader::class)) {
        class SubjectReader
        {
        }
    }
}

namespace Magento\Sales\Api {
    if (!interface_exists(OrderRepositoryInterface::class)) {
        interface OrderRepositoryInterface
        {
        }
    }
}

namespace Magento\Framework\App\Config\Storage {
    if (!interface_exists(WriterInterface::class)) {
        interface WriterInterface
        {
        }
    }
}

namespace Magento\Framework\App\Cache {
    if (!class_exists(Type::class)) {
        class Type
        {
        }
    }
}

namespace Magento\Framework\App\Cache\Type {
    if (!class_exists(Config::class)) {
        class Config extends \Magento\Framework\App\Cache\Type
        {
            const TYPE_IDENTIFIER = 'config';
        }
    }
}

namespace Magento\Framework\Encryption {
    if (!interface_exists(EncryptorInterface::class)) {
        interface EncryptorInterface
        {
        }
    }
}

namespace Magento\Framework\Exception {
    if (!class_exists(NoSuchEntityException::class)) {
        class NoSuchEntityException extends \Exception
        {
        }
    }
}

namespace Magento\Framework {
    if (!interface_exists(UrlInterface::class)) {
        interface UrlInterface
        {
            const URL_TYPE_LINK = 'link';
        }
    }
}

namespace Magento\Framework\Locale {
    if (!interface_exists(FormatInterface::class)) {
        interface FormatInterface
        {
            public function getPriceFormat($localeCode = null, $currencyCode = null);
            public function getNumber($value);
        }
    }
}

namespace Magento\Framework\Data\Form\FormKey {
    if (!class_exists(Validator::class)) {
        class Validator
        {
            public function validate($request)
            {
                return true;
            }
        }
    }
}

namespace Magento\Framework\App\Cache {
    if (!interface_exists(TypeListInterface::class)) {
        interface TypeListInterface
        {
            public function cleanType($typeCode);
        }
    }
}

namespace Magento\Framework\View\Result {
    if (!class_exists(PageFactory::class)) {
        class PageFactory
        {
            public function create()
            {
                return new class {
                    public $titles = [];
                    public function getConfig() { return $this; }
                    public function getTitle() { return $this; }
                    public function prepend($title) { $this->titles[] = (string) $title; return $this; }
                };
            }
        }
    }
}

namespace Magento\Framework\Component {
    if (!class_exists(ComponentRegistrar::class)) {
        class ComponentRegistrar
        {
            const MODULE = 'module';

            public static function register($type, $name, $path)
            {
            }
        }
    }
}

namespace Magento\Store\Model {
    if (!class_exists(StoreManagerInterface::class) && !interface_exists(StoreManagerInterface::class)) {
        interface StoreManagerInterface
        {
        }
    }
}

namespace Magento\Checkout\Model\Session {
    if (!class_exists(Session::class)) {
        class Session
        {
        }
    }
}

namespace Monolog {
    if (!class_exists(Logger::class)) {
        class Logger
        {
            public function info($message, array $context = array()) {}
            public function warning($message, array $context = array()) {}
        }
    }
}

namespace Magento\Framework\Controller\Result {
    if (!class_exists(Redirect::class)) {
        class Redirect
        {
            /** @var string */
            public $path = '';

            /** @var string */
            public $url = '';

            public function setPath($path, array $params = array())
            {
                $this->path = (string) $path;
                return $this;
            }

            public function setUrl($url)
            {
                $this->url = (string) $url;
                return $this;
            }
        }
    }
    if (!class_exists(Raw::class)) {
        class Raw
        {
            public $httpCode = 200;
            public $headers = [];
            public $contents = '';

            public function setHttpResponseCode($code)
            {
                $this->httpCode = (int) $code;
                return $this;
            }

            public function setHeader($name, $value, $replace = false)
            {
                $this->headers[$name] = (string) $value;
                return $this;
            }

            public function setContents($contents)
            {
                $this->contents = (string) $contents;
                return $this;
            }
        }
    }
    if (!class_exists(RawFactory::class)) {
        class RawFactory
        {
            public function create()
            {
                return new Raw();
            }
        }
    }
    if (!class_exists(Json::class)) {
        class Json
        {
            public $httpCode = 200;
            public $data = null;

            public function setHttpResponseCode($code)
            {
                $this->httpCode = (int) $code;
                return $this;
            }

            public function setData($data)
            {
                $this->data = $data;
                return $this;
            }
        }
    }
    if (!class_exists(JsonFactory::class)) {
        class JsonFactory
        {
            public function create()
            {
                return new Json();
            }
        }
    }
}

namespace Magento\Framework\Controller {
    if (!class_exists(ResultFactory::class)) {
        class ResultFactory
        {
            const TYPE_REDIRECT = 'redirect';

            public function create($type, array $arguments = array())
            {
                return new Result\Redirect();
            }
        }
    }
}

namespace Magento\Framework\Message {
    if (!interface_exists(ManagerInterface::class)) {
        interface ManagerInterface
        {
            public function addErrorMessage($message, $group = null);
        }
    }
}

namespace Magento\Checkout\Model {
    if (!class_exists(Session::class)) {
        class Session
        {
            public function getLastRealOrder()
            {
                return null;
            }

            public function restoreQuote()
            {
                return false;
            }
        }
    }
}

namespace Magento\Sales\Model {
    if (!class_exists(Order::class)) {
        class Order
        {
            const STATE_NEW = 'new';
            const STATE_PENDING_PAYMENT = 'pending_payment';
            const STATE_PAYMENT_REVIEW = 'payment_review';
            const STATE_PROCESSING = 'processing';
            const STATE_COMPLETE = 'complete';
            const STATE_CLOSED = 'closed';
            const STATE_CANCELED = 'canceled';
        }
    }
    if (!class_exists(OrderFactory::class)) {
        class OrderFactory
        {
            public function create()
            {
                return new Order();
            }
        }
    }
}

namespace Magento\Sales\Model\Order\Payment {
    if (!class_exists(Transaction::class)) {
        class Transaction
        {
            const TYPE_CAPTURE = 'capture';
        }
    }
}

namespace Magento\Sales\Model\ResourceModel {
    if (!class_exists(Order::class)) {
        class Order
        {
            public function load($object, $value, $field = null)
            {
                return $this;
            }

            public function save($object)
            {
                return $this;
            }
        }
    }
}

namespace Magento\Sales\Model\ResourceModel\Order {
    if (!class_exists(Invoice::class)) {
        class Invoice
        {
            public function load($object, $value, $field = null)
            {
                return $this;
            }
        }
    }
}

namespace Magento\Sales\Model\ResourceModel\Order\Status {
    if (!class_exists(CollectionFactory::class)) {
        class CollectionFactory
        {
            public function create()
            {
                return new class {
                    public function joinStates() { return []; }
                };
            }
        }
    }
}

namespace Magento\Sales\Api {
    if (!interface_exists(OrderStatusHistoryRepositoryInterface::class)) {
        interface OrderStatusHistoryRepositoryInterface
        {
            public function save($entity);
        }
    }
}
