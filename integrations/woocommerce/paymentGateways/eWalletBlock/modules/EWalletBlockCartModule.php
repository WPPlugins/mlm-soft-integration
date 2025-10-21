<?php
/**
 * File: EWalletBlockCartModule.php
 *
 * Class EWalletBlockCartModule
 *
 * @since 3.12.0
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\traits\SingletonTrait;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\models\EWalletBlockCartHelper;

class EWalletBlockCartModule
{
    use SingletonTrait;

    public function __construct()
    {
        /**
         * @see woocommerce\includes\class-wc-shipping.php
         */
        add_filter('woocommerce_package_rates', [$this, 'shippingMethodsUpdated'], 10, 2);
    }

    /**
     * @return array
     */
    public function shippingMethodsUpdated($rates, $package)
    {
        /**
         * @since 3.13.0
         */
        if ( ! EWalletBlockCartHelper::has_block_in_checkout() ) {
            return $rates;
        }

        $hasCoupon = false;
        if ( WC()->cart && WC()->cart->get_applied_coupons() ) {
            foreach (WC()->cart->get_applied_coupons() as $couponCode) {
                if ( EWalletCoupon::isEWalletCoupon($couponCode) ) {
                    $hasCoupon = true;
                    break;
                }
            }                   
        }
        
        if ( ! $hasCoupon ) {
            return $rates;
        }

        $chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );
        $chosen_shipping_method = $chosen_shipping_methods[0];

        foreach( $rates as $key=>$rate ) {
            if ( $chosen_shipping_method == $key ) {
                continue;
            }
            unset( $rates[$key] );
        }

        return $rates;
    }

}

# --- EOF