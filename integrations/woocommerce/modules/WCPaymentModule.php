<?php

namespace MLMSoft\integrations\woocommerce\modules;

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway;

class WCPaymentModule
{
    /**
     * 
     */
    public function __construct()
    {
        $this->initGateways();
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
            'pageNotFound'             => MLMSoftPlugin::translate('Page not found'),
            'walletBalance'            => MLMSoftPlugin::translate('Balance'),
            'paymentFromBonusWallet'   => MLMSoftPlugin::translate('Payment from bonus wallet'), // 
            'selectWallet'             => MLMSoftPlugin::translate('Please select the wallet'),             // Выберите кошелек
            'maxAmountToPayFromWallet' => MLMSoftPlugin::translate('Maximum amount to be paid from the wallet'), // Максимальная сумма для оплаты с кошелька
            'enterAmount'              => MLMSoftPlugin::translate('Enter the amount'),                     // Введите сумму
            'payButton'                => MLMSoftPlugin::translate('Pay'),                                  // Оплатить
            'fieldRequired'            => MLMSoftPlugin::translate('Field required'),                       // Поле является обязательным
            'amountMustBeGreaterThan'  => MLMSoftPlugin::translate('The amount must be greater than'),      // Сумма должна быть больше
            'amountMustBeLessThan'     => MLMSoftPlugin::translate('The amount must be less than'),         // Сумма должна быть меньше
            'walletBalanceExceeded'    => MLMSoftPlugin::translate('Wallet balance exceeded'),              // Баланс кошелька превышен
            'noWalletsAvailable'       => MLMSoftPlugin::translate('No wallets available for payment'),     // Нет кошельков доступных для оплаты
            'required'                 => MLMSoftPlugin::translate('required'),                             // обязательно
            'optional'                 => MLMSoftPlugin::translate('optional'),                             // необязательно         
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
     * 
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
    }
}