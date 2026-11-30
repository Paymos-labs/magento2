<?php

declare(strict_types=1);

namespace Paymos\Payment\Block\Adminhtml\Refund;

use Magento\Framework\Escaper;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

/**
 * Shared CSP-safe HTML/JS renderer for the Paymos refunds panel, used both in
 * System Configuration (when the admin has Magento_Sales::creditmemo) and on
 * the dedicated paymos/refund/panel admin page for sales-only roles.
 */
class PanelRenderer
{
    public const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    public static function render(
        string $refundUrl,
        Escaper $escaper,
        ?SecureHtmlRenderer $secureRenderer = null
    ): string {
        $operationLabels = json_encode([
            'full' => (string) __('Check full refund'),
            'overpayment' => (string) __('Check overpayment refund'),
        ], self::JSON_FLAGS);
        $refundUrlJson = json_encode($refundUrl, self::JSON_FLAGS);
        $networkErrorJson = json_encode(
            (string) __('The request did not finish. Reload the page and load the order again to check the refund status.'),
            self::JSON_FLAGS
        );

        $html = '<fieldset id="paymos-refunds"><legend>' . $escaper->escapeHtml((string) __('Paymos refunds')) . '</legend>'
            . '<label for="paymos-refund-order">' . $escaper->escapeHtml((string) __('Order ID from the order page URL')) . '</label> '
            . '<input id="paymos-refund-order" type="number" min="1" />'
            . '<button type="button" id="paymos-refund-panel">' . $escaper->escapeHtml((string) __('Load order')) . '</button>'
            . '<button type="button" id="paymos-refund-over" disabled>' . $escaper->escapeHtml((string) __('Refund overpayment')) . '</button>'
            . '<p><output id="paymos-refund-order-summary" aria-live="polite"></output></p>'
            . '<pre id="paymos-refund-state"></pre><div id="paymos-refund-operations"></div></fieldset>';

        $script = '(function(){var order=document.getElementById("paymos-refund-order"),'
            . 'load=document.getElementById("paymos-refund-panel"),over=document.getElementById("paymos-refund-over"),'
            . 'state=document.getElementById("paymos-refund-state"),ops=document.getElementById("paymos-refund-operations"),'
            . 'identity=document.getElementById("paymos-refund-order-summary"),token="",loaded=null,generation=0,busy=false,buttons=[],labels=' . $operationLabels . ';'
            . 'if(!order||!load||!over||!state||!ops||!identity)return;'
            . 'function matches(){return loaded&&String(loaded.order_id)===order.value;}'
            . 'function sync(){over.disabled=busy||!matches()||!token||!loaded.can_overpayment;buttons.forEach(function(b){b.disabled=busy||!matches();});}'
            . 'function invalidate(){generation++;loaded=null;token="";over.disabled=true;ops.textContent="";buttons=[];identity.textContent="";state.textContent="";}'
            . 'function post(action,key){if(busy)return;var id;if(action==="panel"){invalidate();id=order.value;}'
            . 'else{if(!matches()){invalidate();return;}id=String(loaded.order_id);token="";}'
            . 'if(!/^[1-9][0-9]*$/.test(id))return;var version=generation;busy=true;sync();load.disabled=true;var d=new URLSearchParams();'
            . 'd.set("form_key",window.FORM_KEY);d.set("order_id",id);d.set("action",action);if(key)d.set("request_token",key);'
            . 'return fetch(' . $refundUrlJson . ',{method:"POST",credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"},body:d})'
            . '.then(function(r){return r.json();})'
            . '.then(function(x){if(x&&x.ajaxExpired&&x.ajaxRedirect){location.href=x.ajaxRedirect;return;}'
            . 'if(version!==generation||order.value!==id)return;state.textContent=JSON.stringify(x,null,2);if(x.error)return;'
            . 'if(action==="panel"){if(String(x.order_id)!==id||!x.order_increment_id||!x.order_amount||!x.order_currency)return;'
            . 'loaded=x;token=x.request_token;identity.textContent="#"+x.order_increment_id+" · "+x.order_amount+" "+x.order_currency;'
            . '(x.operations||[]).forEach(function(o){var b=document.createElement("button");b.type="button";b.textContent=(labels[o.mode]||o.mode)+" "+o.operation_id;'
            . 'b.onclick=function(){post("resume",o.request_token);};buttons.push(b);ops.appendChild(b);});}})'
            . '.catch(function(){if(version===generation&&order.value===id)state.textContent=' . $networkErrorJson . ';})'
            . '.then(function(){busy=false;load.disabled=false;sync();});}'
            . 'load.onclick=function(){post("panel");};over.onclick=function(){post("overpayment",token);};'
            . 'order.oninput=invalidate;order.onchange=invalidate;'
            . 'order.onkeydown=function(e){if(e&&(e.key==="Enter"||e.keyCode===13)){e.preventDefault();post("panel");}};'
            . 'var selected=new URLSearchParams(location.search).get("paymos_order_id");if(selected&&/^[1-9][0-9]*$/.test(selected)){order.value=selected;post("panel");}})();';

        if ($secureRenderer !== null) {
            return $html . $secureRenderer->renderTag('script', [], $script, false);
        }

        return $html . '<script>' . $script . '</script>';
    }
}
