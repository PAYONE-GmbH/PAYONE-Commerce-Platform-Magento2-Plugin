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

namespace Payone\CommercePlatform\Controller\ApplePay;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Payone\CommercePlatform\Gateway\Config\ApplePayConfig;

/**
 * Serves the Apple Pay domain verification file: the merchant pastes the content of the file downloaded from the
 * Apple Developer account into the Apple Pay settings, Apple fetches it from
 * /.well-known/apple-developer-merchantid-domain-association (Model\ApplePay\DomainAssociationRouter).
 * A physical file at the same path is still served by the web server first.
 */
class DomainAssociation implements HttpGetActionInterface
{
    /**
     * @param RawFactory $rawFactory
     * @param ApplePayConfig $applePayConfig
     */
    public function __construct(
        private readonly RawFactory $rawFactory,
        private readonly ApplePayConfig $applePayConfig,
    ) {
    }

    /**
     * Returns the configured domain verification file of the current store, 404 if none is configured
     *
     * @return Raw
     */
    public function execute(): Raw
    {
        $result = $this->rawFactory->create();
        $result->setHeader('Content-Type', 'text/plain; charset=utf-8', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        $result->setHeader('Cache-Control', 'no-store', true);

        $content = $this->applePayConfig->getDomainAssociation();
        if ($content === null) {
            $result->setHttpResponseCode(404);
            $result->setContents('');
            return $result;
        }

        $result->setContents($content);
        return $result;
    }
}
