<?php
/**
 * File: MLMSoftEWalletBlockGateway.php
 *
 * Class MLMSoftEWalletBlockGateway
 *
 * @since 3.9.0
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\EWalletApi;
use MLMSoft\lib\helpers\SignHelper;
use MLMSoft\core\MLMSoftPlugin;

/**
 * @since 3.12.0
 */
use MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\modules\EWalletBlockCartModule;
use MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\models\EWalletBlockCartHelper;

/**
 * @since 3.16.0
 */
use MLMSoft\integrations\woocommerce\enums\PaymentBlockModuleL10n;

/**
 * MLMSoftEWallet payment method integration.
 */
final class MLMSoftEWalletBlockGateway extends AbstractPaymentMethodType
{
    /**
     * Version of the build (cache busting of mlmsoft-ewallet-block.min.js / .min.css).
     *
     * @since 3.52.0 Version 2: new build from frontend/ewallet-blocks.
     *
     * @var string
     */
    protected $version = '2';
    
	/**
	 * Payment method name/id/slug (matches id in MLMSoftEWalletGateway).
	 *
	 * @var string
	 */
	protected $name = MLMSoftEWalletGateway::GATEWAY_ID;

	/**
	 * Initializes the payment method type.
	 */
	public function initialize() 
    {
		$this->settings = get_option( 'woocommerce_'.$this->name.'_settings', [] );
        
        /**
         * @see cartUpdate in PaymentButton.tsx
         * @see woocommerce\src\StoreApi\functions.php
         * @todo
         */
        woocommerce_store_api_register_update_callback(
            [
                'namespace' => 'mlmsoft/cart/update',
                'callback'  => function($data) {
                    $ac = [];
                    if ( $data['action'] === 'add' ) {
                        // error_log( print_r(   ' add_discount    LOG :: ', true ) );
                    } elseif ( $data['action'] === 'remove' ) {
                        // error_log( print_r(   'remove_discount    LOG :: ', true ) );
                    }
                }
            ]
        );

        $this->initGateway();
	}
    
