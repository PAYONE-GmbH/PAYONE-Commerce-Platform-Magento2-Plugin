<?php
/**
 * PAYONE Commerce Platform Magento 2 Connector
 *
 * Copyright (c) 2026 PAYONE GmbH
 *
 * This source file is subject to the MIT License that is bundled
 * with this package in the file LICENSE.
 *
 * PHP version 8
 *
 * @category  Payone
 * @package   Payone_CommercePlatform_Magento2_Plugin
 * @author    FATCHIP GmbH <support@fatchip.de>
 * @copyright 2026 PAYONE GmbH
 * @license   https://opensource.org/licenses/MIT MIT License
 * @link      https://www.payone.de
 */

declare(strict_types=1);
namespace Payone\CommercePlatform\Model\PayPal;

use Payone\CommercePlatform\Gateway\Config\GeneralConfig;
use Payone\CommercePlatform\Model\Payone;

/**
 * Parameters of the PayPal JavaScript SDK for PayPal and PayPal Express
 *
 * PAYONE requires its own PayPal client ID when the buttons are rendered: one fixed ID for live and one for test. The
 * PayPal merchant ID (account ID) is fixed for test, for live it is the merchant's own (config
 * payment/payone_cp_paypal/sdk_merchant_id). The environment comes from the general PAYONE settings.
 */
class SdkConfig
{
    public const CLIENT_ID_LIVE = 'AVNBj3ypjSFZ8jE7shhaY2mVydsWsSrjmHk0qJxmgJoWgHESqyoG35jLOhH3GzgEPHmw7dMFnspH6vim';
    public const CLIENT_ID_TEST = 'AUn5n-4qxBUkdzQBv6f8yd8F4AWdEvV6nLzbAifDILhKGCjOS62qQLiKbUbpIKH_O2Z3OL8CvX7ucZfh';
    public const MERCHANT_ID_TEST = '3QK84QGGJE5HW';

    /**
     * Funding sources of the JavaScript SDK PAYONE does not support with PayPal
     */
    private const DISABLED_FUNDING = ['card', 'sepa'];

    /**
     * @param GeneralConfig $generalConfig
     */
    public function __construct(
        private readonly GeneralConfig $generalConfig,
    ) {
    }

    /**
     * Returns the PayPal client ID of PAYONE for the configured environment
     *
     * @param int|string|null $storeId
     * @return string
     */
    public function getClientId(int|string|null $storeId = null): string
    {
        return $this->generalConfig->isLiveMode($storeId) ? self::CLIENT_ID_LIVE : self::CLIENT_ID_TEST;
    }

    /**
     * Returns the PayPal merchant ID: fixed for test, configured for live (empty if missing)
     *
     * @param int|string|null $storeId
     * @return string
     */
    public function getMerchantId(int|string|null $storeId = null): string
    {
        if (!$this->generalConfig->isLiveMode($storeId)) {
            return self::MERCHANT_ID_TEST;
        }
        return trim((string)$this->generalConfig->getPaymentValue(
            Payone::METHOD_PAYPAL,
            'sdk_merchant_id',
            $storeId
        ));
    }

    /**
     * Returns if the buttons can be rendered: a merchant ID is known for the environment
     *
     * @param int|string|null $storeId
     * @return bool
     */
    public function isAvailable(int|string|null $storeId = null): bool
    {
        return $this->getMerchantId($storeId) !== '';
    }

    /**
     * Parameters for loading the SDK in the browser
     *
     * The intent matches requiresApproval of the payment request. Pay Later: enable-funding or disable-funding.
     * Commit: true for "Pay Now" (checkout), false for "Continue" (Express, confirmed on the review page). Test mode:
     * buyer-country is the country of the shop locale (e.g. de_DE: DE), otherwise the default country of the shop.
     * PayPal only accepts it in the sandbox. The locale fits the currency better than the default country, which is
     * often left at US: with buyer-country US PayPal does not offer Pay Later for EUR.
     *
     * @param bool $payLater
     * @param bool $automaticCapture
     * @param bool $commit
     * @param int|string|null $storeId
     * @return array
     */
    public function getScriptConfig(
        bool $payLater,
        bool $automaticCapture,
        bool $commit,
        int|string|null $storeId = null
    ): array {
        $disabledFunding = self::DISABLED_FUNDING;
        $enabledFunding = [];
        if ($payLater) {
            $enabledFunding[] = 'paylater';
        } else {
            $disabledFunding[] = 'paylater';
        }

        $config = [
            'sdk' => true,
            'clientId' => $this->getClientId($storeId),
            'merchantId' => $this->getMerchantId($storeId),
            'intent' => $automaticCapture ? 'capture' : 'authorize',
            'commit' => $commit,
            'locale' => $this->generalConfig->getLocale($storeId),
            'enableFunding' => implode(',', $enabledFunding),
            'disableFunding' => implode(',', $disabledFunding),
        ];
        if (!$this->generalConfig->isLiveMode($storeId)) {
            // only for the PayPal sandbox: funding sources like "Pay Later" are offered for the buyer's country
            $country = $this->getBuyerCountry($config['locale'], $storeId);
            if ($country !== '') {
                $config['buyerCountry'] = $country;
            }
        }
        return $config;
    }

    /**
     * Country for buyer-country in the sandbox: of the locale, otherwise the default country of the shop
     *
     * @param string $locale e.g. de_DE
     * @param int|string|null $storeId
     * @return string
     */
    private function getBuyerCountry(string $locale, int|string|null $storeId): string
    {
        if (preg_match('/^[a-z]{2,3}_([A-Z]{2})$/', $locale, $matches)) {
            return $matches[1];
        }
        return strtoupper((string)$this->generalConfig->getValue('general/country/default', $storeId));
    }
}
