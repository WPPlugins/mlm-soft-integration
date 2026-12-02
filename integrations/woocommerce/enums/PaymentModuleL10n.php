<?php
/**
 * File: PaymentModuleL10n.php
 *
 * Enum PaymentModuleL10n
 *
 * @since 3.16.0
 */

namespace MLMSoft\integrations\woocommerce\enums;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ReflectionClass;

/**
 * Enum class for the Standard Payment Module.
 */
final class PaymentModuleL10n
{
    public const PAGE_NOT_FOUND                            = 'Page not found';
    public const BALANCE                                   = 'Balance';
    public const PAYMENT_FROM_BONUS_WALLET                 = 'Payment from bonus wallet';
    public const PLEASE_SELECT_THE_WALLET                  = 'Please select the wallet';
    public const MAXIMUM_AMOUNT_TO_BE_PAID_FROM_THE_WALLET = 'Maximum amount to be paid from the wallet';
    public const ENTER_THE_AMOUNT                          = 'Enter the amount';
    public const PAY                                       = 'Pay';
    public const FIELD_REQUIRED                            = 'Field required';
    public const THE_AMOUNT_MUST_BE_GREATER_THAN           = 'The amount must be greater than';
    public const THE_AMOUNT_MUST_BE_LESS_THAN              = 'The amount must be less than';
    public const WALLET_BALANCE_EXCEEDED                   = 'Wallet balance exceeded';
    public const NO_WALLETS_AVAILABLE_FOR_PAYMENT          = 'No wallets available for payment';
    public const REQUIRED                                  = 'required';
    public const OPTIONAL                                  = 'optional';

    /**
     *
     */
    static function getConstants(): array
    {
        $oClass = new ReflectionClass(__CLASS__);
        return $oClass->getConstants();
    }

    /**
     *
     */
    static function get($const): string
    {
        if ( ! defined('self::'.$const) ) {
            return '';
        }
        return constant('self::'.$const);
    }        
    
} // class PaymentModuleL10n.

# --- EOF