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

namespace Payone\CommercePlatform\Test\Unit\Model\ApplePay;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\Request\Http;
use Payone\CommercePlatform\Controller\ApplePay\DomainAssociation;
use Payone\CommercePlatform\Model\ApplePay\DomainAssociationRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DomainAssociationRouterTest extends TestCase
{
    private function createRequest(string $pathInfo): Http
    {
        $request = static::getStubBuilder(Http::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPathInfo', 'setModuleName', 'setControllerName', 'setActionName'])
            ->getStub();
        $request->method('getPathInfo')->willReturn($pathInfo);
        $request->method('setModuleName')->willReturnSelf();
        $request->method('setControllerName')->willReturnSelf();
        $request->method('setActionName')->willReturnSelf();
        return $request;
    }

    public static function matchingPathProvider(): array
    {
        return [
            'without extension' => ['/.well-known/apple-developer-merchantid-domain-association'],
            'with .txt' => ['/.well-known/apple-developer-merchantid-domain-association.txt'],
        ];
    }

    #[DataProvider('matchingPathProvider')]
    public function testMatchesDomainAssociationPath(string $pathInfo): void
    {
        $action = $this->createStub(DomainAssociation::class);
        $actionFactory = $this->createMock(ActionFactory::class);
        $actionFactory->expects($this->once())->method('create')->with(DomainAssociation::class)->willReturn($action);

        $this->assertSame($action, (new DomainAssociationRouter($actionFactory))->match($this->createRequest($pathInfo)));
    }

    public static function otherPathProvider(): array
    {
        return [
            'checkout' => ['/checkout/cart/'],
            'other well-known file' => ['/.well-known/security.txt'],
            'prefix' => ['/de/.well-known/apple-developer-merchantid-domain-association'],
        ];
    }

    #[DataProvider('otherPathProvider')]
    public function testIgnoresOtherPaths(string $pathInfo): void
    {
        $actionFactory = $this->createMock(ActionFactory::class);
        $actionFactory->expects($this->never())->method('create');

        $this->assertNull((new DomainAssociationRouter($actionFactory))->match($this->createRequest($pathInfo)));
    }
}
