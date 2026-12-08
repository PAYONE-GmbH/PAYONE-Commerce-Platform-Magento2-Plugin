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

namespace Payone\CommercePlatform\Test\Unit\Model\Express;

use Magento\Checkout\Model\Session;
use Magento\Customer\Api\AddressMetadataInterface;
use Magento\Customer\Api\Data\AttributeMetadataInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Directory\Model\Region;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Directory\Model\RegionFactory;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\TestFramework\Unit\Helper\MockCreationTrait;
use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Command\CommandException;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\Command\Result\ArrayResult;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Model\Checks\Composite;
use Magento\Payment\Model\Checks\SpecificationFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Rate;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Model\Order;
use Payone\CommercePlatform\Gateway\AmountConverter;
use Payone\CommercePlatform\Gateway\Request\LineItemsBuilder;
use Payone\CommercePlatform\Gateway\Request\PaymentIntent\CartBuilder;
use Payone\CommercePlatform\Gateway\Request\ReturnUrl;
use Payone\CommercePlatform\Model\Express\Checkout;
use Payone\CommercePlatform\Model\Express\PayPalDataMissingException;
use Payone\CommercePlatform\Model\Method\PayPalExpress;
use Payone\CommercePlatform\Model\PayPal\SdkConfig;
use Payone\CommercePlatform\Test\Unit\Helper\OrderMockTrait;
use Payone\CommercePlatform\Test\Unit\Helper\PaymentMethodTrait;
use Payone\CommercePlatform\Test\Unit\Helper\QuoteMockTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The checkout session has only magic setters, so it is always a mock (also where nothing is expected of it)
 */
#[AllowMockObjectsWithoutExpectations]
class CheckoutTest extends TestCase
{
    use MockCreationTrait;
    use OrderMockTrait;
    use PaymentMethodTrait;
    use QuoteMockTrait;

    /**
     * Address with all required fields (phone number not required by default)
     */
    private const COMPLETE_ADDRESS = [
        'firstname' => 'John',
        'lastname' => 'Doe',
        'street' => 'Main Street 1',
        'postcode' => '24103',
        'city' => 'Kiel',
        'country_id' => 'DE',
    ];

    private const INTENT_STARTED = [
        PayPalExpress::KEY_PAYMENT_INTENT_ID => 'a54749ff',
        PayPalExpress::KEY_INTENT_PAYMENT_ID => 'PP2000A6CC1A9R00',
        PayPalExpress::KEY_INTENT_AMOUNT => '3000 EUR',
    ];

    /**
     * @var array commands executed: [name, subject]
     */
    private array $executed = [];

    /**
     * @var array results of the commands by name: array (body) or \Exception
     */
    private array $commandResults = [];

    /**
     * Collaborators of Checkout: stubs unless a test sets a mock with expectations before createCheckout()
     */
    private ?CartRepositoryInterface $quoteRepository = null;
    private ?QuoteManagement $quoteManagement = null;
    private ?Session $checkoutSession = null;
    private ?ManagerInterface $eventManager = null;

    private function createCheckout(): Checkout
    {
        $commandPool = $this->createStub(CommandPoolInterface::class);
        $commandPool->method('get')->willReturnCallback(function (string $name) {
            $command = $this->createStub(CommandInterface::class);
            $command->method('execute')->willReturnCallback(function (array $subject) use ($name) {
                $this->executed[] = [$name, $subject];
                $result = $this->commandResults[$name] ?? [];
                if ($result instanceof \Closure) {
                    $result = $result();
                }
                if ($result instanceof \Exception) {
                    throw $result;
                }
                return new ArrayResult($result);
            });
            return $command;
        });

        $this->quoteRepository ??= $this->createStub(CartRepositoryInterface::class);
        $this->quoteManagement ??= $this->createStub(QuoteManagement::class);
        $this->checkoutSession ??= $this->createSession();
        $this->eventManager ??= $this->createStub(ManagerInterface::class);

        $specification = $this->createStub(Composite::class);
        $specification->method('isApplicable')->willReturn(true);
        $specificationFactory = $this->createStub(SpecificationFactory::class);
        $specificationFactory->method('create')->willReturn($specification);

        $region = $this->createPartialStub(Region::class, ['loadByCode', 'getId']);
        $region->method('getId')->willReturnCallback(static fn () => $region->getData('region_id'));
        $region->method('loadByCode')->willReturnCallback(
            static function (string $code, string $countryId) use ($region) {
                if ($code === 'CA' && $countryId === 'US') {
                    $region->setData(['region_id' => 12, 'name' => 'California']);
                }
                return $region;
            }
        );
        $regionFactory = $this->createStub(RegionFactory::class);
        $regionFactory->method('create')->willReturn($region);

        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(static fn (string $path) => 'https://shop.test/'.$path.'/');

        return new Checkout(
            $commandPool,
            $this->quoteRepository,
            $this->quoteManagement,
            $this->checkoutSession,
            $specificationFactory,
            $regionFactory,
            $this->eventManager,
            $url,
            new CartBuilder(new AmountConverter(), new LineItemsBuilder(new AmountConverter())),
            $this->createAddressMetadata(),
            $this->createDirectoryHelper(),
            [0, 0]
        );
    }

