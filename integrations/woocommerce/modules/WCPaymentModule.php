<?php
/**
 * File: WCPaymentModule.php
 *
 * Class WCPaymentModule
 *
 * @since 3.9.0
 */

namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway;
use MLMSoft\integrations\woocommerce\enums\PaymentModuleL10n;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\coupons\EWalletCouponMonitor;

class WCPaymentModule
{
    /**
     * 
     */
    public function __construct()
    {
        $this->initGateways();

        /**
         * @see woocommerce\includes\class-wc-payment-gateways.php
         */
        add_filter('woocommerce_payment_gateways', [$this, 'registerPaymentGateways']);
        
        /**
         * @since 3.9.3
         */
        add_action('wp_print_footer_scripts', [$this, 'moduleLocalization'] );
    }

    /**
     * @since 3.9.3
     */
    public function moduleLocalization()
    {
        if (!is_cart() && !is_checkout() && !isset($_GET['pay_for_order'])) {
            /**
             * @see mlm-soft-integration\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway.php
             */
            return;
        }        
        
        $l10n = [
            'pageNotFound'             => MLMSoftPlugin::translate(PaymentModuleL10n::PAGE_NOT_FOUND),
            'walletBalance'            => MLMSoftPlugin::translate(PaymentModuleL10n::BALANCE),
            'paymentFromBonusWallet'   => MLMSoftPlugin::translate(PaymentModuleL10n::PAYMENT_FROM_BONUS_WALLET),
            'selectWallet'             => MLMSoftPlugin::translate(PaymentModuleL10n::PLEASE_SELECT_THE_WALLET),
            'maxAmountToPayFromWallet' => MLMSoftPlugin::translate(PaymentModuleL10n::MAXIMUM_AMOUNT_TO_BE_PAID_FROM_THE_WALLET),
            'enterAmount'              => MLMSoftPlugin::translate(PaymentModuleL10n::ENTER_THE_AMOUNT),
            'payButton'                => MLMSoftPlugin::translate(PaymentModuleL10n::PAY),
            'fieldRequired'            => MLMSoftPlugin::translate(PaymentModuleL10n::FIELD_REQUIRED),
            'amountMustBeGreaterThan'  => MLMSoftPlugin::translate(PaymentModuleL10n::THE_AMOUNT_MUST_BE_GREATER_THAN),
            'amountMustBeLessThan'     => MLMSoftPlugin::translate(PaymentModuleL10n::THE_AMOUNT_MUST_BE_LESS_THAN),
            'walletBalanceExceeded'    => MLMSoftPlugin::translate(PaymentModuleL10n::WALLET_BALANCE_EXCEEDED),
            'noWalletsAvailable'       => MLMSoftPlugin::translate(PaymentModuleL10n::NO_WALLETS_AVAILABLE_FOR_PAYMENT),
            'required'                 => MLMSoftPlugin::translate(PaymentModuleL10n::REQUIRED),
            'optional'                 => MLMSoftPlugin::translate(PaymentModuleL10n::OPTIONAL)
        ];

        /**
         * @since 3.9.9
         */
        $blockEditor = false;

        /**
         * Filters the localization payment module strings.
         *
         * @since 3.9.3
         * @since 3.9.9 Added $blockEditor param.
         *
         * @param array  $l10n        Localization array.
         * @param string $locale      Current locale.
         * @param bool   $blockEditor True if the string localization is intended for the block editor, false otherwise.
         */
        $l10n = apply_filters('mlmsoft_integration_payment_module_l10n', $l10n, get_locale(), $blockEditor);
        
        $content  = '<script type="text/javascript" id="'.MLMSoftPlugin::PLUGIN_PREFIX.'payment_module_l10n">'."\n";
        $content .= '/* <![CDATA[ */'."\n";
        $content .= 'var MLMSIPaymentModuleL10n = '.json_encode($l10n).';'."\n";
        $content .= '/* ]]> */'."\n";
        $content .= '</script>'."\n";
        echo $content;
    }

    /**
     * @param array $methods
     */
    public function registerPaymentGateways($methods)
    {
        /**
         * @since 3.5.7
         */
        if ( is_admin() ) {
            $methods[] = MLMSoftEWalletGateway::class;
        } else {
            /**
             * Checking coupon activity.
             *
             * @scope front.
             */
            if ( wc_coupons_enabled() ) {
                $methods[] = MLMSoftEWalletGateway::class;
            }
        }
        
        return $methods;
    }

    /**
     * 
     */
    private function initGateways()
    {
        MLMSoftEWalletGateway::initGateway();
        /** 
         * @since 3.33.0
         */
        EWalletCouponMonitor::getInstance();
    }
}

# --- EOF
