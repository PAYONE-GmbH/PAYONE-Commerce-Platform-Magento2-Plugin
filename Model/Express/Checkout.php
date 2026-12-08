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

namespace Payone\CommercePlatform\Model\Express;

use Laminas\Uri\Exception\ExceptionInterface as UriException;
use Laminas\Uri\Http as HttpUri;
use Magento\Checkout\Model\Session;
use Magento\Checkout\Model\Type\Onepage;
use Magento\Customer\Api\AddressMetadataInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Directory\Model\RegionFactory;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Command\CommandException;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Model\Checks\SpecificationFactory;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Model\Order;
use Payone\CommercePlatform\Gateway\Request\PaymentIntent\CartBuilder;
use Payone\CommercePlatform\Model\Method\PayPalExpress;
use Payone\CommercePlatform\Model\Payone;

/**
 * PayPal Express checkout of a quote: payment intent, addresses from PayPal, shipping method and order placement
 *
 * The state is kept in the additional_information of the quote payment (PayPalExpress::KEY_*): the express checkout
 * is in progress while the quote has the PayPal Express method and a payment intent, approved after the customer
 * returned from PayPal with an address (PayPalExpress::KEY_APPROVED).
 */
class Checkout
{
    /**
     * Checks of the payment method before PayPal is started - the country is only known after PayPal
     */
    private const METHOD_CHECKS = [
        MethodInterface::CHECK_USE_FOR_CURRENCY,
        MethodInterface::CHECK_ORDER_TOTAL_MIN_MAX,
        MethodInterface::CHECK_ZERO_TOTAL,
    ];

    /**
     * @param CommandPoolInterface $commandPool PayoneCPServiceCommandPool
     * @param CartRepositoryInterface $quoteRepository
     * @param QuoteManagement $quoteManagement
     * @param Session $checkoutSession
     * @param SpecificationFactory $specificationFactory
     * @param RegionFactory $regionFactory
     * @param ManagerInterface $eventManager
     * @param UrlInterface $url
     * @param CartBuilder $cartBuilder
     * @param AddressMetadataInterface $addressMetadata
     * @param DirectoryHelper $directoryHelper
     * @param int[] $popupReadDelays microseconds before each further GetPaymentIntent after the popup approval
     */
    public function __construct(
        private readonly CommandPoolInterface $commandPool,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly QuoteManagement $quoteManagement,
        private readonly Session $checkoutSession,
        private readonly SpecificationFactory $specificationFactory,
        private readonly RegionFactory $regionFactory,
        private readonly ManagerInterface $eventManager,
        private readonly UrlInterface $url,
        private readonly CartBuilder $cartBuilder,
        private readonly AddressMetadataInterface $addressMetadata,
        private readonly DirectoryHelper $directoryHelper,
        private readonly array $popupReadDelays = [2000000, 3000000],
    ) {
    }

    /**
     * Returns if the phone number is required for addresses (customer configuration)
     *
     * @return bool
     */
    public function isTelephoneRequired(): bool
    {
        try {
            return (bool)$this->addressMetadata->getAttributeMetadata('telephone')->isRequired();
        } catch (NoSuchEntityException $e) {
            return false;
        }
    }

    /**
     * Returns if billing and shipping address have all required fields - PayPal does not always send all of them
     * (e.g. the phone number)
     *
     * @param Quote $quote
     * @return bool
     */
    public function isAddressComplete(Quote $quote): bool
    {
        foreach ($this->getAddresses($quote) as $address) {
            $street = (array)$address->getStreet();
            $data = [
                'firstname' => $address->getFirstname(),
                'lastname' => $address->getLastname(),
                'street' => [(string)($street[0] ?? '')],
                'postcode' => $address->getPostcode(),
                'city' => $address->getCity(),
                'country_id' => $address->getCountryId(),
                'region' => $address->getData('region_id') ?: $address->getData('region'),
                'telephone' => $address->getTelephone(),
            ];
            if ($this->getMissingFields($data) !== []) {
                return false;
            }
        }
        return true;
    }

