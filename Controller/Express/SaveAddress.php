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
namespace Payone\CommercePlatform\Controller\Express;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Payone\CommercePlatform\Model\Express\Checkout;
use Psr\Log\LoggerInterface;

/**
 * Saves the addresses of the address page (payone_cp/express/saveAddress), then to the review page
 *
 * Parameters: billing[...], shipping[...], same_as_billing (shipping address = billing address).
 */
class SaveAddress implements HttpPostActionInterface
{
    /**
     * @param RequestInterface $request
     * @param Session $checkoutSession
     * @param Checkout $checkout
     * @param RedirectFactory $resultRedirectFactory
     * @param ManagerInterface $messageManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Session $checkoutSession,
        private readonly Checkout $checkout,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Saves the addresses, back to the address page on errors
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $billing = $this->request->getParam('billing');
        $shipping = $this->request->getParam('shipping');
        try {
            $this->checkout->saveAddresses(
                $this->checkoutSession->getQuote(),
                is_array($billing) ? $billing : [],
                $this->request->getParam('same_as_billing') || !is_array($shipping) ? null : $shipping
            );
            return $this->resultRedirectFactory->create()->setPath('payone_cp/express/review');
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->logger->critical($e);
            $this->messageManager->addErrorMessage(__('The address could not be saved.'));
        }
        return $this->resultRedirectFactory->create()->setPath('payone_cp/express/address');
    }
}
