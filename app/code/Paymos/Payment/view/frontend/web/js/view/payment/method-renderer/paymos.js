/**
 * Paymos checkout method renderer.
 *
 * Extends the default payment component but suppresses Magento's own success
 * redirect (redirectAfterPlaceOrder = false) and, after the order is placed,
 * sends the customer to the Paymos redirect controller — which creates the
 * invoice and forwards to the hosted checkout. Without this the order would be
 * placed and the buyer would land on the default success page instead of paying.
 */
define([
    'Magento_Checkout/js/view/payment/default',
    'Magento_Checkout/js/model/full-screen-loader'
], function (Component, fullScreenLoader) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Paymos_Payment/payment/paymos',
            redirectAfterPlaceOrder: false
        },

        /**
         * @returns {String}
         */
        getTitle: function () {
            var config = window.checkoutConfig && window.checkoutConfig.payment && window.checkoutConfig.payment.paymos;

            return (config && config.title) || this._super();
        },

        /**
         * Redirect to the Paymos hosted checkout after the order is placed.
         */
        afterPlaceOrder: function () {
            fullScreenLoader.startLoader();
            window.location.assign(window.checkoutConfig.payment.paymos.redirectUrl);
        }
    });
});
