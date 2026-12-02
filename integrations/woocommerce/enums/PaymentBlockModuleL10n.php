<?php
/**
 * File: PaymentBlockModuleL10n.php
 *
 * Enum PaymentBlockModuleL10n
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
 * Enum class for the Block Payment Module.
 */
final class PaymentBlockModuleL10n
{
    public const PAYMENT_FROM_BONUS_WALLET                = 'Payment from bonus wallet';
    public const PLEASE_SELECT_THE_WALLET                 = 'Please select the wallet';
    public const BALANCE                                  = 'Balance';
    public const MAXIMUM_AMOUNT_FOR_PAYMENT_FROM_A_WALLET = 'Maximum amount for payment from a wallet';
    public const ENTER_THE_AMOUNT                         = 'Enter the amount';
    public const THE_AMOUNT_MUST_BE_LESS_THAN_OR_EQUAL_TO = 'The amount must be less than or equal to';
    public const WALLET_BALANCE_EXCEEDED                  = 'Wallet balance exceeded';
    public const PAY                                      = 'Pay';
    public const NO_E_WALLETS_AVAILABLE                   = 'No E-Wallets available';
    public const THERE_IS_NOTHING_TO_PAY_WITH             = 'There is nothing to pay with';
    public const ERROR_LOADING_PAYMENT_INFO               = 'Error loading payment info';
    public const AMOUNT_MUST_BE_LESS_THAN                 = 'Amount must be less than';
    public const DISCOUNT                                 = 'Discount';
    public const ACCOUNT_ID_NOT_FOUND                     = 'Account ID not found';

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
    
} // class PaymentBlockModuleL10n.

# --- EOF