    private function createDirectoryHelper(): DirectoryHelper
    {
        $helper = $this->createStub(DirectoryHelper::class);
        $helper->method('isZipCodeOptional')->willReturnCallback(static fn (string $country) => $country === 'IE');
        $helper->method('isRegionRequired')->willReturnCallback(static fn (string $country) => $country === 'US');
        $helper->method('getDefaultCountry')->willReturn('DE');
        return $helper;
    }

    /**
     * Phone number required or optional, like the customer configuration
     *
     * @var bool
     */
    private bool $telephoneRequired = false;

    private function createAddressMetadata(): AddressMetadataInterface
    {
        $attribute = $this->createStub(AttributeMetadataInterface::class);
        $attribute->method('isRequired')->willReturnCallback(fn () => $this->telephoneRequired);
        $metadata = $this->createStub(AddressMetadataInterface::class);
        $metadata->method('getAttributeMetadata')->willReturn($attribute);
        return $metadata;
    }

    /**
     * @return Session&MockObject
     */
    private function createSession(): Session
    {
        return $this->createPartialMockWithReflection(
            Session::class,
            ['setLastQuoteId', 'setLastSuccessQuoteId', 'setLastOrderId', 'setLastRealOrderId', 'setLastOrderStatus']
        );
    }

    private function createMethod(): PayPalExpress
    {
        return new PayPalExpress(
            ...$this->methodArguments(['active' => '1']),
            returnUrl: $this->createStub(ReturnUrl::class),
            sdkConfig: $this->createStub(SdkConfig::class)
        );
    }

    /**
     * @param array $additionalInformation of the quote payment
     * @param array $quoteData
     * @param Address|null $shippingAddress
     * @param Address|null $billingAddress
     * @return Quote
     */
    private function createExpressQuote(
        array $additionalInformation = [],
        array $quoteData = [],
        ?Address $shippingAddress = null,
        ?Address $billingAddress = null
    ): Quote {
        $payment = $this->createQuotePayment(
            $additionalInformation ? 'payone_cp_paypalexpress' : null,
            $additionalInformation,
            $this->createMethod()
        );
        return $this->createQuote(
            array_merge(['grand_total' => 30.00], $quoteData),
            $payment,
            $billingAddress ?? $this->createQuoteAddress(),
            $shippingAddress ?? $this->createShippingAddress([]),
            [$this->createQuoteItem(['name' => 'Shirt', 'sku' => 'shirt', 'qty' => 1, 'price_incl_tax' => 30.00])]
        );
    }

    /**
     * @param string[] $rateCodes available shipping rates
     * @param array $data
     * @return Address
     */
    private function createShippingAddress(array $rateCodes, array $data = []): Address
    {
        $rates = [];
        foreach ($rateCodes as $code) {
            $rate = $this->createPartialStub(Rate::class, ['getAddress']);
            $rate->setData('code', $code);
            $rates[] = $rate;
        }
        $address = $this->createQuoteAddress(
            $data,
            ['getGroupedAllShippingRates', 'collectShippingRates', 'getShippingRateByCode', 'removeAllShippingRates']
        );
        $address->method('getGroupedAllShippingRates')->willReturn($rates ? ['carrier' => $rates] : []);
        $address->method('collectShippingRates')->willReturnSelf();
        $address->method('getShippingRateByCode')->willReturnCallback(
            static fn (string $code) => in_array($code, $rateCodes, true) ? $rates[array_search($code, $rateCodes, true)] : false
        );
        return $address;
    }

    public function testCanStartChecksQuoteAndMethod(): void
    {
        $checkout = $this->createCheckout();

        $this->assertTrue($checkout->canStart($this->createExpressQuote(), $this->createMethod()));
        $this->assertFalse($checkout->canStart($this->createExpressQuote([], ['has_error' => true]), $this->createMethod()));
        $this->assertFalse($checkout->canStart($this->createExpressQuote([], ['is_multi_shipping' => 1]), $this->createMethod()));

        $inactive = new PayPalExpress(
            ...$this->methodArguments(['active' => '0']),
            returnUrl: $this->createStub(ReturnUrl::class),
            sdkConfig: $this->createStub(SdkConfig::class)
        );
        $this->assertFalse($checkout->canStart($this->createExpressQuote(), $inactive));
    }

    public function testStartCreatesThePaymentIntent(): void
    {
        $this->commandResults['create_payment_intent'] = [
            'paymentIntentOutput' => [
                'paymentIntentId' => 'a54749ff',
                'paymentId' => 'PP2000A6CC1A9R00',
                'redirectPaymentMethodSpecificOutput' => [
                    'redirectData' => ['redirectURL' => 'https://paypal.test/checkoutnow?token=EC-1'],
                ],
            ],
        ];
        $quote = $this->createExpressQuote();
        $quote->getPayment()->setAdditionalInformation(PayPalExpress::KEY_APPROVED, true); // previous attempt
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->quoteRepository->expects($this->once())->method('save')->with($quote);
        $checkout = $this->createCheckout();

        $this->assertSame('https://paypal.test/checkoutnow?token=EC-1', $checkout->start($quote));

        $this->assertSame('create_payment_intent', $this->executed[0][0]);
        $this->assertSame('https://shop.test/payone_cp/express/returned/', $this->executed[0][1]['return_url']);
        $this->assertFalse($this->executed[0][1]['javascript_sdk']);
        $payment = $quote->getPayment();
        $this->assertSame('payone_cp_paypalexpress', $payment->getMethod());
        $this->assertSame(self::INTENT_STARTED, $payment->getAdditionalInformation());
        $this->assertTrue($checkout->isStarted($quote));
        $this->assertFalse($checkout->isApproved($quote));
    }

