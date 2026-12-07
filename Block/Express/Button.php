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
namespace Payone\CommercePlatform\Block\Express;

use Magento\Catalog\Block\ShortcutInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\Element\Template;
use Magento\Payment\Helper\Data as PaymentHelper;
use Payone\CommercePlatform\Model\Express\Checkout;
use Payone\CommercePlatform\Model\Method\PayPalExpress;
use Payone\CommercePlatform\Model\Payone;

/**
 * PayPal Express button - in the cart (shortcut_buttons_container, Observer\AddExpressShortcut) and in the minicart
 * (layout default.xml)
 *
 * Data "location": PayPalExpress::LOCATION_* - the minicart is cached with the page, so there only the configuration
 * is checked and the template hides the button for an empty cart.
 */
class Button extends Template implements ShortcutInterface
{
    /**
     * @var string
     */
    protected $_template = 'Payone_CommercePlatform::express/button.phtml';

    /**
     * @param Template\Context $context
     * @param PaymentHelper $paymentHelper
     * @param Checkout $checkout
     * @param Session $checkoutSession
     * @param Json $json
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly PaymentHelper $paymentHelper,
        private readonly Checkout $checkout,
        private readonly Session $checkoutSession,
        private readonly Json $json,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @inheritdoc
     */
    public function getAlias()
    {
        return 'payone_cp.express.button.'.$this->getLocation();
    }

    /**
     * Returns where the button is shown: PayPalExpress::LOCATION_*
     *
     * @return string
     */
    public function getLocation(): string
    {
        return (string)($this->getData('location') ?: PayPalExpress::LOCATION_CART);
    }

    /**
     * Returns if the button is shown in the minicart
     *
     * @return bool
     */
    public function isInMinicart(): bool
    {
        return $this->getLocation() === PayPalExpress::LOCATION_MINICART;
    }

    /**
     * Returns the URL that starts PayPal Express
     *
     * @return string
     */
    public function getStartUrl(): string
    {
        return $this->getUrl('payone_cp/express/start');
    }

    /**
     * Returns if the PayPal buttons of the JavaScript SDK are shown instead of the link to the redirect
     *
     * @return bool
     */
    public function isSdkEnabled(): bool
    {
        $method = $this->getMethod();
        return $method !== null && $method->isSdkEnabled($this->_storeManager->getStore()->getId());
    }

    /**
     * Returns the id of the container for the PayPal buttons
     *
     * @return string
     */
    public function getSdkContainerId(): string
    {
        return 'payone-cp-express-sdk-'.$this->getLocation();
    }

    /**
     * Returns the data-mage-init JSON of the PayPal buttons (js/express-button.js)
     *
     * @return string
     */
    public function getSdkInitJson(): string
    {
        $store = $this->_storeManager->getStore();
        return (string)$this->json->serialize([
            'Payone_CommercePlatform/js/express-button' => [
                'sdk' => $this->getMethod()?->getFrontendConfig($store->getId()) ?? ['sdk' => false],
                'currency' => (string)$store->getCurrentCurrencyCode(),
                'sdkStartUrl' => $this->getUrl('payone_cp/express/sdkStart'),
                'sdkShippingChangeUrl' => $this->getUrl('payone_cp/express/sdkShippingChange'),
                'returnedUrl' => $this->getUrl('payone_cp/express/returned'),
                'startUrl' => $this->getStartUrl(),
            ],
        ]);
    }

    /**
     * Returns the PayPal Express method, null if it is not available
     *
     * @return PayPalExpress|null
     */
    private function getMethod(): ?PayPalExpress
    {
        $method = $this->paymentHelper->getMethodInstance(Payone::METHOD_PAYPAL_EXPRESS);
        return $method instanceof PayPalExpress ? $method : null;
    }

    /**
     * Returns if the button is shown: enabled for the location, in the cart also available for the current quote
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        $method = $this->getMethod();
        if ($method === null) {
            return false;
        }
        $storeId = $this->_storeManager->getStore()->getId();
        if (!$method->isShortcutEnabled($this->getLocation(), $storeId)) {
            return false;
        }
        if ($this->isInMinicart()) {
            return true;
        }
        return $this->checkout->canStart($this->checkoutSession->getQuote(), $method);
    }

    /**
     * Renders nothing if the button is not shown
     *
     * @return string
     */
    protected function _toHtml()
    {
        if (!$this->isEnabled()) {
            return '';
        }
        return parent::_toHtml();
    }
}
