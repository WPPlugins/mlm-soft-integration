<?php
/**
 * File: WCPaymentBlockModule.php
 *
 * Class WCPaymentBlockModule
 *
 * @since 3.9.0
 */
 
namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\MLMSoftEWalletBlockGateway;

class WCPaymentBlockModule
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        if ( ! WCIntegrationOptions::getInstance()->wooCheckoutBlockSupportEnabled ) {
            return;
        }
        
        /**
         * @obsolete
         *
         * Hook the custom function to the 'woocommerce_blocks_loaded' action.
         * 
         * @see woocommerce\src\Blocks\Domain\Bootstrap.php
         */
        // add_action( 'woocommerce_blocks_loaded', [$this, 'registerPaymentGateways'] );

        /**
         * @since 3.15.6
         */
        $this->registerPaymentGateways();
        
        /**
         * @see woocommerce\includes\class-wc-cart.php
         */
        // add_action('woocommerce_removed_coupon', [$this, 'couponRemoved']);
    }

    /**
     *
     */
    public function registerPaymentGateways()
    {
        /**
         * Hook the registration function to the 'woocommerce_blocks_payment_method_type_registration' action.
         * 
         * @see woocommerce\src\Blocks\Integrations\IntegrationRegistry.php
         */
        add_action(
            'woocommerce_blocks_payment_method_type_registration', [$this, 'paymentMethodRegistration']
        );
    }

    /**
     *
     */
    public function paymentMethodRegistration($payment_method_registry)
    {
        $payment_method_registry->register(
            new MLMSoftEWalletBlockGateway
        );        
    }
}

# --- EOF