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

namespace Payone\CommercePlatform\Model\ApplePay;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;
use Payone\CommercePlatform\Controller\ApplePay\DomainAssociation;

/**
 * Routes /.well-known/apple-developer-merchantid-domain-association (also with .txt) to the controller serving the
 * Apple Pay domain verification file from the settings. The frontName ".well-known" can not be registered in
 * routes.xml, so a router is needed (etc/frontend/di.xml).
 */
class DomainAssociationRouter implements RouterInterface
{
    public const PATH = '.well-known/apple-developer-merchantid-domain-association';

    /**
     * @param ActionFactory $actionFactory
     */
    public function __construct(
        private readonly ActionFactory $actionFactory,
    ) {
    }

    /**
     * Returns the controller serving the domain verification file if the path matches
     *
     * @param RequestInterface $request
     * @return ActionInterface|null
     */
    public function match(RequestInterface $request): ?ActionInterface
    {
        $path = trim((string)$request->getPathInfo(), '/');
        if ($path !== self::PATH && $path !== self::PATH . '.txt') {
            return null;
        }

        // names are used for the full action name (events, logging)
        $request->setModuleName('payone_cp')
            ->setControllerName('applepay')
            ->setActionName('domainassociation');

        return $this->actionFactory->create(DomainAssociation::class);
    }
}