    public function testStartPreselectsTheStandardShippingOfTheDefaultCountry(): void
    {
        $this->commandResults['create_payment_intent'] = [
            'paymentIntentOutput' => [
                'paymentIntentId' => 'a54749ff',
                'redirectPaymentMethodSpecificOutput' => [
                    'redirectData' => ['redirectURL' => 'https://paypal.test/checkoutnow?token=EC-1'],
                ],
            ],
        ];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate']);
        $quote = $this->createExpressQuote([], [], $shippingAddress);

        $this->createCheckout()->start($quote);

        $this->assertSame('DE', $shippingAddress->getCountryId());
        $this->assertSame('flatrate_flatrate', $shippingAddress->getShippingMethod());
    }

    public function testStartKeepsTheCountryOfTheShippingEstimate(): void
    {
        $this->commandResults['create_payment_intent'] = [
            'paymentIntentOutput' => [
                'paymentIntentId' => 'a54749ff',
                'redirectPaymentMethodSpecificOutput' => [
                    'redirectData' => ['redirectURL' => 'https://paypal.test/checkoutnow?token=EC-1'],
                ],
            ],
        ];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate'], ['country_id' => 'AT']);
        $quote = $this->createExpressQuote([], [], $shippingAddress);

        $this->createCheckout()->start($quote);

        $this->assertSame('AT', $shippingAddress->getCountryId());
        $this->assertSame('flatrate_flatrate', $shippingAddress->getShippingMethod());
    }

    public function testStartFailsWithoutRedirectUrl(): void
    {
        $this->commandResults['create_payment_intent'] = ['paymentIntentOutput' => ['paymentIntentId' => 'a54749ff']];
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->quoteRepository->expects($this->never())->method('save');
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $checkout->start($this->createExpressQuote());
    }

    public function testStartFailsOnApiError(): void
    {
        $this->commandResults['create_payment_intent'] = new CommandException(__('INVALID_REQUEST'));
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('PayPal Express could not be started.');
        $checkout->start($this->createExpressQuote());
    }

    public function testSdkStartReturnsThePayPalOrderIdOfTheIntent(): void
    {
        $this->commandResults['create_payment_intent'] = [
            'paymentIntentOutput' => [
                'paymentIntentId' => 'a54749ff',
                'paymentId' => 'PP2000A6CC1A9R00',
                'redirectPaymentMethodSpecificOutput' => [
                    'paymentProduct840SpecificOutput' => ['payPalTransactionId' => '5O190127TN364715T'],
                ],
            ],
        ];
        $quote = $this->createExpressQuote();
        $checkout = $this->createCheckout();

        $this->assertSame(['orderId' => '5O190127TN364715T'], $checkout->startSdk($quote));

        $this->assertTrue($this->executed[0][1]['javascript_sdk']);
        $this->assertSame(self::INTENT_STARTED, $quote->getPayment()->getAdditionalInformation());
        $this->assertTrue($checkout->isStarted($quote));
    }

    public function testSdkStartTakesThePayPalOrderIdFromTheRedirectUrl(): void
    {
        $this->commandResults['create_payment_intent'] = [
            'paymentIntentOutput' => [
                'paymentIntentId' => 'a54749ff',
                'redirectPaymentMethodSpecificOutput' => [
                    'redirectData' => ['redirectURL' => 'https://www.sandbox.paypal.com/checkoutnow?token=8HR51472GV5547421'],
                ],
            ],
        ];

        $this->assertSame(['orderId' => '8HR51472GV5547421'], $this->createCheckout()->startSdk($this->createExpressQuote()));
    }

    public function testSdkStartFindsThePayPalOrderIdAnywhereInTheOutput(): void
    {
        $this->commandResults['create_payment_intent'] = [
            'paymentIntentOutput' => [
                'paymentIntentId' => 'a54749ff',
                'paymentOutput' => ['redirectPaymentMethodSpecificOutput' => ['payPalTransactionId' => '3C679366HH908993F']],
                'redirectPaymentMethodSpecificOutput' => [
                    'redirectData' => ['redirectURL' => 'https://www.paypal.com/checkoutnow?token=OTHER123456'],
                ],
            ],
        ];

        $this->assertSame(['orderId' => '3C679366HH908993F'], $this->createCheckout()->startSdk($this->createExpressQuote()));
    }