    /**
     * Saves the addresses edited on the address page (payone_cp/express/address)
     *
     * Fields: firstname, lastname, company, street (array), postcode, city, country_id, region, telephone. Without
     * shipping data the shipping address is the billing address. The shipping rates are collected again for the
     * new address.
     *
     * @param Quote $quote
     * @param array $billingData
     * @param array|null $shippingData null: same as billing
     * @return void
     * @throws LocalizedException if a required field is missing
     */
    public function saveAddresses(Quote $quote, array $billingData, ?array $shippingData): void
    {
        $this->assertApproved($quote);
        $billingData = $this->normalizeAddressData($billingData);
        $shippingData = $shippingData === null ? null : $this->normalizeAddressData($shippingData);
        $missing = $this->getMissingFields($billingData);
        if (!$quote->isVirtual() && $shippingData !== null) {
            $missing = array_merge($missing, $this->getMissingFields($shippingData));
        }
        if ($missing !== []) {
            throw new LocalizedException(__('Please fill in all required fields of the address.'));
        }

        $this->setAddressData($quote->getBillingAddress(), $billingData);
        if (!$quote->isVirtual()) {
            $shippingAddress = $quote->getShippingAddress();
            $this->setAddressData($shippingAddress, $shippingData ?? $billingData);
            $shippingAddress->setSameAsBilling($shippingData === null ? 1 : 0);
            $shippingAddress->setCollectShippingRates(true);
            $shippingAddress->removeAllShippingRates();
        }

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        if (!$quote->isVirtual()) {
            $this->preselectShippingMethod($quote);
        }
        $this->quoteRepository->save($quote);
    }

    /**
     * Trims the address fields of the address page
     *
     * @param array $data
     * @return array
     */
    private function normalizeAddressData(array $data): array
    {
        $street = array_values(array_filter(
            array_map(static fn ($line) => trim((string)$line), (array)($data['street'] ?? [])),
            static fn (string $line) => $line !== ''
        ));
        $normalized = ['street' => $street];
        $fields = ['firstname', 'lastname', 'company', 'postcode', 'city', 'country_id', 'region', 'telephone'];
        foreach ($fields as $key) {
            $normalized[$key] = is_scalar($data[$key] ?? null) ? trim((string)$data[$key]) : '';
        }
        $normalized['country_id'] = strtoupper($normalized['country_id']);
        return $normalized;
    }

    /**
     * Returns the required fields that are empty
     *
     * Zip and region depend on the country (directory configuration), the phone number on the customer configuration.
     *
     * @param array $data
     * @return string[]
     */
    private function getMissingFields(array $data): array
    {
        $countryId = strtoupper(trim((string)($data['country_id'] ?? '')));
        $required = ['firstname', 'lastname', 'street', 'city', 'country_id'];
        if ($countryId === '' || !$this->directoryHelper->isZipCodeOptional($countryId)) {
            $required[] = 'postcode';
        }
        if ($countryId !== '' && $this->directoryHelper->isRegionRequired($countryId)) {
            $required[] = 'region';
        }
        if ($this->isTelephoneRequired()) {
            $required[] = 'telephone';
        }

        $missing = [];
        foreach ($required as $field) {
            $value = $field === 'street' ? (string)(((array)($data['street'] ?? []))[0] ?? '') : ($data[$field] ?? '');
            if (trim((string)$value) === '') {
                $missing[] = $field;
            }
        }
        return $missing;
    }

    /**
     * Sets the fields of the address page on a quote address
     *
     * @param Address $address
     * @param array $data normalized
     * @return void
     */
    private function setAddressData(Address $address, array $data): void
    {
        $address->setCustomerAddressId(null);
        $address->setSaveInAddressBook(0);
        $address->setFirstname($data['firstname']);
        $address->setLastname($data['lastname']);
        $address->setCompany($data['company'] !== '' ? $data['company'] : null);
        $address->setStreet($data['street']);
        $address->setPostcode($data['postcode']);
        $address->setCity($data['city']);
        $address->setCountryId($data['country_id']);
        $address->setTelephone($data['telephone'] !== '' ? $data['telephone'] : null);
        $this->setRegion($address, $data['region'], $data['country_id']);
    }

    /**
     * Returns the billing address and, if the quote is not virtual, the shipping address
     *
     * @param Quote $quote
     * @return Address[]
     */
    private function getAddresses(Quote $quote): array
    {
        $addresses = [$quote->getBillingAddress()];
        if (!$quote->isVirtual()) {
            $addresses[] = $quote->getShippingAddress();
        }
        return $addresses;
    }

    /**
     * Returns if PayPal Express can be started for the quote: method active, items, currency and order total
     *
     * @param Quote $quote
     * @param PayPalExpress $method
     * @return bool
     */
    public function canStart(Quote $quote, PayPalExpress $method): bool
    {
        if (!$quote->getId() || !$quote->hasItems() || $quote->getHasError() || $quote->getIsMultiShipping()) {
            return false;
        }
        return $method->isAvailable($quote)
            && $this->specificationFactory->create(self::METHOD_CHECKS)->isApplicable($method, $quote);
    }

    /**
     * Starts PayPal Express with the redirect: creates the payment intent and returns the URL of PayPal
     *
     * A payment intent of a previous attempt is replaced.
     *
     * @param Quote $quote
     * @return string
     * @throws LocalizedException
     */
    public function start(Quote $quote): string
    {
        $output = $this->createIntent($quote, false);
        $redirectUrl = $this->getRedirectUrl($output);
        if ($redirectUrl === '') {
            throw new LocalizedException(
                __('PayPal Express could not be started. Please try again or choose another payment method.')
            );
        }
        $this->storeIntent($quote, $output);
        return $redirectUrl;
    }

