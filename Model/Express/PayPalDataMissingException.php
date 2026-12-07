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

use Magento\Framework\Exception\LocalizedException;

/**
 * The customer approved PayPal Express in the popup of the PayPal JavaScript SDK, but the payment intent contains
 * no PayPal data (addresses, email). The customer is not sent to PayPal again, PayPal Express has to be started anew.
 */
class PayPalDataMissingException extends LocalizedException
{
}
