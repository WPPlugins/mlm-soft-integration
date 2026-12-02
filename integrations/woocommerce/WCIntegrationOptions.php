<?php
declare(strict_types=1);
/**
 * File: WCIntegrationOptions.php
 */
namespace MLMSoft\integrations\woocommerce;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\base\WPOptionsBase;
use MLMSoft\core\MLMSoftPlugin;

/**
 * @since 3.6.6  Added properties: `useCheckoutCss`, `checkoutCss`.
 * @since 3.9.0  Added properties: `wooCheckoutBlockSupportEnabled`.
 * @since 3.15.5 Added properties: `wooCheckoutPreserveShippingMethod`.
 * @since 3.15.0 Added properties: `billingPhoneFieldStatus`, `externalBillingPhoneFieldStatus`.
 * @since 3.16.0 Added @property string $paymentModuleTranslations [payment_module_translations]
 * @since 3.21.0 Added @property boolean $backtraceCancelPayEnabled [backtrace_cancel_pay_enabled]
 * @since 3.21.0 Added @property boolean $backtraceEmailEnabled [backtrace_email_enabled]
 * @since 3.21.0 Added @property array $backtraceEmailList [backtrace_email_list]
 * @since 3.30.0 Added @property boolean $registerFieldsSupportEnabled [register_fields_support_enabled]
 * @since 3.30.0 Added @property array $registerFields [register_fields]
 * @since 3.44.0 Added @property boolean $wooCheckoutPreventRepeatedSubmissionOfPaidCart [woo_checkout_prevent_repeated_submission_of_paid_cart]
 * @since 3.46.0 Added @property integer $eWalletPaymentTimeout [e_wallet_payment_timeout]
 * @since 3.49.4 Type of $paymentModuleTranslations [payment_module_translations] changed to array.
 */

/**
 * @property boolean $enabled [enabled]
 * @property string $sendVolumesOrderStatus (wc-completed) [send_volumes_order_status]
 * @property string $registrationSponsorField [registration_sponsor_field]
 * @property string $registrationSponsorFieldStatus [registration_sponsor_field_status]
 * @property string $registrationSponsorFieldAttribute [registration_sponsor_field_attribute]
 * @property boolean $useCheckoutCss (false) [use_checkout_css]
 * @property string $checkoutCss [checkout_css]
 * @property boolean $wooCheckoutBlockSupportEnabled (false) [woo_checkout_block_support_enabled]
 * @property boolean $wooCheckoutPreserveShippingMethod (false) [woo_checkout_preserve_shipping_method]
 * @property boolean $wooCheckoutPreventRepeatedSubmissionOfPaidCart (false) [woo_checkout_prevent_repeated_submission_of_paid_cart]
 * @property string $billingPhoneFieldStatus [billing_phone_field_status]
 * @property string $externalBillingPhoneFieldStatus [external_billing_phone_field_status]
 * @property array $volumeProductFields [volume_product_fields]
 * @property boolean $useDocuments (false) [use_documents]
 * @property string $createOrderDocument [create_order_doc]
 * @property string $updateOrderDocument [update_order_doc]
 * @property string $volumeChangeDocument (VolumeChange) [volume_change_doc]
 * @property integer $walletOperationIdToPayWithBonuses [wallet_operation_id_to_pay_bonuses]
 * @property integer $walletOperationIdToCancelPayWithBonuses [wallet_operation_id_to_cancel_pay_bonuses]
 * @property float $maxPercentToPayBonuses (100) [max_percent_to_pay_bonuses]
 * @property integer $eWalletPaymentTimeout (120) [e_wallet_payment_timeout]
 * @property array $currencyWalletMatch [currency_wallet_match]
 * @property array $paymentModuleTranslations [payment_module_translations]
 * @property boolean $backtraceCancelPayEnabled (false) [backtrace_cancel_pay_enabled]
 * @property boolean $backtraceEmailEnabled (false) [backtrace_email_enabled]
 * @property array $backtraceEmailList [backtrace_email_list]
 * @property boolean $registerFieldsSupportEnabled (false) [register_fields_support_enabled]
 * @property array $registerFields [register_fields]
 */
class WCIntegrationOptions extends WPOptionsBase
{
    public const OPTIONS_PREFIX = MLMSoftPlugin::PLUGIN_PREFIX . 'wc_integration_';

    protected function getOptionPrefix()
    {
        return self::OPTIONS_PREFIX;
    }
}

# --- EOF