    /**
     * Starts PayPal Express with the PayPal JavaScript SDK: creates the payment intent with javaScriptSdkFlow
     *
     * Returns ['orderId' => PayPal order id for the popup], or ['redirectUrl' => URL of PayPal] if neither PAYONE
     * returned a PayPal order id nor the redirect URL contains one. A payment intent of a previous attempt is replaced.
     *
     * @param Quote $quote
     * @return array
     * @throws LocalizedException
     */
    public function startSdk(Quote $quote): array
    {
        $output = $this->createIntent($quote, true);
        $redirectUrl = $this->getRedirectUrl($output);
        $payPalOrderId = $this->findPayPalOrderId($output, $redirectUrl);
        if ($payPalOrderId === '') {
            throw new LocalizedException(
                __('PayPal Express could not be started. Please try again or choose another payment method.')
            );
        }
        $this->storeIntent($quote, $output);
        return ['orderId' => $payPalOrderId];
    }

    /**
     * Creates the payment intent for the quote and returns paymentIntentOutput (with paymentIntentId)
     *
     * @param Quote $quote
     * @param bool $javaScriptSdk
     * @return array
     * @throws LocalizedException
     */
    private function createIntent(Quote $quote, bool $javaScriptSdk): array
    {
        if (!$quote->getId() || !$quote->hasItems() || $quote->getHasError()) {
            throw new LocalizedException(__('Your shopping cart is empty or contains errors.'));
        }
        if ($quote->getIsMultiShipping()) {
            throw new LocalizedException(__('PayPal Express is not available for orders to multiple addresses.'));
        }

        $quote->reserveOrderId();
        $payment = $quote->getPayment();
        $payment->setQuote($quote);
        $payment->importData(['method' => Payone::METHOD_PAYPAL_EXPRESS, 'checks' => self::METHOD_CHECKS]);
        $this->resetState($quote);
        $this->preselectDefaultShipping($quote);

        try {
            $intent = $this->commandPool->get('create_payment_intent')->execute([
                'quote' => $quote,
                'return_url' => $this->url->getUrl('payone_cp/express/returned'),
                'javascript_sdk' => $javaScriptSdk,
            ])->get();
        } catch (CommandException $e) {
            throw new LocalizedException(
                __('PayPal Express could not be started. Please try again or choose another payment method.'),
                $e
            );
        }

        $output = $intent['paymentIntentOutput'] ?? [];
        if ((string)($output['paymentIntentId'] ?? '') === '') {
            throw new LocalizedException(
                __('PayPal Express could not be started. Please try again or choose another payment method.')
            );
        }
        return $output;
    }

    /**
     * Returns the PayPal order id for the popup of the JavaScript SDK, empty if there is none
     *
     * PAYONE returns it as payPalTransactionId (searched in the whole output, the position differs between the
     * responses). Otherwise it is taken from the redirect URL to PayPal: the "token" parameter of
     * https://www.paypal.com/checkoutnow?token=... is the PayPal order id.
     *
     * @param array $output paymentIntentOutput
     * @param string $redirectUrl
     * @return string
     */
    private function findPayPalOrderId(array $output, string $redirectUrl): string
    {
        $payPalOrderId = $this->findValue($output, 'payPalTransactionId');
        if (is_scalar($payPalOrderId) && (string)$payPalOrderId !== '') {
            return (string)$payPalOrderId;
        }

        try {
            $uri = new HttpUri($redirectUrl);
            $host = strtolower((string)$uri->getHost());
            $query = $uri->getQueryAsArray();
        } catch (UriException $e) {
            return '';
        }
        if ($host !== 'paypal.com' && !str_ends_with($host, '.paypal.com')) {
            return '';
        }
        $token = $query['token'] ?? '';
        return is_string($token) && preg_match('/^[A-Z0-9-]{10,40}$/i', $token) ? $token : '';
    }

    /**
     * Searches the data recursively for the key and returns the first value found
     *
     * @param array $data
     * @param string $key
     * @return mixed
     */
    private function findValue(array $data, string $key): mixed
    {
        foreach ($data as $dataKey => $value) {
            if ($dataKey === $key) {
                return $value;
            }
            if (is_array($value)) {
                $result = $this->findValue($value, $key);
                if ($result !== null) {
                    return $result;
                }
            }
        }
        return null;
    }

    /**
     * Returns the redirect URL to PayPal of a payment intent, empty if there is none
     *
     * @param array $output paymentIntentOutput
     * @return string
     */
    private function getRedirectUrl(array $output): string
    {
        return (string)($output['redirectPaymentMethodSpecificOutput']['redirectData']['redirectURL'] ?? '');
    }

