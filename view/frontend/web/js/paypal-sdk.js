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
define(['jquery'], function ($) {
    'use strict';

    var loaded = {};

    /**
     * Loads the PayPal JavaScript SDK once per page and configuration
     *
     * Parameters see Model\PayPal\SdkConfig::getScriptConfig(). Every configuration gets its own namespace
     * (data-namespace), so PayPal and PayPal Express can use different settings (e.g. "Pay Later") on one page.
     *
     * @param {Object} config
     * @param {string} currency
     * @returns {Promise} resolves with the PayPal namespace object
     */
    return function (config, currency) {
        var params = {
                'client-id': config.clientId,
                'merchant-id': config.merchantId,
                'currency': currency,
                'intent': config.intent,
                'locale': config.locale,
                'commit': config.commit === false ? 'false' : 'true',
                'vault': 'false',
                'components': 'buttons'
            },
            src,
            namespace;

        if (config.buyerCountry) {
            params['buyer-country'] = config.buyerCountry;
        }
        if (config.enableFunding) {
            params['enable-funding'] = config.enableFunding;
        }
        if (config.disableFunding) {
            params['disable-funding'] = config.disableFunding;
        }
        src = 'https://www.paypal.com/sdk/js?' + $.param(params);

        if (!loaded[src]) {
            namespace = 'payonePayPal' + Object.keys(loaded).length;
            loaded[src] = new Promise(function (resolve, reject) {
                var script = document.createElement('script');

                script.src = src;
                script.async = true;
                script.setAttribute('data-namespace', namespace);
                script.onload = function () {
                    if (window[namespace] && window[namespace].Buttons) {
                        resolve(window[namespace]);
                    } else {
                        delete loaded[src];
                        reject(new Error('PayPal SDK not available'));
                    }
                };
                script.onerror = function () {
                    delete loaded[src];
                    reject(new Error('PayPal SDK could not be loaded'));
                };
                document.head.appendChild(script);
            });
        }
        return loaded[src];
    };
});
