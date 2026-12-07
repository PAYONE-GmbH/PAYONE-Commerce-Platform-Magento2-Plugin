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
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Payone\CommercePlatform\Model\Express\Checkout;
use Psr\Log\LoggerInterface;

/**
 * Delivery address changed in the PayPal popup (payone_cp/express/sdkShippingChange, AJAX in onShippingAddressChange)
 *
 * GetPaymentIntent for the delivery country, shipping costs for it, PatchPaymentIntent with the new amount.
 * Response: {"success": true}. Delivery country not possible or error: HTTP 400 with {"error": "..."}, the PayPal
 * popup rejects the address then.
 */
class SdkShippingChange implements HttpPostActionInterface
{
    /**
     * @param Session $checkoutSession
     * @param Checkout $checkout
     * @param JsonFactory $jsonFactory
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Session $checkoutSession,
        private readonly Checkout $checkout,
        private readonly JsonFactory $jsonFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Updates shipping costs and payment intent for the delivery country
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        try {
            $this->checkout->changeShippingCountry($this->checkoutSession->getQuote());
            return $result->setData(['success' => true]);
        } catch (LocalizedException $e) {
            $message = $e->getMessage();
        } catch (\Exception $e) {
            $this->logger->critical($e);
            $message = (string)__('The PayPal Express payment could not be updated. Please try again.');
        }
        return $result->setHttpResponseCode(400)->setData(['error' => $message]);
    }
}
