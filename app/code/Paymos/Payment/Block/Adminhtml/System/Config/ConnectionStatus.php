<?php

declare(strict_types=1);

namespace Paymos\Payment\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\StoreManagerInterface;
use Paymos\Payment\Block\Adminhtml\Refund\PanelRenderer;
use Paymos\Payment\Service\GeneratedConfigProvider;
use Paymos\Payment\Service\Settings;

/**
 * Read-only diagnostics row in the admin payment config: shows whether the
 * encrypted credential set is present for the selected mode, the masked API
 * key, the project id and the storefront webhook URL.
 */
class ConnectionStatus extends Field
{
    /** @var GeneratedConfigProvider */
    private $configProvider;

    /** @var Settings */
    private $settings;

    /** @var SecureHtmlRenderer|null */
    private $secureRenderer;

    /** @var Escaper */
    private $escaper;

    /** @var StoreManagerInterface|null */
    private $storeManager;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        GeneratedConfigProvider $configProvider,
        Settings $settings,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null,
        ?Escaper $escaper = null,
        ?StoreManagerInterface $storeManager = null
    ) {
        parent::__construct($context, $data);
        $this->configProvider = $configProvider;
        $this->settings = $settings;
        $this->secureRenderer = $secureRenderer;
        $this->escaper = $escaper ?: (method_exists($context, 'getEscaper') ? $context->getEscaper() : new Escaper());
        $this->storeManager = $storeManager ?: (method_exists($context, 'getStoreManager') ? $context->getStoreManager() : null);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $mode = $this->resolveMode();
        $webhookUrl = $this->resolveWebhookUrl();

        $configError = false;
        $env = null;
        try {
            $env = $this->configProvider->get()->environment($mode);
        } catch (\Throwable $e) {
            $configError = true;
        }

        if ($configError) {
            $rows = [
                (string) __('Status') => '<span class="paymos-status-error">'
                    . $this->escaper->escapeHtml((string) __('Credentials unreadable')) . '</span>',
                (string) __('Action') => $this->escaper->escapeHtml(
                    (string) __('Click Connect Paymos to reconnect and replace the unreadable credentials.')
                ),
                (string) __('Webhook URL') => '<code>' . $this->escaper->escapeHtml($webhookUrl) . '</code>',
            ];
        } elseif ($env !== null && $env->isConfigured()) {
            // Keys must be strings: __() returns a Phrase object, and an object
            // cannot be an array key — the page would fatal with an illegal
            // offset type before the merchant ever sees the Connect button.
            $rows = [
                (string) __('Status') => '<span class="paymos-status-connected">'
                    . $this->escaper->escapeHtml((string) __('Connected (%1)', $mode)) . '</span>',
                (string) __('API key') => '<code>' . $this->escaper->escapeHtml($env->maskedApiKey()) . '</code>',
                (string) __('Project') => '<code>' . $this->escaper->escapeHtml($env->projectId()) . '</code>',
                (string) __('Webhook URL') => '<code>' . $this->escaper->escapeHtml($webhookUrl) . '</code>',
            ];
        } else {
            $rows = [
                (string) __('Status') => '<span class="paymos-status-error">'
                    . $this->escaper->escapeHtml((string) __('Not configured')) . '</span>',
                (string) __('Action') => $this->escaper->escapeHtml(
                    (string) __('Click Connect Paymos and approve this store in your Paymos dashboard.')
                ),
                (string) __('Webhook URL') => '<code>' . $this->escaper->escapeHtml($webhookUrl) . '</code>',
            ];
        }

        $startUrl = $this->getUrl('paymos/connect/start');
        $pollUrl = $this->getUrl('paymos/connect/poll');

        $css = '.paymos-connection-status{line-height:1.8;}'
            . '.paymos-connection-actions{margin-top:10px;}'
            . '.paymos-status-connected{color:#1e7e34;font-weight:600;}'
            . '.paymos-status-error{color:#b30000;font-weight:600;}';
        $html = $this->renderStyle($css);
        $html .= '<div class="paymos-connection-status">';
        foreach ($rows as $label => $value) {
            $html .= '<div><strong>' . $this->escaper->escapeHtml($label) . ':</strong> ' . $value . '</div>';
        }
        $html .= '<div class="paymos-connection-actions"><button type="button" class="action-primary" id="paymos-connect-button"><span>'
            . $this->escaper->escapeHtml((string) __('Connect Paymos')) . '</span></button> <span id="paymos-connect-message"></span></div></div>';

        $startUrlJson = json_encode($startUrl, PanelRenderer::JSON_FLAGS);
        $pollUrlJson = json_encode($pollUrl, PanelRenderer::JSON_FLAGS);
        $connectScript = '(function(){var b=document.getElementById("paymos-connect-button"),m=document.getElementById("paymos-connect-message"),manual=false;if(!b)return;'
            . 'function p(u,r){var d="form_key="+encodeURIComponent(window.FORM_KEY);if(r)d+="&paymos_return_url="+encodeURIComponent(r);'
            . 'return fetch(u,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded","X-Requested-With":"XMLHttpRequest"},body:d})'
            . '.then(function(r2){return r2.json().then(function(data){if(data&&data.ajaxExpired&&data.ajaxRedirect){location.href=data.ajaxRedirect;throw new Error("Session expired");}return data;});});}'
            /* The tab is opened synchronously inside the click: browsers only honour
               window.open for a few seconds after the gesture, so opening it once the
               start request resolves is blocked on slow connections. No feature string —
               any feature string asks for a popup, which blockers reject far more often. */
            . 'b.onclick=function(){b.disabled=true;manual=false;m.textContent=" Starting…";'
            . 'var t=window.open("","_blank");if(t){try{t.opener=null;}catch(e){}}'
            . 'p(' . $startUrlJson . ',location.href).then(function(x){if(x.error)throw new Error(x.error);'
            . 'if(t&&!t.closed){t.location=x.verification_url;m.textContent=" Waiting for approval. Code: "+x.user_code;}'
            . 'else{manual=true;m.textContent="";var a=document.createElement("a");a.href=x.verification_url;a.target="_blank";a.rel="noopener noreferrer";a.textContent="Open the approval page";'
            . 'm.appendChild(document.createTextNode(" Your browser blocked the approval tab. "));m.appendChild(a);m.appendChild(document.createTextNode(" Code: "+x.user_code));}'
            . 'var i=Math.max(1,Number(x.interval||5))*1000;setTimeout(function q(){p(' . $pollUrlJson . ').then(function(y){if(y.error)throw new Error(y.error);if(y.status==="connected"){location.reload();return;}setTimeout(q,y.status==="slow_down"?i+5000:i);}).catch(function(e){if(!manual)m.textContent=" "+e.message;b.disabled=false;});},i);})'
            . '.catch(function(e){if(t&&!t.closed)t.close();m.textContent=" "+e.message;b.disabled=false;});};})();';
        $html .= $this->renderScript($connectScript);

        if ($this->canManageRefunds()) {
            $html .= PanelRenderer::render(
                $this->getUrl('paymos/refund/manage'),
                $this->escaper,
                $this->secureRenderer
            );
        }

        return $html;
    }

    private function resolveMode(): string
    {
        $request = method_exists($this, 'getRequest') ? $this->getRequest() : null;
        if (is_object($request) && method_exists($request, 'getParam')) {
            $store = $request->getParam('store');
            if ($store !== null && $store !== '') {
                return $this->settings->mode($store);
            }
            $website = $request->getParam('website');
            if ($website !== null && $website !== '') {
                return $this->settings->modeForWebsite($website);
            }
        }

        return $this->settings->mode();
    }

    private function resolveWebhookUrl(): string
    {
        if ($this->storeManager !== null && method_exists($this->storeManager, 'getDefaultStoreView')) {
            try {
                $defaultStore = $this->storeManager->getDefaultStoreView();
                if ($defaultStore !== null && method_exists($defaultStore, 'getBaseUrl')) {
                    $base = (string) $defaultStore->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
                    if ($base !== '') {
                        return rtrim($base, '/') . '/paymos/payment/callback';
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to URL builder below.
            }
        }

        return rtrim((string) $this->_urlBuilder->getBaseUrl(), '/') . '/paymos/payment/callback';
    }

    private function canManageRefunds(): bool
    {
        if (isset($this->_authorization) && is_object($this->_authorization)
            && method_exists($this->_authorization, 'isAllowed')) {
            return (bool) $this->_authorization->isAllowed('Magento_Sales::creditmemo');
        }

        return true;
    }

    private function renderScript(string $js): string
    {
        if ($this->secureRenderer !== null) {
            return $this->secureRenderer->renderTag('script', [], $js, false);
        }

        return '<script>' . $js . '</script>';
    }

    private function renderStyle(string $css): string
    {
        if ($this->secureRenderer !== null) {
            return $this->secureRenderer->renderTag('style', [], $css, false);
        }

        return '<style>' . $css . '</style>';
    }
}
