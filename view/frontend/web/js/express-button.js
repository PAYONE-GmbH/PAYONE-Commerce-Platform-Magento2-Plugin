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
         * Config: sdk (Model\PayPal\SdkConfig::getScriptConfig()), currency, sdkStartUrl, sdkShippingChangeUrl, returnedUrl,
         * startUrl
         */
        return function (config, element) {
            var containerId = element.id,
                approved = false;

            /**
             * Shows the link to the redirect instead of the buttons - only if the PayPal SDK cannot be used, never
             * after the customer approved in the popup
             */
            function showFallback(container) {
                if (approved) {
                    return;
                }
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
                        showError(container);
                        reject(new Error('No PayPal order id'));
                    }).fail(function (xhr) {
                        showError(container, xhr.responseJSON && xhr.responseJSON.error);
                        reject(new Error('PayPal Express could not be started'));
                    });
                });
            }

            /**
             * Delivery address changed in the popup: shipping costs and payment intent for the delivery country
             *
             * The shop takes the delivery country from GetPaymentIntent, not from the data of the PayPal SDK
             * (Controller\Express\SdkShippingChange). Rejected if the shop does not deliver there.
             *
             * @param {Object} data
             * @param {Object} actions
             * @returns {Promise}
             */
            function shippingAddressChange(data, actions) {
                return new Promise(function (resolve, reject) {
                    $.ajax({
                        url: config.sdkShippingChangeUrl,
                        type: 'POST',
                        dataType: 'json',
                        data: {form_key: $.mage.cookies.get('form_key')}
                    }).done(function () {
                        resolve();
                    }).fail(function () {
                        Promise.resolve(
                            actions.reject(data && data.errors ? data.errors.COUNTRY_ERROR : undefined)
                        ).then(resolve, reject);
                    });
                });
            }

            /**
             * Forwards to the return URL of the shop after the approval in the popup
             *
             * The payment is not completed at PayPal: Controller\Express\Returned reads the payment intent
             * (GetPaymentIntent) and the order is completed with the PAYONE API on the review page.
             * approved=1: approved in the popup, not cancelled. token/PayerID like PayPal's redirect back.
             *
             * @param {Object} data
             */
            function forward(data) {
                var params = {approved: 1};

                approved = true;

                if (data && data.orderID) {
                    params.token = data.orderID;
                }
                if (data && data.payerID) {
                    params.PayerID = data.payerID;
                }
                window.location.assign(
                    config.returnedUrl + (config.returnedUrl.indexOf('?') === -1 ? '?' : '&') + $.param(params)
                );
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
                        onShippingAddressChange: function (data, actions) {
                            return shippingAddressChange(data, actions);
                        },
                        onApprove: function (data) {
                            forward(data);
                        },
                        onError: function () {
                            // no redirect to PayPal: the error is shown at the buttons
                            showError(container);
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
