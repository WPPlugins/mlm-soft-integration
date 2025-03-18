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
 * MLMSoftEWallet payment method integration.
 */
final class MLMSoftEWalletBlockGateway extends AbstractPaymentMethodType {
    
    /**
     * @var string
     */
    protected $version = '1.0.0';
    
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
	}
    
	/**
	 * Returns if this payment method should be active. If false, the scripts will not be enqueued.
	 *
	 * @return boolean
	 */
	public function is_active() {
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
        }

        $locale = get_locale();
        $i18n = [];
        // $i18n[$locale]['Payment from bonus wallet'] = __('Payment from bonus wallet', 'mlmsoft-integration'); // mlmsoft_v3_plugin
        // $i18n[$locale]['Please select the wallet']  = __('Please select the wallet', 'mlmsoft-integration');
        // $i18n[$locale]['Balance']  = __('Balance', 'mlmsoft-integration');

        $i18n[$locale]['Payment from bonus wallet'] = MLMSoftPlugin::translate('Payment from bonus wallet');
        $i18n[$locale]['Please select the wallet']  = MLMSoftPlugin::translate('Please select the wallet');
        $i18n[$locale]['Balance'] = MLMSoftPlugin::translate('Balance');
        $i18n[$locale]['Maximum amount for payment from a wallet'] = MLMSoftPlugin::translate('Maximum amount for payment from a wallet');
        $i18n[$locale]['Enter the amount'] = MLMSoftPlugin::translate('Enter the amount');
        $i18n[$locale]['The amount must be less than or equal to'] = MLMSoftPlugin::translate('The amount must be less than or equal to');
        $i18n[$locale]['Wallet balance exceeded'] = MLMSoftPlugin::translate('Wallet balance exceeded');
        $i18n[$locale]['Pay'] = MLMSoftPlugin::translate('Pay');
        $i18n[$locale]['No E-Wallets available'] = MLMSoftPlugin::translate('No E-Wallets available');
        $i18n[$locale]['There is nothing to pay with'] = MLMSoftPlugin::translate('There is nothing to pay with');
        $i18n[$locale]['Error loading payment info'] = MLMSoftPlugin::translate('Error loading payment info');
        $i18n[$locale]['Amount must be less than'] = MLMSoftPlugin::translate('Amount must be less than');
        $i18n[$locale]['Discount'] = MLMSoftPlugin::translate('Discount');
        $i18n[$locale]['Account ID not found'] = MLMSoftPlugin::translate('Account ID not found');

        // $i18n['en_US'] = [
        //     'Payment from bonus wallet' => 'Payment from bonus wallet', // @added PREV: Payment from bonus account
        //     'Please select the wallet' => 'Please select the wallet', // @added PREV: Select wallet
        //     'Balance' => 'Balance', // @added
        //     'Maximum amount for payment from a wallet' => 'Maximum amount for payment from a wallet', // @added
        //     'Enter the amount' => 'Enter the amount', // @added
        //     'The amount must be less than or equal to' => 'The amount must be less than or equal to', // @added
        //     'Wallet balance exceeded' => 'Wallet balance exceeded',  // @added
        //     'Pay' => 'Pay',  // @added
        //     'No E-Wallets available' => 'No E-Wallets available', // @added
        //     'There is nothing to pay with' => 'There is nothing to pay with', // @added
        //     'Error loading payment info' => 'Error loading payment info', // @added
        //     'Amount must be less than' => 'Amount must be less than',    // @added
        //     'Discount' => 'E-Wallet',    // @added
        //     'Account ID not found' => 'Account ID not found', // @added
        // ];   

        // $i18n['ru_RU'] = [
        //     'Payment from bonus wallet' => 'Платёж с бонусного кошелька', // added
        //     'Please select the wallet' => 'Пожалуйста, выберите кошелёк',
        //     'Error loading payment info' => 'Ошибка загрузки платёжной информации',
        //     'Maximum amount for payment from a wallet' => 'Максимальная сумма оплаты с кошелька',
        //     'Balance' => 'Баланс',

        //     'Enter the amount' => 'Введите сумму',
        //     'Pay' => 'Оплатить',
        //     'No E-Wallets available' => 'Нет кошельков доступных для оплаты',
        //     'Wallet balance exceeded' => 'Баланс кошелька превышен',
        //     'Amount must be less than' => 'Сумма должна быть меньше',
        //     'The amount must be less than or equal to' => 'Сумма должна быть меньше или равна',
        //     'There is nothing to pay with' => 'На балансе кошелька нет средств',
        //     'Discount' => 'E-Wallet',
        //     'Account ID not found' => 'Аккаунт пользователя не найден',
        // ];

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

        $locale = get_locale();

        if ( ! isset($i18n[$locale]) ) {
            $locale = 'en_US';
        }

        $data = array(
            'version'     => $this->version,
            'appStoreKey' => 'mlmsoft/store/ewallet',
            'namespace'   => 'mlmsoft/cart/update',  // @todo
            'settingKey'  => $this->name.'_data',
            'scope'       => $scope,
            'i18n'        => $i18n[$locale],
            'locale'      => $locale,
            'userLoggedIn' => $userLoggedIn,
            'paymentInfo'  => $paymentInfo,
            'payWithBonuses'   => $payWithBonuses,
            'decimalSeparator' => '.',
            'extraDecimalSeparator' => ',',
            'paymentGatewayId'      => MLMSoftEWalletGateway::GATEWAY_ID,
            '$s' => ['_k' => SignHelper::createSignKey(__FUNCTION__)],
        );

        $version = $this->version;
        $src = plugin_dir_url(MLMSOFT_V3_PLUGIN_FILE).'integrations/woocommerce/assets/eWalletBlock/mlmsoft-ewallet-block.min.js';
        if ( defined('MLMSOFT_EXTERNAL_EWALLET_BLOCK_SCRIPT') ) {
            $src = home_url(MLMSOFT_EXTERNAL_EWALLET_BLOCK_SCRIPT.'mlmsoft-ewallet-block.min.js');
            $version .= time();
        }

        // 
        $integrationID = 'mlmsoft-ewallet-block-gateway';

        wp_register_script(
            $integrationID,
            $src,
            [
                'wc-blocks-registry',
                'wc-settings',
                'wp-element',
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
}

# --- EOF