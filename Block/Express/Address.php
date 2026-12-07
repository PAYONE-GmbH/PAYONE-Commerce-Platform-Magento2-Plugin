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

use Magento\Checkout\Model\Session;
use Magento\Directory\Model\ResourceModel\Country\CollectionFactory as CountryCollectionFactory;
use Magento\Framework\View\Element\Template;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address as QuoteAddress;
use Payone\CommercePlatform\Model\Express\Checkout;

/**
 * Address page of PayPal Express: billing and shipping address of PayPal, editable
 */
class Address extends Template
{
    /**
     * @var string
     */
    protected $_template = 'Payone_CommercePlatform::express/address.phtml';

    /**
     * @param Template\Context $context
     * @param Session $checkoutSession
     * @param Checkout $checkout
     * @param CountryCollectionFactory $countryCollectionFactory
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly Session $checkoutSession,
        private readonly Checkout $checkout,
        private readonly CountryCollectionFactory $countryCollectionFactory,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Returns the quote of the checkout session
     *
     * @return Quote
     */
    public function getQuote(): Quote
    {
        return $this->checkoutSession->getQuote();
    }

    /**
     * Returns if the quote has a shipping address (not virtual)
     *
     * @return bool
     */
    public function hasShippingAddress(): bool
    {
        return !$this->getQuote()->isVirtual();
    }

    /**
     * Returns the billing address
     *
     * @return QuoteAddress
     */
    public function getBillingAddress(): QuoteAddress
    {
        return $this->getQuote()->getBillingAddress();
    }

    /**
     * Returns the shipping address
     *
     * @return QuoteAddress
     */
    public function getShippingAddress(): QuoteAddress
    {
        return $this->getQuote()->getShippingAddress();
    }

    /**
     * Returns if the shipping address is the billing address
     *
     * @return bool
     */
    public function isSameAsBilling(): bool
    {
        return (bool)$this->getShippingAddress()->getSameAsBilling();
    }

    /**
     * Returns the street lines of an address, at least two
     *
     * @param QuoteAddress $address
     * @return string[]
     */
    public function getStreetLines(QuoteAddress $address): array
    {
        $street = array_map('strval', (array)$address->getStreet());
        return array_pad($street, 2, '');
    }

    /**
     * Returns the countries allowed in the store: [['value' => 'DE', 'label' => 'Germany'], ...]
     *
     * @return array
     */
    public function getCountryOptions(): array
    {
        return $this->countryCollectionFactory->create()->loadByStore($this->getQuote()->getStoreId())
            ->toOptionArray(false);
    }

    /**
     * Returns if the phone number is required
     *
     * @return bool
     */
    public function isTelephoneRequired(): bool
    {
        return $this->checkout->isTelephoneRequired();
    }

    /**
     * Returns the URL the form is sent to
     *
     * @return string
     */
    public function getSaveUrl(): string
    {
        return $this->getUrl('payone_cp/express/saveAddress');
    }

    /**
     * Returns the URL of the review page
     *
     * @return string
     */
    public function getReviewUrl(): string
    {
        return $this->getUrl('payone_cp/express/review');
    }
}