    /**
     * Stores the created payment intent in the quote payment
     *
     * @param Quote $quote
     * @param array $output paymentIntentOutput
     * @return void
     */
    private function storeIntent(Quote $quote, array $output): void
    {
        $payment = $quote->getPayment();
        $payment->setAdditionalInformation(PayPalExpress::KEY_PAYMENT_INTENT_ID, (string)$output['paymentIntentId']);
        $payment->setAdditionalInformation(PayPalExpress::KEY_INTENT_PAYMENT_ID, (string)($output['paymentId'] ?? ''));
        $payment->setAdditionalInformation(PayPalExpress::KEY_INTENT_AMOUNT, $this->getAmountKey($quote));
        $this->quoteRepository->save($quote);
    }

    /**
     * Customer returned from PayPal: takes email and addresses of the payment intent into the quote
     *
     * After the approval in the popup of the JavaScript SDK the first GetPaymentIntent makes PAYONE fetch the data
     * from PayPal, they can be missing in its response: the intent is read again after 2 and 5 seconds. Without data
     * the customer is sent to PayPal with the redirect URL of the same payment intent (PayPalDataMissingException),
     * not treated as cancelled.
     *
     * @param Quote $quote
     * @param bool $approvedInPopup the PayPal JavaScript SDK reported the approval (onApprove)
     * @return bool false if the payment was not approved at PayPal (cancelled), the express state is reset then
     * @throws PayPalDataMissingException approved in the popup, but the payment intent has no PayPal data
     * @throws LocalizedException
     */
    public function returnFromPayPal(Quote $quote, bool $approvedInPopup = false): bool
    {
        if (!$this->isStarted($quote)) {
            throw new LocalizedException(__('Your PayPal Express session has expired. Please start PayPal Express again.'));
        }

        $intent = $this->readIntent($quote);
        $payPal = $intent['redirectPaymentMethodSpecificOutput']['paymentProduct840SpecificOutput'] ?? [];
        // GetPaymentIntent makes PAYONE fetch the data from PayPal, a later call returns them: few, spaced calls
        foreach ($approvedInPopup ? $this->popupReadDelays : [] as $delay) {
            if ($this->hasPayPalData($payPal)) {
                break;
            }
            if ($delay > 0) {
                usleep((int)$delay); // phpcs:ignore Magento2.Functions.DiscouragedFunction
            }
            $intent = $this->readIntent($quote);
            $payPal = $intent['redirectPaymentMethodSpecificOutput']['paymentProduct840SpecificOutput'] ?? [];
        }

        $payment = $quote->getPayment();
        $paymentId = (string)($intent['paymentId'] ?? '');
        if ($paymentId !== '') {
            $payment->setAdditionalInformation(PayPalExpress::KEY_INTENT_PAYMENT_ID, $paymentId);
        }

        if (!$this->hasPayPalData($payPal)) {
            $this->cancel($quote);
            if ($approvedInPopup) {
                // approved in the popup, but PAYONE has no data: no second redirect to PayPal, start again
                throw new PayPalDataMissingException(
                    __('PayPal has not yet sent the PayPal Express data. Please try again.')
                );
            }
            return false;
        }
        if ((string)$payment->getAdditionalInformation(PayPalExpress::KEY_INTENT_PAYMENT_ID) === '') {
            throw new LocalizedException(__('The PayPal Express data could not be loaded. Please try again.'));
        }

        $this->importAddresses($quote, $payPal);
        $payment->setAdditionalInformation(PayPalExpress::KEY_APPROVED, true);

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        if (!$quote->isVirtual()) {
            $this->preselectShippingMethod($quote);
        }
        $this->quoteRepository->save($quote);
        return true;
    }

    /**
     * Reads the payment intent of the quote
     *
     * @param Quote $quote
     * @return array
     * @throws LocalizedException
     */
    private function readIntent(Quote $quote): array
    {
        try {
            return $this->commandPool->get('get_payment_intent')->execute(['quote' => $quote])->get();
        } catch (CommandException $e) {
            throw new LocalizedException(__('The PayPal Express data could not be loaded. Please try again.'), $e);
        }
    }

    /**
     * Returns if the PayPal output of the payment intent contains addresses or the email (customer approved)
     *
     * @param mixed $payPal paymentProduct840SpecificOutput
     * @return bool
     */
    private function hasPayPalData(mixed $payPal): bool
    {
        return is_array($payPal) && (!empty($payPal['shippingAddress']) || !empty($payPal['billingAddress'])
            || (string)($payPal['customerAccount']['emailAddress'] ?? '') !== '');
    }

