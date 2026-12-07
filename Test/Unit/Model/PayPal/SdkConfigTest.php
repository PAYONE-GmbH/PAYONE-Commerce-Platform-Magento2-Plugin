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

namespace Payone\CommercePlatform\Test\Unit\Model\PayPal;

use Payone\CommercePlatform\Gateway\Config\GeneralConfig;
use Payone\CommercePlatform\Model\PayPal\SdkConfig;
use PHPUnit\Framework\TestCase;

class SdkConfigTest extends TestCase
{
    /**
     * SdkConfig for the environment, with the live merchant ID of the PayPal settings
     *
     * @param bool $live
     * @param string|null $liveMerchantId
     * @return SdkConfig
     */
    public static function create(bool $live, ?string $liveMerchantId = 'LIVEMERCHANT1'): SdkConfig
    {
        $generalConfig = new class($live, $liveMerchantId) extends GeneralConfig {
            public function __construct(private readonly bool $live, private readonly ?string $merchantId)
            {
            }

            public function isLiveMode(int|string|null $store = null): bool
            {
                return $this->live;
            }

            public function getPaymentValue(string $methodCode, string $field, int|string|null $store = null): mixed
            {
                return $methodCode === 'payone_cp_paypal' && $field === 'sdk_merchant_id' ? $this->merchantId : null;
            }

            public function getValue(string $path, int|string|null $store = null): mixed
            {
                return $path === 'general/country/default' ? 'de' : null;
            }

            public function getLocale(int|string|null $store = null): string
            {
                return 'de_DE';
            }
        };
        return new SdkConfig($generalConfig);
    }

    public function testFixedClientIdOfPayoneForTheEnvironment(): void
    {
        $this->assertSame(
            'AVNBj3ypjSFZ8jE7shhaY2mVydsWsSrjmHk0qJxmgJoWgHESqyoG35jLOhH3GzgEPHmw7dMFnspH6vim',
            self::create(true)->getClientId()
        );
        $this->assertSame(
            'AUn5n-4qxBUkdzQBv6f8yd8F4AWdEvV6nLzbAifDILhKGCjOS62qQLiKbUbpIKH_O2Z3OL8CvX7ucZfh',
            self::create(false)->getClientId()
        );
    }

    public function testMerchantIdIsFixedForTestAndConfiguredForLive(): void
    {
        $this->assertSame('3QK84QGGJE5HW', self::create(false, null)->getMerchantId());
        $this->assertTrue(self::create(false, null)->isAvailable());

        $this->assertSame('LIVEMERCHANT1', self::create(true, ' LIVEMERCHANT1 ')->getMerchantId());
        $this->assertTrue(self::create(true)->isAvailable());
        $this->assertFalse(self::create(true, ' ')->isAvailable());
        $this->assertFalse(self::create(true, null)->isAvailable());
    }

    public function testScriptConfigWithPayLater(): void
    {
        $this->assertSame([
            'sdk' => true,
            'clientId' => SdkConfig::CLIENT_ID_TEST,
            'merchantId' => SdkConfig::MERCHANT_ID_TEST,
            'intent' => 'authorize',
            'commit' => true,
            'locale' => 'de_DE',
            'enableFunding' => 'paylater',
            'disableFunding' => 'card,sepa',
            'buyerCountry' => 'DE',
        ], self::create(false)->getScriptConfig(true, false, true));
    }

    public function testScriptConfigWithoutPayLater(): void
    {
        $config = self::create(true)->getScriptConfig(false, true, false);

        $this->assertSame(SdkConfig::CLIENT_ID_LIVE, $config['clientId']);
        $this->assertSame('LIVEMERCHANT1', $config['merchantId']);
        $this->assertSame('capture', $config['intent']);
        $this->assertFalse($config['commit']);
        $this->assertSame('', $config['enableFunding']);
        $this->assertSame('card,sepa,paylater', $config['disableFunding']);
        $this->assertArrayNotHasKey('buyerCountry', $config);
    }
}
