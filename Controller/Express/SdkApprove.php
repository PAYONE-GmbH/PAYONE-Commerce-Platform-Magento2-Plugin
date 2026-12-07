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
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Payone\CommercePlatform\Model\Express\Checkout;
use Payone\CommercePlatform\Model\Express\PayPalDataMissingException;
use Psr\Log\LoggerInterface;

/**
 * Approval in the popup of the PayPal JavaScript SDK (payone_cp/express/sdkApprove, AJAX in onApprove)
 *
 * Reads the payment intent (GetPaymentIntent) while the PayPal popup flow is still running and takes the PayPal
 * data into the quote, so the customer does not have to confirm at PayPal a second time.
 * Response: {"redirectUrl": "..."} - review page, address page, or PayPal (redirect of the same payment intent) if
 * the payment intent has no PayPal data. Errors: HTTP 400 with {"error": "...", "redirectUrl": cart}.
 */
class SdkApprove implements HttpPostActionInterface
{
    /**
     * @param Session $checkoutSession
     * @param Checkout $checkout
     * @param JsonFactory $jsonFactory
     * @param UrlInterface $url
     * @param ManagerInterface $messageManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Session $checkoutSession,
        private readonly Checkout $checkout,
        private readonly JsonFactory $jsonFactory,
        private readonly UrlInterface $url,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Takes the PayPal data of the payment intent into the quote and returns where the customer continues
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        try {
            $quote = $this->checkoutSession->getQuote();
            if ($this->checkout->returnFromPayPal($quote, true)) {
                if (!$this->checkout->isAddressComplete($quote)) {
                    $this->messageManager->addNoticeMessage(
                        __('PayPal did not send all address data. Please complete your address.')
                    );
                    return $result->setData(['redirectUrl' => $this->url->getUrl('payone_cp/express/address')]);
                }
                return $result->setData(['redirectUrl' => $this->url->getUrl('payone_cp/express/review')]);
            }
            $message = (string)__('PayPal Express was cancelled.');
        } catch (PayPalDataMissingException $e) {
            $this->logger->warning(
                'PAYONE PayPal Express: approved in the PayPal popup, but the payment intent contains no PayPal data'
                . ($e->getRedirectUrl() !== '' ? ' - redirecting to PayPal' : '')
            );
            if ($e->getRedirectUrl() !== '') {
                $this->messageManager->addNoticeMessage(__('Please confirm the payment at PayPal once more.'));
                return $result->setData(['redirectUrl' => $e->getRedirectUrl()]);
            }
            $message = $e->getMessage();
        } catch (LocalizedException $e) {
            $message = $e->getMessage();
        } catch (\Exception $e) {
            $this->logger->critical($e);
            $message = (string)__('The PayPal Express data could not be loaded. Please try again.');
        }
        $this->messageManager->addErrorMessage($message);
        return $result->setHttpResponseCode(400)->setData([
            'error' => $message,
            'redirectUrl' => $this->url->getUrl('checkout/cart'),
        ]);
    }
}