    /**
     * Delivery address changed in the PayPal popup (onShippingAddressChange): shipping costs for the delivery country
     *
     * The delivery country is taken from GetPaymentIntent (never from the data of the PayPal SDK). The shipping costs
     * are calculated for it (current method if available, otherwise the cheapest) and the payment intent is updated
     * with PatchPaymentIntent if the amount changed. Without a delivery country in the intent nothing changes.
     *
     * @param Quote $quote
     * @return void
     * @throws LocalizedException the delivery country is not possible (PayPal rejects the address then)
     */
    public function changeShippingCountry(Quote $quote): void
    {
        if (!$this->isStarted($quote)) {
            throw new LocalizedException(__('Your PayPal Express session has expired. Please start PayPal Express again.'));
        }
        if ($quote->isVirtual()) {
            return;
        }

        $intent = $this->readIntent($quote);
        $payPalAddress = $intent['redirectPaymentMethodSpecificOutput']['paymentProduct840SpecificOutput']
            ['shippingAddress'] ?? [];
        $country = is_array($payPalAddress) ? strtoupper((string)($payPalAddress['countryCode'] ?? '')) : '';
        if ($country === '') {
            return;
        }

        $method = $quote->getPayment()->getMethodInstance();
        if (!$method->canUseForCountry($country)) {
            throw new LocalizedException(__('PayPal Express is not available for deliveries to this country.'));
        }

        $shippingAddress = $quote->getShippingAddress();
        $shippingAddress->setCountryId($country);
        foreach (['zip' => 'postcode', 'city' => 'city'] as $payPalField => $field) {
            if ((string)($payPalAddress[$payPalField] ?? '') !== '') {
                $shippingAddress->setData($field, (string)$payPalAddress[$payPalField]);
            }
        }
        $shippingAddress->removeAllShippingRates();
        $shippingAddress->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();

        $rate = $this->getShippingRateForCountryChange($quote);
        if ($rate === null) {
            throw new LocalizedException(__('There is no shipping to this country.'));
        }
        if ($shippingAddress->getShippingMethod() !== $rate) {
            $this->applyShippingMethod($quote, $rate);
            $quote->setTotalsCollectedFlag(false);
            $quote->collectTotals();
        }
        $this->quoteRepository->save($quote);
        $this->updatePaymentIntent($quote);
    }

    /**
     * Standard shipping costs for the start of PayPal Express, so PayPal shows the amount including shipping
     *
     * Without delivery country (no shipping estimate in the cart) the default country of the shop is used. The
     * current shipping method stays if it is available, otherwise the cheapest one is chosen. The delivery country of
     * PayPal follows with onShippingAddressChange (changeShippingCountry) or on the return.
     *
     * @param Quote $quote
     * @return void
     */
    private function preselectDefaultShipping(Quote $quote): void
    {
        if ($quote->isVirtual()) {
            return;
        }
        $shippingAddress = $quote->getShippingAddress();
        if ((string)$shippingAddress->getCountryId() === '') {
            $country = (string)$this->directoryHelper->getDefaultCountry($quote->getStoreId());
            if ($country === '') {
                return;
            }
            $shippingAddress->setCountryId($country);
        }
        $shippingAddress->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();

        $rate = $this->getShippingRateForCountryChange($quote);
        if ($rate !== null && $shippingAddress->getShippingMethod() !== $rate) {
            $this->applyShippingMethod($quote, $rate);
            $quote->setTotalsCollectedFlag(false);
            $quote->collectTotals();
        }
    }

    /**
     * Returns the current shipping method if it is available, otherwise the cheapest one, null if there is none
     *
     * @param Quote $quote
     * @return string|null
     */
    private function getShippingRateForCountryChange(Quote $quote): ?string
    {
        $current = (string)$quote->getShippingAddress()->getShippingMethod();
        $cheapest = null;
        $cheapestPrice = null;
        foreach ($quote->getShippingAddress()->getGroupedAllShippingRates() as $carrierRates) {
            foreach ($carrierRates as $rate) {
                if ($rate->getErrorMessage()) {
                    continue;
                }
                $code = (string)$rate->getCode();
                if ($code === $current) {
                    return $code;
                }
                if ($cheapestPrice === null || (float)$rate->getPrice() < $cheapestPrice) {
                    $cheapest = $code;
                    $cheapestPrice = (float)$rate->getPrice();
                }
            }
        }
        return $cheapest;
    }