	/**
	 * Returns if this payment method should be active. If false, the scripts will not be enqueued.
	 *
	 * @return boolean
	 */
	public function is_active()
    {
		return filter_var( $this->get_setting( 'enabled', false ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Returns an array of scripts/handles to be registered for this payment method.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles()
    {
        static $integrationID = null;
        if ( ! is_null($integrationID) ) {
            return [$integrationID];
        }

        $scope = 'front';
        if ( is_admin() ) {
            $scope = 'admin';
            /**
             * @since 3.16.0
             */
            return [];
        }

        $locale = get_locale();
        $l10n = [];
        $l10n[$locale][PaymentBlockModuleL10n::PAYMENT_FROM_BONUS_WALLET]    = MLMSoftPlugin::translate(PaymentBlockModuleL10n::PAYMENT_FROM_BONUS_WALLET);
        $l10n[$locale][PaymentBlockModuleL10n::PLEASE_SELECT_THE_WALLET]     = MLMSoftPlugin::translate(PaymentBlockModuleL10n::PLEASE_SELECT_THE_WALLET);
        $l10n[$locale][PaymentBlockModuleL10n::BALANCE]                      = MLMSoftPlugin::translate(PaymentBlockModuleL10n::BALANCE);
        $l10n[$locale][PaymentBlockModuleL10n::ENTER_THE_AMOUNT]             = MLMSoftPlugin::translate(PaymentBlockModuleL10n::ENTER_THE_AMOUNT);
        $l10n[$locale][PaymentBlockModuleL10n::WALLET_BALANCE_EXCEEDED]      = MLMSoftPlugin::translate(PaymentBlockModuleL10n::WALLET_BALANCE_EXCEEDED);
        $l10n[$locale][PaymentBlockModuleL10n::PAY]                          = MLMSoftPlugin::translate(PaymentBlockModuleL10n::PAY);
        $l10n[$locale][PaymentBlockModuleL10n::NO_E_WALLETS_AVAILABLE]       = MLMSoftPlugin::translate(PaymentBlockModuleL10n::NO_E_WALLETS_AVAILABLE);
        $l10n[$locale][PaymentBlockModuleL10n::THERE_IS_NOTHING_TO_PAY_WITH] = MLMSoftPlugin::translate(PaymentBlockModuleL10n::THERE_IS_NOTHING_TO_PAY_WITH);
        $l10n[$locale][PaymentBlockModuleL10n::ERROR_LOADING_PAYMENT_INFO]   = MLMSoftPlugin::translate(PaymentBlockModuleL10n::ERROR_LOADING_PAYMENT_INFO);
        $l10n[$locale][PaymentBlockModuleL10n::AMOUNT_MUST_BE_LESS_THAN]     = MLMSoftPlugin::translate(PaymentBlockModuleL10n::AMOUNT_MUST_BE_LESS_THAN);
        $l10n[$locale][PaymentBlockModuleL10n::DISCOUNT]                     = MLMSoftPlugin::translate(PaymentBlockModuleL10n::DISCOUNT);
        $l10n[$locale][PaymentBlockModuleL10n::ACCOUNT_ID_NOT_FOUND]         = MLMSoftPlugin::translate(PaymentBlockModuleL10n::ACCOUNT_ID_NOT_FOUND);
        $l10n[$locale][PaymentBlockModuleL10n::THE_AMOUNT_MUST_BE_LESS_THAN_OR_EQUAL_TO] = MLMSoftPlugin::translate(PaymentBlockModuleL10n::THE_AMOUNT_MUST_BE_LESS_THAN_OR_EQUAL_TO);
        $l10n[$locale][PaymentBlockModuleL10n::MAXIMUM_AMOUNT_FOR_PAYMENT_FROM_A_WALLET] = MLMSoftPlugin::translate(PaymentBlockModuleL10n::MAXIMUM_AMOUNT_FOR_PAYMENT_FROM_A_WALLET);

        $userLoggedIn = is_user_logged_in();

        /**
         * To get hander values @see mlm-soft-integration\integrations\woocommerce\paymentGateways\eWallet\EWalletApi.php
         */
        $paymentInfoUrl = add_query_arg(
            [
                'action' => EWalletApi::API_ENDPOINT,
                'handler' => 'get-payment-info'
            ],
            admin_url('admin-ajax.php')
        );

        $payWithBonusesUrl = add_query_arg(
            [
                'action' => EWalletApi::API_ENDPOINT,
                'handler' => 'pay-with-bonuses'
            ],
            admin_url('admin-ajax.php')
        );

        //
        $paymentInfo = [
            'body'  => '{}',
            'action' => EWalletApi::API_ENDPOINT,
            'handler' => 'get-payment-info',
            'url' => $paymentInfoUrl,
        ];

        $payWithBonuses = [
            'body'  => '{}',
            'action' => EWalletApi::API_ENDPOINT,
            'handler' => 'pay-with-bonuses',
            'url' => $payWithBonusesUrl,
        ];

        if ( ! isset($l10n[$locale]) ) {
            $locale = 'en_US';
        }

        /**
         * @since 3.9.9
         */
        $blockEditor = true;

        /**
         * Filters the localization payment module strings.
         *
         * @since 3.9.9
         *
         * @param array  $l10n        Localization array.
         * @param string $locale      Current locale.
         * @param bool   $blockEditor True if the string localization is intended for the block editor, false otherwise.
         */
        $l10n[$locale] = apply_filters('mlmsoft_integration_payment_module_l10n', $l10n[$locale], $locale, $blockEditor);

        $data = array(
            'version'               => $this->version,
            'appStoreKey'           => 'mlmsoft/store/ewallet',
            'namespace'             => 'mlmsoft/cart/update',  // @todo
            'settingKey'            => $this->name.'_data',
            'scope'                 => $scope,
            'i18n'                  => $l10n[$locale],
            'locale'                => $locale,
            'userLoggedIn'          => $userLoggedIn,
            'paymentInfo'           => $paymentInfo,
            'payWithBonuses'        => $payWithBonuses,
            'decimalSeparator'      => '.',
            'extraDecimalSeparator' => ',',
            'paymentGatewayId'      => MLMSoftEWalletGateway::GATEWAY_ID,
            /**
             * @since 3.52.1 The sign key only for a logged-in user: the E-Wallet API is not open to guests
             *               (wp_ajax_), and WooCommerce calls this method on every front page from
             *               `wp_print_scripts` (verify_payment_methods_dependencies), where a guest key would start
             *               a PHP session after the headers are sent.
             * @since 3.52.2 Also the WordPress nonce `_n` (frontend/ewallet-blocks sends it as `_ajax_nonce`).
             */
            '$s' => SignHelper::getFrontendParams($userLoggedIn)
        );

        $version = $this->version;
        $src = plugin_dir_url(MLMSOFT_V3_PLUGIN_FILE).'integrations/woocommerce/assets/eWalletBlock/mlmsoft-ewallet-block.min.js';
        if ( defined('MLMSOFT_EXTERNAL_EWALLET_BLOCK_SCRIPT') ) {
            /** @disregard */
            $src = home_url(MLMSOFT_EXTERNAL_EWALLET_BLOCK_SCRIPT.'mlmsoft-ewallet-block.min.js');
            $version .= time();
        }

        // 
        $integrationID = 'mlmsoft-ewallet-block-gateway';

        /**
         * Every global the build uses (frontend/ewallet-blocks): React comes from WordPress, the bundle has none.
         *
         * @since 3.52.0 Added react, react-jsx-runtime, wc-blocks-checkout, wp-data, wp-hooks
         *               (the former build used them without declaring).
         */
        wp_register_script(
            $integrationID,
            $src,
            [
                'react',
                'react-jsx-runtime',
                'wc-blocks-registry',
                'wc-blocks-checkout',
                'wc-settings',
                'wp-data',
                'wp-element',
                'wp-hooks',
                'wp-html-entities',
                'wp-i18n',
            ],
            $version,
            true
        );

        wp_localize_script(
            $integrationID,
            'MLMSoftEWalletBlock',
            $data
        );
        wp_set_script_translations($integrationID);
        
        //
        $src = plugin_dir_url(MLMSOFT_V3_PLUGIN_FILE).'integrations/woocommerce/assets/eWalletBlock/mlmsoft-ewallet-block.min.css';
        if ( defined('MLMSOFT_EXTERNAL_EWALLET_BLOCK_SCRIPT') ) {
            /** @disregard */
            $src = home_url(MLMSOFT_EXTERNAL_EWALLET_BLOCK_SCRIPT.'mlmsoft-ewallet-block.min.css');
        }
        
        //
        wp_register_style(
            'mlmsoft-ewallet-block',
            $src,
            [],
            $version,
            'all'
        );
        wp_enqueue_style('mlmsoft-ewallet-block');
        
        return [$integrationID];
	}
    
	/**
	 * Returns an array of key=>value pairs of data made available to the payment methods script.
	 */
	public function get_payment_method_data(): array
    {
		return [
			'name'        => $this->name,
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'supports'    => $this->get_supported_features(),
		];
	}

    /**
     * @since 3.12.0
     */
    public function initGateway()
    {
        if ( ! EWalletBlockCartHelper::has_block_in_checkout() ) {
            return;
        }
        
        EWalletBlockCartModule::getInstance();
    }
}

# --- EOF