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

namespace Payone\CommercePlatform\Test\Unit\Model\Method;

use Magento\Framework\DataObject;
use Payone\CommercePlatform\Gateway\Request\ReturnUrl;
use Payone\CommercePlatform\Model\Method\PayPal;
use Payone\CommercePlatform\Model\Payone;
use Payone\CommercePlatform\Model\PayPal\SdkConfig;
use Payone\CommercePlatform\Test\Unit\Model\PayPal\SdkConfigTest;
use Payone\CommercePlatform\Test\Unit\Helper\OrderMockTrait;
use Payone\CommercePlatform\Test\Unit\Helper\PaymentMethodTrait;
use PHPUnit\Framework\TestCase;

class PayPalTest extends TestCase
{
    use OrderMockTrait;
    use PaymentMethodTrait;

    private const RETURN_URL = 'https://shop.test/payone_cp/onepage/returned/?incrementId=000000100';

    private const SDK_CONFIG = [
        'sdk_active' => '1',
        'paylater_active' => '1',
    ];

    private function createMethod(
        bool $automaticCapture,
        array $configData = [],
        bool $live = false,
        ?string $liveMerchantId = 'LIVEMERCHANT1'
    ): PayPal {
        $returnUrl = $this->createStub(ReturnUrl::class);
        $returnUrl->method('get')->willReturn(self::RETURN_URL);

        return new PayPal(
            ...$this->methodArguments(
                array_merge(['automatic_capture' => $automaticCapture ? '1' : '0'], $configData)
            ),
            returnUrl: $returnUrl,
            sdkConfig: SdkConfigTest::create($live, $liveMerchantId)
        );
    }

    public function testIdentity(): void
    {
        $method = $this->createMethod(false);

        $this->assertSame(Payone::METHOD_PAYPAL, $method->getCode());
        $this->assertSame('redirectPaymentMethod', $method->getPayoneMethodType());
        $this->assertSame(840, $method->getPayoneProductId());
    }

    public function testSpecificInput(): void
    {
        $payment = $this->createPayment($this->createOrder());

        $this->assertSame([
            'requiresApproval' => true,
            'tokenize' => false,
            'productSpecificInput' => ['addressSelectionAtPayPal' => false],
            'redirectionData' => ['returnUrl' => self::RETURN_URL],
        ], $this->createMethod(false)->getSpecificInput($payment));

        $this->assertFalse($this->createMethod(true)->getSpecificInput($payment)['requiresApproval']);
    }

    public function testSpecificInputWithJavaScriptSdk(): void
    {
        $payment = $this->createPayment($this->createOrder(), [PayPal::KEY_SDK => true]);

        $this->assertSame(
            ['addressSelectionAtPayPal' => false, 'javaScriptSdkFlow' => true],
            $this->createMethod(false, self::SDK_CONFIG)->getSpecificInput($payment)['productSpecificInput']
        );
        // SDK switched off in the meantime: redirect
        $this->assertSame(
            ['addressSelectionAtPayPal' => false],
            $this->createMethod(false, ['sdk_active' => '0'] + self::SDK_CONFIG)
                ->getSpecificInput($payment)['productSpecificInput']
        );
    }

    public function testCheckoutInputMarksTheSdk(): void
    {
        $method = $this->createMethod(false, self::SDK_CONFIG);
        $payment = $this->createPayment($this->createOrder());
        $method->setInfoInstance($payment);

        $method->assignData(new DataObject(['additional_data' => ['paypal_sdk' => true, 'other' => 'x']]));

        $this->assertSame([PayPal::KEY_SDK => true], $payment->getAdditionalInformation());
        $this->assertTrue($method->usesSdk($payment));
    }

    public function testSdkNeedsAMerchantIdInLiveMode(): void
    {
        $this->assertTrue($this->createMethod(false, self::SDK_CONFIG)->isSdkEnabled());
        $this->assertTrue($this->createMethod(false, self::SDK_CONFIG, false, null)->isSdkEnabled());
        $this->assertTrue($this->createMethod(false, self::SDK_CONFIG, true)->isSdkEnabled());
        $this->assertFalse($this->createMethod(false, self::SDK_CONFIG, true, ' ')->isSdkEnabled());
        $this->assertFalse($this->createMethod(false)->isSdkEnabled());
    }

    public function testFrontendConfigWithPayLater(): void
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
        ], $this->createMethod(false, self::SDK_CONFIG)->getFrontendConfig());
    }

    public function testFrontendConfigLiveWithoutPayLater(): void
    {
        $config = $this->createMethod(true, ['paylater_active' => '0'] + self::SDK_CONFIG, true)->getFrontendConfig();

        $this->assertSame(SdkConfig::CLIENT_ID_LIVE, $config['clientId']);
        $this->assertSame('LIVEMERCHANT1', $config['merchantId']);
        $this->assertSame('capture', $config['intent']);
        $this->assertSame('', $config['enableFunding']);
        $this->assertSame('card,sepa,paylater', $config['disableFunding']);
    }

    public function testFrontendConfigWithoutSdk(): void
    {
        $this->assertSame(['sdk' => false], $this->createMethod(false)->getFrontendConfig());
        $this->assertSame(
            ['sdk' => false],
            $this->createMethod(false, self::SDK_CONFIG, true, '')->getFrontendConfig()
        );
    }
}
