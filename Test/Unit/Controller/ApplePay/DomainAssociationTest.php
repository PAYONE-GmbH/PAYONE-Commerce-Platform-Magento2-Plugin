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

namespace Payone\CommercePlatform\Test\Unit\Controller\ApplePay;

use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Payone\CommercePlatform\Controller\ApplePay\DomainAssociation;
use Payone\CommercePlatform\Gateway\Config\ApplePayConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DomainAssociationTest extends TestCase
{
    private function createController(?string $content, Raw&MockObject $raw): DomainAssociation
    {
        $raw->method('setHeader')->willReturnSelf();
        $rawFactory = $this->createStub(RawFactory::class);
        $rawFactory->method('create')->willReturn($raw);

        $config = $this->createStub(ApplePayConfig::class);
        $config->method('getDomainAssociation')->willReturn($content);

        return new DomainAssociation($rawFactory, $config);
    }

    public function testServesConfiguredFile(): void
    {
        $raw = $this->createMock(Raw::class);
        $raw->expects($this->once())->method('setContents')->with('7B227073704964223A2246')->willReturnSelf();
        $raw->expects($this->never())->method('setHttpResponseCode');

        $this->assertSame($raw, $this->createController('7B227073704964223A2246', $raw)->execute());
    }

    public function testNotFoundWithoutFile(): void
    {
        $raw = $this->createMock(Raw::class);
        $raw->expects($this->once())->method('setHttpResponseCode')->with(404)->willReturnSelf();
        $raw->expects($this->once())->method('setContents')->with('')->willReturnSelf();

        $this->assertSame($raw, $this->createController(null, $raw)->execute());
    }
}
