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
 * Start of PayPal Express with the PayPal JavaScript SDK (payone_cp/express/sdkStart, AJAX on the button click)
 *
 * Response: {"orderId": "..."} for the popup or, if PAYONE returned a redirect instead, {"redirectUrl": "..."}.
 * Errors: HTTP 400 with {"error": "..."}. After the popup the customer goes to payone_cp/express/returned.
 */
class SdkStart implements HttpPostActionInterface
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
     * Creates the payment intent and returns the PayPal order id
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        try {
            return $result->setData($this->checkout->startSdk($this->checkoutSession->getQuote()));
        } catch (LocalizedException $e) {
            $message = $e->getMessage();
        } catch (\Exception $e) {
            $this->logger->critical($e);
            $message = (string)__(
                'PayPal Express could not be started. Please try again or choose another payment method.'
            );
        }
        return $result->setHttpResponseCode(400)->setData(['error' => $message]);
    }
}