    public function testSdkStartFailsWithoutPayPalOrderIdInsteadOfRedirecting(): void
    {
        $this->commandResults['create_payment_intent'] = [
            'paymentIntentOutput' => [
                'paymentIntentId' => 'a54749ff',
                'redirectPaymentMethodSpecificOutput' => [
                    'redirectData' => ['redirectURL' => 'https://pay.payone.test/redirect?token=EC-1'],
                ],
            ],
        ];

        $this->expectException(LocalizedException::class);
        $this->createCheckout()->startSdk($this->createExpressQuote()); // no redirect to PayPal in the SDK flow
    }

    public function testSdkStartFailsWithoutPayPalOrderIdAndRedirect(): void
    {
        $this->commandResults['create_payment_intent'] = ['paymentIntentOutput' => ['paymentIntentId' => 'a54749ff']];
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->quoteRepository->expects($this->never())->method('save');
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $checkout->startSdk($this->createExpressQuote());
    }

    public function testStartFailsForMultiShipping(): void
    {
        $this->expectException(LocalizedException::class);
        $this->createCheckout()->start($this->createExpressQuote([], ['is_multi_shipping' => 1]));
    }

    public function testReturnTakesTheAddressesOfPayPal(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'paymentIntentId' => 'a54749ff',
            'paymentId' => 'PP2000A6CC1A9R01',
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProductId' => 840,
                'paymentProduct840SpecificOutput' => [
                    'billingAddress' => [
                        'street' => 'Main Street',
                        'houseNumber' => '1',
                        'zip' => '90210',
                        'city' => 'Beverly Hills',
                        'state' => 'CA',
                        'countryCode' => 'US',
                    ],
                    'customerAccount' => [
                        'firstName' => 'John',
                        'surname' => 'Doe',
                        'emailAddress' => 'john@example.com',
                    ],
                    'shippingAddress' => [
                        'name' => ['firstName' => 'Jane', 'surname' => 'Doe'],
                        'street' => 'Coral Avenue',
                        'houseNumber' => '3',
                        'additionalInfo' => 'Apartment 203',
                        'zip' => '24103',
                        'city' => 'Kiel',
                        'countryCode' => 'de',
                    ],
                ],
            ],
        ];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate']);
        $billingAddress = $this->createQuoteAddress();
        $quote = $this->createExpressQuote(self::INTENT_STARTED, [], $shippingAddress, $billingAddress);
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->quoteRepository->expects($this->once())->method('save')->with($quote);
        $checkout = $this->createCheckout();

        $this->assertTrue($checkout->returnFromPayPal($quote));

        $this->assertSame('john@example.com', $quote->getCustomerEmail());
        $this->assertSame('John', $billingAddress->getFirstname());
        $this->assertSame('Doe', $billingAddress->getLastname());
        $this->assertSame(['Main Street 1'], $billingAddress->getStreet());
        $this->assertSame('US', $billingAddress->getCountryId());
        $this->assertSame(12, $billingAddress->getData('region_id'));
        $this->assertSame('California', $billingAddress->getData('region'));
        $this->assertSame('john@example.com', $billingAddress->getEmail());

        $this->assertSame('Jane', $shippingAddress->getFirstname());
        $this->assertSame(['Coral Avenue 3', 'Apartment 203'], $shippingAddress->getStreet());
        $this->assertSame('24103', $shippingAddress->getPostcode());
        $this->assertSame('Kiel', $shippingAddress->getCity());
        $this->assertSame('DE', $shippingAddress->getCountryId());
        $this->assertNull($shippingAddress->getData('region_id'));
        $this->assertSame(0, $shippingAddress->getSaveInAddressBook());
        // the only shipping rate is chosen
        $this->assertSame('flatrate_flatrate', $shippingAddress->getShippingMethod());

        $this->assertTrue($checkout->isApproved($quote));
        $this->assertSame('PP2000A6CC1A9R01', $quote->getPayment()->getAdditionalInformation(PayPalExpress::KEY_INTENT_PAYMENT_ID));
    }

    public function testReturnWithoutBillingAddressUsesTheShippingAddress(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProduct840SpecificOutput' => [
                    'customerAccount' => ['emailAddress' => 'jane@example.com'],
                    'shippingAddress' => [
                        'name' => ['firstName' => 'Jane', 'surname' => 'Doe'],
                        'street' => 'Coral Avenue 3',
                        'zip' => '24103',
                        'city' => 'Kiel',
                        'countryCode' => 'DE',
                    ],
                ],
            ],
        ];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate', 'tablerate_bestway']);
        $billingAddress = $this->createQuoteAddress();
        $quote = $this->createExpressQuote(self::INTENT_STARTED, [], $shippingAddress, $billingAddress);

        $this->assertTrue($this->createCheckout()->returnFromPayPal($quote));

        $this->assertSame('Jane', $billingAddress->getFirstname());
        $this->assertSame(['Coral Avenue 3'], $billingAddress->getStreet());
        $this->assertSame('DE', $billingAddress->getCountryId());
        // several shipping rates: the customer chooses on the review page
        $this->assertNull($shippingAddress->getShippingMethod());
    }

    public function testReturnWithBillingCountryOnlyTakesTheAddressOfTheShippingAddress(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProduct840SpecificOutput' => [
                    'billingAddress' => ['countryCode' => 'DE'],
                    'customerAccount' => ['emailAddress' => 'john@example.com', 'firstName' => 'John', 'surname' => 'Doe'],
                    'shippingAddress' => [
                        'name' => ['firstName' => 'Jane', 'surname' => 'Doe'],
                        'street' => 'Coral Avenue',
                        'houseNumber' => '3',
                        'additionalInfo' => 'Apartment 203',
                        'zip' => '24103',
                        'city' => 'Kiel',
                        'countryCode' => 'DE',
                    ],
                ],
            ],
        ];
        $billingAddress = $this->createQuoteAddress();
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED,
            [],
            $this->createShippingAddress(['flatrate_flatrate']),
            $billingAddress
        );

        $this->assertTrue($this->createCheckout()->returnFromPayPal($quote));

        // name of the PayPal account, address of the shipping address
        $this->assertSame('John', $billingAddress->getFirstname());
        $this->assertSame(['Coral Avenue 3', 'Apartment 203'], $billingAddress->getStreet());
        $this->assertSame('24103', $billingAddress->getPostcode());
        $this->assertSame('Kiel', $billingAddress->getCity());
        $this->assertSame('DE', $billingAddress->getCountryId());
    }

    public function testReturnKeepsABillingAddressOfPayPalWithAddressData(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProduct840SpecificOutput' => [
                    'billingAddress' => ['street' => 'Main Street', 'houseNumber' => '1', 'city' => 'Berlin', 'countryCode' => 'DE'],
                    'customerAccount' => ['emailAddress' => 'john@example.com', 'firstName' => 'John', 'surname' => 'Doe'],
                    'shippingAddress' => ['street' => 'Coral Avenue 3', 'zip' => '24103', 'city' => 'Kiel', 'countryCode' => 'DE'],
                ],
            ],
        ];
        $billingAddress = $this->createQuoteAddress();
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED,
            [],
            $this->createShippingAddress(['flatrate_flatrate']),
            $billingAddress
        );

        $this->assertTrue($this->createCheckout()->returnFromPayPal($quote));

        $this->assertSame(['Main Street 1'], $billingAddress->getStreet());
        $this->assertSame('Berlin', $billingAddress->getCity());
        $this->assertSame('', $billingAddress->getPostcode());
    }

    public function testReturnTakesThePhoneNumberOfPayPal(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProduct840SpecificOutput' => [
                    'customerAccount' => ['emailAddress' => 'jane@example.com', 'phoneNumber' => '+49 431 99'],
                    'shippingAddress' => [
                        'street' => 'Coral Avenue 3',
                        'zip' => '24103',
                        'city' => 'Kiel',
                        'countryCode' => 'DE',
                    ],
                ],
            ],
        ];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate']);
        $billingAddress = $this->createQuoteAddress();
        $quote = $this->createExpressQuote(self::INTENT_STARTED, [], $shippingAddress, $billingAddress);
        $checkout = $this->createCheckout();

        $this->assertTrue($checkout->returnFromPayPal($quote));

        $this->assertSame('+49 431 99', $billingAddress->getTelephone());
        $this->assertSame('+49 431 99', $shippingAddress->getTelephone());
    }

    public function testReturnOfLoggedInCustomerKeepsTheCustomerEmail(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProduct840SpecificOutput' => [
                    'customerAccount' => ['emailAddress' => 'paypal@example.com', 'firstName' => 'John', 'surname' => 'Doe'],
                    'shippingAddress' => ['street' => 'Coral Avenue 3', 'zip' => '24103', 'city' => 'Kiel', 'countryCode' => 'DE'],
                ],
            ],
        ];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate']);
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED,
            ['customer_id' => 5, 'customer_email' => 'shop@example.com'],
            $shippingAddress
        );

        $this->createCheckout()->returnFromPayPal($quote);

        $this->assertSame('shop@example.com', $quote->getCustomerEmail());
        $this->assertSame(5, $shippingAddress->getCustomerId());
        $this->assertSame('John', $shippingAddress->getFirstname()); // no name at the shipping address
    }

    public function testReturnWithoutApprovalCancels(): void
    {
        $this->commandResults['get_payment_intent'] = ['paymentIntentId' => 'a54749ff'];
        $checkout = $this->createCheckout();
        $quote = $this->createExpressQuote(self::INTENT_STARTED);

        $this->assertFalse($checkout->returnFromPayPal($quote));

        $this->assertNull($quote->getPayment()->getMethod());
        $this->assertSame([], $quote->getPayment()->getAdditionalInformation());
    }

    public function testReturnAfterPopupApprovalReadsTheIntentAgainUntilThePayPalDataArrived(): void
    {
        $reads = 0;
        $this->commandResults['get_payment_intent'] = static function () use (&$reads) {
            $reads++;
            $intent = ['paymentIntentId' => 'a54749ff', 'paymentId' => 'PP2000A6CC1A9R00'];
            if ($reads < 2) {
                return $intent;
            }
            $intent['redirectPaymentMethodSpecificOutput']['paymentProduct840SpecificOutput'] = [
                'customerAccount' => ['emailAddress' => 'paypal@example.com', 'firstName' => 'John', 'surname' => 'Doe'],
                'shippingAddress' => ['street' => 'Coral Avenue 3', 'zip' => '24103', 'city' => 'Kiel', 'countryCode' => 'DE'],
            ];
            return $intent;
        };
        $quote = $this->createExpressQuote(self::INTENT_STARTED, [], $this->createShippingAddress(['flatrate_flatrate']));

        $this->assertTrue($this->createCheckout()->returnFromPayPal($quote, true));

        $this->assertSame(2, $reads);
        $this->assertTrue($quote->getPayment()->getAdditionalInformation(PayPalExpress::KEY_APPROVED));
    }

    public function testReturnAfterPopupApprovalWithoutPayPalDataResetsExpress(): void
    {
        $reads = 0;
        $this->commandResults['get_payment_intent'] = static function () use (&$reads) {
            $reads++;
            return ['paymentIntentId' => 'a54749ff'];
        };
        $quote = $this->createExpressQuote(self::INTENT_STARTED);

        try {
            $this->createCheckout()->returnFromPayPal($quote, true);
            $this->fail('PayPalDataMissingException expected');
        } catch (PayPalDataMissingException $e) {
            $this->assertStringStartsWith('PayPal has not yet sent', $e->getMessage());
        }

        $this->assertSame(3, $reads); // first read and two spaced further reads
        $this->assertNull($quote->getPayment()->getMethod());
    }

    public function testShippingCountryChangeUpdatesShippingAndIntent(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProduct840SpecificOutput' => [
                    'shippingAddress' => ['countryCode' => 'at', 'zip' => '1010', 'city' => 'Wien'],
                ],
            ],
        ];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate']);
        // shipping costs for AT: 35.00 instead of 30.00 sent to the intent
        $quote = $this->createExpressQuote(self::INTENT_STARTED, ['grand_total' => 35.00], $shippingAddress);

        $this->createCheckout()->changeShippingCountry($quote);

        $this->assertSame('3500 EUR', $quote->getPayment()->getAdditionalInformation(PayPalExpress::KEY_INTENT_AMOUNT));
        $this->assertSame('AT', $shippingAddress->getCountryId());
        $this->assertSame('1010', $shippingAddress->getPostcode());
        $this->assertSame('Wien', $shippingAddress->getCity());
        $this->assertSame('flatrate_flatrate', $shippingAddress->getShippingMethod());
        $this->assertSame(['get_payment_intent', 'patch_payment_intent'], array_column($this->executed, 0));
    }

    public function testShippingCountryChangeWithoutCountryInTheIntentChangesNothing(): void
    {
        $this->commandResults['get_payment_intent'] = ['paymentIntentId' => 'a54749ff'];
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate'], ['country_id' => 'DE']);
        $quote = $this->createExpressQuote(self::INTENT_STARTED, [], $shippingAddress);

        $this->createCheckout()->changeShippingCountry($quote);

        $this->assertSame('DE', $shippingAddress->getCountryId());
        $this->assertSame(['get_payment_intent'], array_column($this->executed, 0));
    }

    public function testShippingCountryChangeWithoutShippingIsRejected(): void
    {
        $this->commandResults['get_payment_intent'] = [
            'redirectPaymentMethodSpecificOutput' => [
                'paymentProduct840SpecificOutput' => ['shippingAddress' => ['countryCode' => 'JP']],
            ],
        ];
        $quote = $this->createExpressQuote(self::INTENT_STARTED, [], $this->createShippingAddress([]));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('There is no shipping to this country.');
        $this->createCheckout()->changeShippingCountry($quote);
    }

    public function testReturnWithoutStartFails(): void
    {
        $this->expectException(LocalizedException::class);
        $this->createCheckout()->returnFromPayPal($this->createExpressQuote());
    }

    public function testSetShippingMethod(): void
    {
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate', 'tablerate_bestway']);
        $quote = $this->createExpressQuote(self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true], [], $shippingAddress);
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->quoteRepository->expects($this->once())->method('save');
        $checkout = $this->createCheckout();

        $checkout->setShippingMethod($quote, 'tablerate_bestway');

        $this->assertSame('tablerate_bestway', $shippingAddress->getShippingMethod());
    }

    public function testSetShippingMethodUpdatesTheShippingAssignmentAndTheIntent(): void
    {
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate', 'tablerate_bestway'], ['shipping_method' => 'flatrate_flatrate']);
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true],
            ['grand_total' => 38.00],
            $shippingAddress
        );
        // shipping assignment of the cart repository with the shipping method at loading time
        $shipping = new class {
            private ?string $method = 'flatrate_flatrate';
            public function getMethod(): ?string
            {
                return $this->method;
            }
            public function setMethod(?string $method): void
            {
                $this->method = $method;
            }
        };
        $assignment = new class ($shipping) {
            public function __construct(private readonly object $shipping)
            {
            }
            public function getShipping(): object
            {
                return $this->shipping;
            }
        };
        $quote->setData('extension_attributes', new class ([$assignment]) {
            public function __construct(private readonly array $assignments)
            {
            }
            public function getShippingAssignments(): array
            {
                return $this->assignments;
            }
        });
        $checkout = $this->createCheckout();

        $checkout->setShippingMethod($quote, 'tablerate_bestway');

        $this->assertSame('tablerate_bestway', $shippingAddress->getShippingMethod());
        $this->assertSame('tablerate_bestway', $shipping->getMethod());
        $this->assertSame(['patch_payment_intent'], array_column($this->executed, 0));
        $this->assertSame('3800 EUR', $quote->getPayment()->getAdditionalInformation(PayPalExpress::KEY_INTENT_AMOUNT));
    }

    public function testSetUnknownShippingMethodFails(): void
    {
        $checkout = $this->createCheckout();
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true],
            [],
            $this->createShippingAddress(['flatrate_flatrate'])
        );

        $this->expectException(LocalizedException::class);
        $checkout->setShippingMethod($quote, 'freeshipping_freeshipping');
    }

    public function testPlaceUpdatesTheChangedAmountAndPlacesAGuestOrder(): void
    {
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate'], ['shipping_method' => 'flatrate_flatrate'] + self::COMPLETE_ADDRESS);
        $billingAddress = $this->createQuoteAddress(['email' => 'john@example.com'] + self::COMPLETE_ADDRESS);
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true],
            ['grand_total' => 35.00, 'customer_email' => 'john@example.com'],
            $shippingAddress,
            $billingAddress
        );
        $order = $this->createOrder(['increment_id' => '000000100', 'status' => 'pending_payment'], ['getId']);
        $order->method('getId')->willReturn(9);
        $this->quoteManagement = $this->createMock(QuoteManagement::class);
        $this->quoteManagement->expects($this->once())->method('submit')->with($quote)->willReturn($order);
        $this->checkoutSession = $this->createSession();
        $this->checkoutSession->expects($this->once())->method('setLastQuoteId')->with(7);
        $this->checkoutSession->expects($this->once())->method('setLastOrderId')->with(9);
        $this->checkoutSession->expects($this->once())->method('setLastRealOrderId')->with('000000100');
        $dispatched = [];
        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->eventManager->expects($this->exactly(2))->method('dispatch')->willReturnCallback(
            static function (string $name) use (&$dispatched) {
                $dispatched[] = $name;
            }
        );
        $checkout = $this->createCheckout();

        $this->assertSame($order, $checkout->place($quote));

        $this->assertSame(['patch_payment_intent'], array_column($this->executed, 0));
        $this->assertSame('3500 EUR', $quote->getPayment()->getAdditionalInformation(PayPalExpress::KEY_INTENT_AMOUNT));
        $this->assertTrue($quote->getCustomerIsGuest());
        $this->assertSame(GroupInterface::NOT_LOGGED_IN_ID, $quote->getCustomerGroupId());
        $this->assertSame('John', $quote->getCustomerFirstname());
        $this->assertTrue($billingAddress->getShouldIgnoreValidation());
        $this->assertTrue($shippingAddress->getShouldIgnoreValidation());
        $this->assertSame(['checkout_submit_before', 'checkout_submit_all_after'], $dispatched);
    }

    public function testPlaceWithUnchangedAmountDoesNotUpdateTheIntent(): void
    {
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true],
            ['customer_id' => 5],
            $this->createShippingAddress(['flatrate_flatrate'], ['shipping_method' => 'flatrate_flatrate'] + self::COMPLETE_ADDRESS),
            $this->createQuoteAddress(self::COMPLETE_ADDRESS)
        );
        $this->quoteManagement = $this->createStub(QuoteManagement::class);
        $this->quoteManagement->method('submit')->willReturn($this->createOrder());
        $checkout = $this->createCheckout();

        $checkout->place($quote);

        $this->assertSame([], $this->executed);
        $this->assertNull($quote->getCustomerIsGuest());
    }

    public function testPlaceNeedsACompleteAddress(): void
    {
        $this->telephoneRequired = true;
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true],
            ['customer_id' => 5],
            $this->createShippingAddress(['flatrate_flatrate'], ['shipping_method' => 'flatrate_flatrate'] + self::COMPLETE_ADDRESS),
            $this->createQuoteAddress(self::COMPLETE_ADDRESS)
        );
        $this->quoteManagement = $this->createMock(QuoteManagement::class);
        $this->quoteManagement->expects($this->never())->method('submit');
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Please complete your address.');
        $checkout->place($quote);
    }

    public function testAddressCompleteness(): void
    {
        $checkout = $this->createCheckout();
        $complete = fn (array $billing, array $shipping = self::COMPLETE_ADDRESS) => $checkout->isAddressComplete(
            $this->createExpressQuote(
                self::INTENT_STARTED,
                [],
                $this->createShippingAddress([], $shipping),
                $this->createQuoteAddress($billing)
            )
        );

        $this->assertTrue($complete(self::COMPLETE_ADDRESS));
        $this->assertFalse($complete(['city' => ''] + self::COMPLETE_ADDRESS));
        $this->assertFalse($complete(self::COMPLETE_ADDRESS, ['street' => ''] + self::COMPLETE_ADDRESS));
        $this->assertFalse($complete(['postcode' => ''] + self::COMPLETE_ADDRESS));
        // zip optional (Ireland), region required (USA)
        $this->assertTrue($complete(['postcode' => '', 'country_id' => 'IE'] + self::COMPLETE_ADDRESS));
        $this->assertFalse($complete(['country_id' => 'US'] + self::COMPLETE_ADDRESS));
        $this->assertTrue($complete(['country_id' => 'US', 'region' => 'California'] + self::COMPLETE_ADDRESS));

        $this->telephoneRequired = true;
        $this->assertFalse($complete(self::COMPLETE_ADDRESS));
        $this->assertTrue($complete(['telephone' => '0431 1'] + self::COMPLETE_ADDRESS, ['telephone' => '0431 2'] + self::COMPLETE_ADDRESS));
    }

    private function addressFormData(array $data = []): array
    {
        return array_merge([
            'firstname' => ' Jane ',
            'lastname' => 'Doe',
            'company' => '',
            'street' => ['Coral Avenue 3', ' ', 'Apartment 203'],
            'postcode' => '24103',
            'city' => 'Kiel',
            'country_id' => 'de',
            'region' => '',
            'telephone' => '0170 555',
        ], $data);
    }

    public function testSaveAddressesSameAsBilling(): void
    {
        $this->telephoneRequired = true;
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate'], ['shipping_method' => 'flatrate_flatrate']);
        $billingAddress = $this->createQuoteAddress();
        $quote = $this->createExpressQuote(self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true], [], $shippingAddress, $billingAddress);
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->quoteRepository->expects($this->once())->method('save')->with($quote);
        $checkout = $this->createCheckout();

        $checkout->saveAddresses($quote, $this->addressFormData(), null);

        foreach ([$billingAddress, $shippingAddress] as $address) {
            $this->assertSame('Jane', $address->getFirstname());
            $this->assertSame(['Coral Avenue 3', 'Apartment 203'], $address->getStreet());
            $this->assertSame('DE', $address->getCountryId());
            $this->assertSame('0170 555', $address->getTelephone());
            $this->assertNull($address->getCompany());
        }
        $this->assertSame(1, $shippingAddress->getSameAsBilling());
        // the only shipping rate stays chosen
        $this->assertSame('flatrate_flatrate', $shippingAddress->getShippingMethod());
        $this->assertTrue($checkout->isAddressComplete($quote));
    }

    public function testSaveAddressesWithOwnShippingAddress(): void
    {
        $shippingAddress = $this->createShippingAddress(['flatrate_flatrate']);
        $billingAddress = $this->createQuoteAddress();
        $quote = $this->createExpressQuote(self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true], [], $shippingAddress, $billingAddress);

        $this->createCheckout()->saveAddresses(
            $quote,
            $this->addressFormData(),
            $this->addressFormData(['firstname' => 'John', 'country_id' => 'US', 'region' => 'CA', 'company' => 'ACME'])
        );

        $this->assertSame('Jane', $billingAddress->getFirstname());
        $this->assertSame('John', $shippingAddress->getFirstname());
        $this->assertSame('ACME', $shippingAddress->getCompany());
        $this->assertSame(12, $shippingAddress->getData('region_id'));
        $this->assertSame(0, $shippingAddress->getSameAsBilling());
    }

    public function testSaveAddressesNeedsTheRequiredFields(): void
    {
        $this->telephoneRequired = true;
        $quote = $this->createExpressQuote(self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true]);
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->quoteRepository->expects($this->never())->method('save');
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $checkout->saveAddresses($quote, $this->addressFormData(), $this->addressFormData(['telephone' => ' ']));
    }

    public function testSaveAddressesNeedsTheApproval(): void
    {
        $this->expectException(LocalizedException::class);
        $this->createCheckout()->saveAddresses($this->createExpressQuote(self::INTENT_STARTED), $this->addressFormData(), null);
    }

    public function testPlaceNeedsAShippingMethod(): void
    {
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true],
            [],
            $this->createShippingAddress(['flatrate_flatrate'])
        );
        $this->quoteManagement = $this->createMock(QuoteManagement::class);
        $this->quoteManagement->expects($this->never())->method('submit');
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $checkout->place($quote);
    }

    public function testPlaceNeedsTheApproval(): void
    {
        $this->quoteManagement = $this->createMock(QuoteManagement::class);
        $this->quoteManagement->expects($this->never())->method('submit');
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $checkout->place($this->createExpressQuote(self::INTENT_STARTED));
    }

    public function testPlaceFailsIfTheIntentCanNotBeUpdated(): void
    {
        $this->commandResults['patch_payment_intent'] = new CommandException(__('error'));
        $quote = $this->createExpressQuote(
            self::INTENT_STARTED + [PayPalExpress::KEY_APPROVED => true],
            ['grand_total' => 35.00],
            $this->createShippingAddress(['flatrate_flatrate'], ['shipping_method' => 'flatrate_flatrate'] + self::COMPLETE_ADDRESS)
        );
        $this->quoteManagement = $this->createMock(QuoteManagement::class);
        $this->quoteManagement->expects($this->never())->method('submit');
        $checkout = $this->createCheckout();

        $this->expectException(LocalizedException::class);
        $checkout->place($quote);
    }
}