    /**
     * Sets the shipping method chosen on the review page
     *
     * @param Quote $quote
     * @param string $shippingMethod carrier_method
     * @return void
     * @throws LocalizedException
     */
    public function setShippingMethod(Quote $quote, string $shippingMethod): void
    {
        $this->assertApproved($quote);
        if ($quote->isVirtual()) {
            return;
        }

        $shippingAddress = $quote->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true);
        $shippingAddress->collectShippingRates();
        if (!$shippingAddress->getShippingRateByCode($shippingMethod)) {
            throw new LocalizedException(__('The requested shipping method is not available.'));
        }
        $this->applyShippingMethod($quote, $shippingMethod);

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $this->quoteRepository->save($quote);
        // PayPal shows the new amount (shipping costs) right away, not only when the order is placed
        $this->updatePaymentIntent($quote);
    }

    /**
     * Sets the shipping method on the shipping address and on the shipping assignment of the quote
     *
     * The quote of the checkout session is loaded with the cart repository, which adds a shipping assignment with
     * the shipping method of that moment. QuoteRepository::save() writes this assignment back to the address, so
     * without updating it the previous shipping method would be restored (same as Magento\Paypal\Model\Express\Checkout).
     *
     * @param Quote $quote
     * @param string|null $shippingMethod carrier_method, null to reset
     * @return void
     */
    private function applyShippingMethod(Quote $quote, ?string $shippingMethod): void
    {
        $shippingAddress = $quote->getShippingAddress();
        $shippingAddress->setShippingMethod($shippingMethod);
        $shippingAddress->setCollectShippingRates(true);

        $extensionAttributes = $quote->getExtensionAttributes();
        $assignments = $extensionAttributes ? $extensionAttributes->getShippingAssignments() : null;
        foreach ($assignments ?: [] as $assignment) {
            $assignment->getShipping()->setMethod($shippingMethod);
        }
    }

    /**
     * Places the order with PayPal Express
     *
     * The payment intent is updated before if the order total changed since PayPal (e.g. shipping costs).
     * Like for the other redirect methods, the order stays in pending_payment until PAYONE authorizes the payment.
     * The addresses must be complete (Model\Express\Checkout::isAddressComplete(), address page otherwise).
     *
     * @param Quote $quote
     * @return Order
     * @throws LocalizedException
     */
    public function place(Quote $quote): Order
    {
        $this->assertApproved($quote);
        if (!$this->isAddressComplete($quote)) {
            throw new LocalizedException(__('Please complete your address.'));
        }
        if (!$quote->isVirtual() && !$quote->getShippingAddress()->getShippingMethod()) {
            throw new LocalizedException(__('Please choose a shipping method.'));
        }

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $this->updatePaymentIntent($quote);

        if (!$quote->getCustomerId()) {
            $this->prepareGuestQuote($quote);
        }
        $this->ignoreAddressValidation($quote);

        $this->eventManager->dispatch('checkout_submit_before', ['quote' => $quote]);
        $order = $this->quoteManagement->submit($quote);
        if (!$order instanceof Order) {
            throw new LocalizedException(
                __('A server error stopped your order from being placed. Please try to place your order again.')
            );
        }

        $this->checkoutSession->setLastQuoteId($quote->getId());
        $this->checkoutSession->setLastSuccessQuoteId($quote->getId());
        $this->checkoutSession->setLastOrderId($order->getId());
        $this->checkoutSession->setLastRealOrderId($order->getIncrementId());
        $this->checkoutSession->setLastOrderStatus($order->getStatus());
        $this->eventManager->dispatch('checkout_submit_all_after', ['order' => $order, 'quote' => $quote]);

        return $order;
    }

    /**
     * Ends PayPal Express without order (cancelled at PayPal or by the customer): removes the payment intent
     *
     * @param Quote $quote
     * @return void
     */
    public function cancel(Quote $quote): void
    {
        if ($quote->getPayment()->getMethod() !== Payone::METHOD_PAYPAL_EXPRESS) {
            return;
        }
        $this->resetState($quote);
        $quote->getPayment()->setMethod(null);
        $this->quoteRepository->save($quote);
    }

    /**
     * Returns if PayPal Express was started for the quote (payment intent created)
     *
     * @param Quote $quote
     * @return bool
     */
    public function isStarted(Quote $quote): bool
    {
        $payment = $quote->getPayment();
        return $payment->getMethod() === Payone::METHOD_PAYPAL_EXPRESS
            && (string)$payment->getAdditionalInformation(PayPalExpress::KEY_PAYMENT_INTENT_ID) !== '';
    }

    /**
     * Returns if the customer approved the payment at PayPal - the review page can be shown
     *
     * @param Quote $quote
     * @return bool
     */
    public function isApproved(Quote $quote): bool
    {
        return $this->isStarted($quote) && (bool)$quote->getPayment()->getAdditionalInformation(PayPalExpress::KEY_APPROVED);
    }

    /**
     * Throws an exception if the PayPal Express payment of the quote is not approved
     *
     * @param Quote $quote
     * @return void
     * @throws LocalizedException
     */
    private function assertApproved(Quote $quote): void
    {
        if (!$this->isApproved($quote)) {
            throw new LocalizedException(__('Your PayPal Express session has expired. Please start PayPal Express again.'));
        }
    }

    /**
     * Removes the payment intent and the approval of a previous PayPal Express attempt from the quote payment
     *
     * @param Quote $quote
     * @return void
     */
    private function resetState(Quote $quote): void
    {
        $payment = $quote->getPayment();
        $payment->unsAdditionalInformation(PayPalExpress::KEY_PAYMENT_INTENT_ID);
        $payment->unsAdditionalInformation(PayPalExpress::KEY_INTENT_PAYMENT_ID);
        $payment->unsAdditionalInformation(PayPalExpress::KEY_INTENT_AMOUNT);
        $payment->unsAdditionalInformation(PayPalExpress::KEY_APPROVED);
    }

    /**
     * Sends the current amount and cart to the payment intent if the amount changed since the last call
     *
     * @param Quote $quote
     * @return void
     * @throws LocalizedException
     */
    private function updatePaymentIntent(Quote $quote): void
    {
        $payment = $quote->getPayment();
        $amountKey = $this->getAmountKey($quote);
        if ($payment->getAdditionalInformation(PayPalExpress::KEY_INTENT_AMOUNT) === $amountKey) {
            return;
        }

        try {
            $this->commandPool->get('patch_payment_intent')->execute(['quote' => $quote]);
        } catch (CommandException $e) {
            throw new LocalizedException(__('The PayPal Express payment could not be updated. Please try again.'), $e);
        }
        $payment->setAdditionalInformation(PayPalExpress::KEY_INTENT_AMOUNT, $amountKey);
        $this->quoteRepository->save($quote);
    }

    /**
     * Returns amount and currency of the quote as compared with the payment intent, e.g. "12345 EUR"
     *
     * @param Quote $quote
     * @return string
     */
    private function getAmountKey(Quote $quote): string
    {
        $amountOfMoney = $this->cartBuilder->getAmountOfMoney($quote);
        return $amountOfMoney['amount'].' '.$amountOfMoney['currencyCode'];
    }

    /**
     * Takes email and addresses of the PayPal account into the quote
     *
     * The billing address of the intent has no name, it gets the name of the PayPal account. Without billing address
     * (depends on the PayPal account) the shipping address is used for both.
     *
     * @param Quote $quote
     * @param array $payPal paymentProduct840SpecificOutput of the payment intent
     * @return void
     */
    private function importAddresses(Quote $quote, array $payPal): void
    {
        $account = $payPal['customerAccount'] ?? [];
        $email = (string)($account['emailAddress'] ?? '');
        $shippingData = $payPal['shippingAddress'] ?? [];
        $billingData = $this->completeBillingAddress($payPal['billingAddress'] ?? [], $shippingData);

        $accountName = [
            'firstName' => (string)($account['firstName'] ?? ''),
            'surname' => (string)($account['surname'] ?? ''),
        ];
        if ($accountName['firstName'] === '' && $accountName['surname'] === '') {
            $accountName = $shippingData['name'] ?? [];
        }
        $shippingName = !empty($shippingData['name']) ? $shippingData['name'] : $accountName;

        if ($email === '') {
            $email = (string)($quote->getCustomerEmail() ?: $quote->getBillingAddress()->getEmail());
        }
        if (!$quote->getCustomerId()) {
            $quote->setCustomerEmail($email);
        }

        $billingAddress = $quote->getBillingAddress();
        $this->fillAddress($quote, $billingAddress, $billingData, $accountName, (string)($account['companyName'] ?? ''));
        $billingAddress->setEmail($email);

        if (!$quote->isVirtual()) {
            $shippingAddress = $quote->getShippingAddress();
            $this->fillAddress(
                $quote,
                $shippingAddress,
                !empty($shippingData['countryCode']) ? $shippingData : $billingData,
                $shippingName,
                (string)($shippingData['companyName'] ?? $account['companyName'] ?? '')
            );
            $shippingAddress->setEmail($email);
            $shippingAddress->setSameAsBilling(0);
            $shippingAddress->setCollectShippingRates(true);
        }

        // PayPal sends a phone number only if the merchant account is enabled for it
        $telephone = $this->findValue($payPal, 'phoneNumber');
        if (is_scalar($telephone) && trim((string)$telephone) !== '') {
            foreach ($this->getAddresses($quote) as $address) {
                $address->setTelephone(trim((string)$telephone));
            }
        }
    }

    /**
     * Returns the billing address of PayPal, the address of the shipping address only if PayPal sent no address data
     *
     * PayPal returns a billing address only if the merchant account is enabled for it, otherwise often only the
     * country. Without street, zip and city the address fields are taken completely from the shipping address (the
     * name stays the one of the PayPal account).
     *
     * @param array $billingData PAYONE billing address
     * @param array $shippingData PAYONE shipping address
     * @return array
     */
    private function completeBillingAddress(array $billingData, array $shippingData): array
    {
        $hasAddress = static fn (array $data): bool => trim((string)($data['street'] ?? '')) !== ''
            || trim((string)($data['zip'] ?? '')) !== ''
            || trim((string)($data['city'] ?? '')) !== '';

        if (!empty($billingData['countryCode']) && $hasAddress($billingData)) {
            return $billingData;
        }
        if (empty($shippingData['countryCode']) || !$hasAddress($shippingData)) {
            return empty($billingData['countryCode']) ? $shippingData : $billingData;
        }
        foreach (['street', 'houseNumber', 'additionalInfo', 'zip', 'city', 'state', 'countryCode'] as $field) {
            $billingData[$field] = $shippingData[$field] ?? null;
        }
        return $billingData;
    }

    /**
     * Fills a quote address with a PAYONE address
     *
     * Magento has no fields for house number and additional info: street line 1 is "street house number", line 2 the
     * additional info. The address is not linked to the customer's address book.
     *
     * @param Quote $quote
     * @param Address $address
     * @param array $data PAYONE address: street, houseNumber, additionalInfo, zip, city, state, countryCode
     * @param array $name PAYONE name: firstName, surname, title
     * @param string $company
     * @return void
     */
    private function fillAddress(Quote $quote, Address $address, array $data, array $name, string $company): void
    {
        $street = [trim(($data['street'] ?? '').' '.($data['houseNumber'] ?? ''))];
        if (!empty($data['additionalInfo'])) {
            $street[] = (string)$data['additionalInfo'];
        }
        $countryId = strtoupper((string)($data['countryCode'] ?? ''));

        $address->setCustomerAddressId(null);
        $address->setSaveInAddressBook(0);
        if ($quote->getCustomerId()) {
            $address->setCustomerId($quote->getCustomerId());
        }
        $address->setPrefix(!empty($name['title']) ? (string)$name['title'] : null);
        $address->setFirstname((string)($name['firstName'] ?? ''));
        $address->setMiddlename(null);
        $address->setLastname((string)($name['surname'] ?? ''));
        $address->setCompany($company !== '' ? $company : null);
        $address->setStreet($street);
        $address->setPostcode((string)($data['zip'] ?? ''));
        $address->setCity((string)($data['city'] ?? ''));
        $address->setCountryId($countryId);
        $this->setRegion($address, (string)($data['state'] ?? ''), $countryId);
    }

    /**
     * Sets region id and name from the state code of PAYONE (ISO 3166-2 subdivision without country)
     *
     * @param Address $address
     * @param string $state
     * @param string $countryId
     * @return void
     */
    private function setRegion(Address $address, string $state, string $countryId): void
    {
        $address->setRegionId(null);
        $address->setRegion($state !== '' ? $state : null);
        if ($state === '' || $countryId === '') {
            return;
        }
        $region = $this->regionFactory->create();
        $region->loadByCode($state, $countryId);
        if (!$region->getId()) {
            $region = $this->regionFactory->create();
            $region->loadByName($state, $countryId);
        }
        if ($region->getId()) {
            $address->setRegionId((int)$region->getId());
            $address->setRegion((string)$region->getName());
        }
    }

    /**
     * Keeps the chosen shipping method if it is still available for the PayPal address, otherwise the only
     * available one is chosen - with several the customer chooses on the review page
     *
     * @param Quote $quote
     * @return void
     */
    private function preselectShippingMethod(Quote $quote): void
    {
        $shippingAddress = $quote->getShippingAddress();
        $rates = [];
        foreach ($shippingAddress->getGroupedAllShippingRates() as $carrierRates) {
            foreach ($carrierRates as $rate) {
                if (!$rate->getErrorMessage()) {
                    $rates[] = (string)$rate->getCode();
                }
            }
        }

        $current = (string)$shippingAddress->getShippingMethod();
        if ($current !== '' && in_array($current, $rates, true)) {
            return;
        }
        $this->applyShippingMethod($quote, count($rates) === 1 ? $rates[0] : null);
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
    }

    /**
     * Guest order: customer data from the billing address (the email of PayPal is already set)
     *
     * @param Quote $quote
     * @return void
     */
    private function prepareGuestQuote(Quote $quote): void
    {
        $billingAddress = $quote->getBillingAddress();
        $quote->setCheckoutMethod(Onepage::METHOD_GUEST);
        $quote->setCustomerId(null);
        $quote->setCustomerEmail($quote->getCustomerEmail() ?: $billingAddress->getEmail());
        $quote->setCustomerFirstname($billingAddress->getFirstname());
        $quote->setCustomerLastname($billingAddress->getLastname());
        $quote->setCustomerIsGuest(true);
        $quote->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID);
    }

    /**
     * PayPal does not return all fields Magento requires (e.g. the phone number), the addresses are verified by PayPal
     *
     * @param Quote $quote
     * @return void
     */
    private function ignoreAddressValidation(Quote $quote): void
    {
        $quote->getBillingAddress()->setShouldIgnoreValidation(true);
        if (!$quote->isVirtual()) {
            $quote->getShippingAddress()->setShouldIgnoreValidation(true);
        }
    }
}
