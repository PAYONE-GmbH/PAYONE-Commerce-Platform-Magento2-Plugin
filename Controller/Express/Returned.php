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
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Payone\CommercePlatform\Model\Express\Checkout;
use Payone\CommercePlatform\Model\Express\PayPalDataMissingException;
use Psr\Log\LoggerInterface;

/**
 * Return of the customer from PayPal Express (payone_cp/express/returned - return URL of the payment intent)
 *
 * Approved: email and addresses of PayPal are taken into the quote, then the review page. Cancelled: back to the cart.
 * After the popup of the PayPal JavaScript SDK the parameter approved=1 is set (onApprove): if the payment intent has
 * no PayPal data then, the customer is sent to PayPal with the redirect of the same payment intent instead of
 * treating the approval as cancellation.
 * Like payone_cp/onepage/returned also reachable by POST without form key - it only reads the payment intent.
 */
class Returned implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * @param Session $checkoutSession
     * @param Checkout $checkout
     * @param RedirectFactory $resultRedirectFactory
     * @param ManagerInterface $messageManager
     * @param LoggerInterface $logger
     * @param RequestInterface $request
     */
    public function __construct(
        private readonly Session $checkoutSession,
        private readonly Checkout $checkout,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger,
        private readonly RequestInterface $request,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * Redirects to the review page or back to the cart
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        try {
            $quote = $this->checkoutSession->getQuote();
            $approvedInPopup = (bool)$this->request->getParam('approved');
            if ($this->checkout->returnFromPayPal($quote, $approvedInPopup)) {
                if (!$this->checkout->isAddressComplete($quote)) {
                    $this->messageManager->addNoticeMessage(
                        __('PayPal did not send all address data. Please complete your address.')
                    );
                    return $this->resultRedirectFactory->create()->setPath('payone_cp/express/address');
                }
                return $this->resultRedirectFactory->create()->setPath('payone_cp/express/review');
            }
            $this->messageManager->addNoticeMessage(__('PayPal Express was cancelled.'));
        } catch (PayPalDataMissingException $e) {
            $this->logger->warning(
                'PAYONE PayPal Express: approved in the PayPal popup, but the payment intent contains no PayPal data'
                . ($e->getRedirectUrl() !== '' ? ' - redirecting to PayPal' : '')
            );
            if ($e->getRedirectUrl() !== '') {
                $this->messageManager->addNoticeMessage(__('Please confirm the payment at PayPal once more.'));
                return $this->resultRedirectFactory->create()->setUrl($e->getRedirectUrl());
            }
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->logger->critical($e);
            $this->messageManager->addErrorMessage(__('The PayPal Express data could not be loaded. Please try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('checkout/cart');
    }
}
