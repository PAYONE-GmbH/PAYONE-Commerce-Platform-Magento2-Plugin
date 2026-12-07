/**
 * PAYONE Commerce Platform Magento 2 Connector
 *
 * Copyright (c) 2026 PAYONE GmbH
 *
 * This source file is subject to the MIT License that is bundled
 * with this package in the file LICENSE.
 *
 * @category  Payone
 * @package   Payone_CommercePlatform_Magento2_Plugin
 * @author    FATCHIP GmbH <support@fatchip.de>
 * @copyright 2026 PAYONE GmbH
 * @license   https://opensource.org/licenses/MIT MIT License
 * @link      https://www.payone.de
 */
define(
    [
        'jquery',
        'mage/translate',
        'Payone_CommercePlatform/js/paypal-sdk',
        'mage/cookies'
    ],
    function ($, $t, loadSdk) {
        'use strict';

        /**
         * PayPal Express with the PayPal JavaScript SDK (Block\Express\Button, template express/button.phtml)
         *
         * Click: payment intent with javaScriptSdkFlow (payone_cp/express/sdkStart) → PayPal popup with its PayPal
         * order id → after the approval to payone_cp/express/returned (addresses from PayPal, review page). If the SDK
         * can not be loaded the link to the redirect (payone_cp/express/start) is shown instead.
         *
         * Config: sdk (Model\PayPal\SdkConfig::getScriptConfig()), currency, sdkStartUrl, sdkApproveUrl, returnedUrl,
         * startUrl
         */
        return function (config, element) {
            var containerId = element.id,
                redirectUrl = null;

            /**
             * Shows the link to the redirect instead of the buttons
             */
            function showFallback(container) {
                $(container).siblings('.payone-cp-express-button').removeClass('payone-cp-express-hidden');
                $(container).addClass('payone-cp-express-hidden');
            }

            /**
             * Shows an error message above the button
             *
             * @param {HTMLElement} container
             * @param {string} message
             */
            function showError(container, message) {
                var $error = $(container).siblings('.payone-cp-express-error');

                $error.text(message || $t('PayPal Express could not be started. Please try again or choose another payment method.'));
                $error.removeClass('payone-cp-express-hidden');
            }

            /**
             * Creates the payment intent and returns the PayPal order id for the popup
             *
             * @param {HTMLElement} container
             * @returns {Promise<string>}
             */
            function createOrder(container) {
                redirectUrl = null;
                $(container).siblings('.payone-cp-express-error').addClass('payone-cp-express-hidden');

                return new Promise(function (resolve, reject) {
                    $.ajax({
                        url: config.sdkStartUrl,
                        type: 'POST',
                        dataType: 'json',
                        data: {form_key: $.mage.cookies.get('form_key')}
                    }).done(function (response) {
                        if (response && response.orderId) {
                            resolve(response.orderId);
                            return;
                        }
                        redirectUrl = response && response.redirectUrl ? response.redirectUrl : config.startUrl;
                        reject(new Error('No PayPal order id'));
                    }).fail(function (xhr) {
                        showError(container, xhr.responseJSON && xhr.responseJSON.error);
                        reject(new Error('PayPal Express could not be started'));
                    });
                });
            }

            /**
             * Takes the PayPal data of the payment intent into the quote and continues to review/address page
             *
             * @returns {Promise}
             */
            function approve() {
                return new Promise(function (resolve) {
                    $.ajax({
                        url: config.sdkApproveUrl,
                        type: 'POST',
                        dataType: 'json',
                        data: {form_key: $.mage.cookies.get('form_key')}
                    }).always(function (response, status) {
                        var data = status === 'success' ? response : response.responseJSON,
                            fallback = config.returnedUrl + (config.returnedUrl.indexOf('?') === -1 ? '?' : '&')
                                + 'approved=1';

                        window.location.assign(data && data.redirectUrl ? data.redirectUrl : fallback);
                        resolve();
                    });
                });
            }

            /**
             * Renders the PayPal buttons into the container if it exists and is still empty
             *
             * The minicart content can be rendered again by Knockout, so the container is looked up by its id.
             */
            function render() {
                var container = document.getElementById(containerId);

                // marked at once: render() can be called again (minicart opened) before the buttons are rendered
                if (!container || container.childElementCount > 0 || container.dataset.payoneCpRendering) {
                    return;
                }
                container.dataset.payoneCpRendering = '1';
                loadSdk(config.sdk, config.currency).then(function (paypal) {
                    return paypal.Buttons({
                        // label checkout: the payment is completed on the review page of the shop, not in the popup (commit=false)
                        style: {layout: 'vertical', color: 'gold', shape: 'rect', label: 'checkout'},
                        createOrder: function () {
                            return createOrder(container);
                        },
                        onApprove: function () {
                            // GetPaymentIntent while the PayPal flow is still running (Controller\Express\SdkApprove)
                            return approve();
                        },
                        onError: function () {
                            if (redirectUrl) {
                                window.location.assign(redirectUrl);
                            }
                        }
                    }).render(container);
                }).catch(function () {
                    // SDK not available (blocked, wrong merchant ID): PayPal Express with the redirect
                    showFallback(container);
                });
            }

            render();
            $(document).on('dropdowndialogopen', '[data-block="minicart"]', render);
        };
    }
);
