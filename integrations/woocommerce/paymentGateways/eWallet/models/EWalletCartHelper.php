<?php

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models;

use Exception;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions; // @since 3.9.0
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules\EWalletCouponModule;
use MLMSoft\traits\SingletonTrait;
use WC_Cart;
use WC_Coupon;

/**
 * @since 3.12.0
 */
use MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\models\EWalletBlockCartHelper;

class EWalletCartHelper
{
    use SingletonTrait;

    /** @var WC_Cart */
    private $cart;

    /** @var EWalletCouponModule */
    private $couponModule;

    public function __construct()
    {
        $this->cart = WC()->cart;
        $this->couponModule = EWalletCouponModule::getInstance();
    }

    /**
     * @return bool
     */
    public function isCouponAppliedToCart()
    {
        if (empty($this->cart)) {
            /**
             * Cart prop is empty on checkout page when using block editor.
             * @since 3.12.0
             */
            if ( EWalletBlockCartHelper::has_block_in_checkout() ) {
                if ( WC()->cart && WC()->cart->get_applied_coupons() ) {
                    foreach (WC()->cart->get_applied_coupons() as $couponCode) {
                        if ( EWalletCoupon::isEWalletCoupon($couponCode) ) {
                            return true;
                        }
                    }                   

                }
            }

            return false;
        }

        $coupons = $this->cart->get_coupons();
        /** @var WC_Coupon $coupon */
        foreach ($coupons as $coupon) {
            if (EWalletCoupon::isEWalletCoupon($coupon->get_code())) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return EWalletCoupon|null
     */
    public function getCartCoupon()
    {
        if (empty($this->cart)) {
            return null;
        }
        $coupons = $this->cart->get_coupons();
        /** @var WC_Coupon $coupon */
        foreach ($coupons as $coupon) {
            $code = $coupon->get_code();
            if (EWalletCoupon::isEWalletCoupon($code)) {
                return new EWalletCoupon($code);
            }
        }
        return null;
    }

    /**
     * @param EWalletCoupon $coupon
     * @throws Exception
     */
    public function applyEWalletCoupon($coupon)
    {
        if (!empty($this->cart)) {
            $accountId = self::getCurrentAccountId();
            $coupon = EWalletCouponModule::prepareCoupon($coupon, $accountId);
            $operationTypeId = $this->couponModule->getPayWalletOperationTypeId();

            /**
             * @since 3.15.6
             */
            $preserveShippingMethod = WCIntegrationOptions::getInstance()->wooCheckoutPreserveShippingMethod;
            if ( $preserveShippingMethod ) {
                
                /**
                 * Save the selected shipping method before applying the coupon
                 * @since 3.15.3
                 */
                $previousShippingMethods = array();
                try {
                    $previousShippingMethods = \WC()->session->get('chosen_shipping_methods', array());
                } catch (Exception $e) {
                    // If a session error occurs, simply don't attempt to restore shipping.
                }
            }

            try {
                $coupon->payFromWallet($operationTypeId);
            } catch (Exception $exception) {
                $coupon->delete(true);
                throw $exception;
            }
            as_schedule_single_action(time() + EWalletCouponModule::E_WALLET_EXPIRATION_TIME, EWalletCouponModule::E_WALLET_COUPON_EXPIRED_ACTION, [$coupon->get_code()]);
            $this->cart->apply_coupon($coupon->get_code());

            /**
             * @since 3.15.6
             */
            if ( $preserveShippingMethod ) {
                
                /**
                 * Attempt to restore the selected shipping method if it is still available after recalculating the cart and list of rates.
                 * @since 3.15.3
                 */
                if (!empty($previousShippingMethods) && is_array($previousShippingMethods)) {
                    try {
                        $packages    = \WC()->shipping()->get_packages();
                        $currentChosen = \WC()->session->get('chosen_shipping_methods', array());

                        if (!empty($packages) && is_array($packages)) {
                            foreach ($previousShippingMethods as $index => $rateId) {
                                if (
                                    isset($packages[$index])
                                    && isset($packages[$index]['rates'])
                                    && is_array($packages[$index]['rates'])
                                    && isset($packages[$index]['rates'][$rateId])
                                ) {
                                    // The old tariff is still available - restore it
                                    $currentChosen[$index] = $rateId;
                                }
                            }

                            \WC()->session->set('chosen_shipping_methods', $currentChosen);
                        }
                    } catch (Exception $e) {
                        // If something went wrong while restoring shipping, ignore it.
                        // Leave WooCommerce's default behavior.
                    }
                }
            }
        }
    }

    /**
     * @param EWalletCoupon $coupon
     * @throws Exception
     */
    public function removeEWalletCoupon($coupon)
    {
        if (!empty($this->cart)) {
            $accountId = self::getCurrentAccountId();
            $coupon = EWalletCouponModule::prepareCoupon($coupon, $accountId, true);

            $operationTypeId = $this->couponModule->getCancelPaymentWalletOperationTypeId();

            try {
                $coupon->cancelPayment($operationTypeId);
                $this->cart->remove_coupon($coupon);
            } catch (Exception $exception) {
                $this->cart->apply_coupon($coupon->get_code());
                throw $exception;
            }

            $coupon->delete();
        } else {
            
            if ( WCIntegrationOptions::getInstance()->wooCheckoutBlockSupportEnabled ) {
                
                /**
                 * Cart prop is empty on checkout page when using block editor.
                 * @since 3.9.0
                 */
                $accountId = self::getCurrentAccountId();
                $coupon = EWalletCouponModule::prepareCoupon($coupon, $accountId, true);     
                $operationTypeId = $this->couponModule->getCancelPaymentWalletOperationTypeId(); 
                try {
                    $coupon->cancelPayment($operationTypeId);  
                } catch (Exception $exception) {
                    throw $exception;
                }
                $coupon->delete();
            }
        }
    }

    /**
     * @return int|string
     * @throws Exception
     */
    public static function getCurrentAccountId()
    {
        $mlmSoftUser = MLMSoftLocalUser::loadFromCurrent();
        $accountId = $mlmSoftUser->getAccountId();
        if (!$accountId) {
            throw new Exception(MLMSoftPlugin::translate('Account ID not found'));
        }
        return $accountId;
    }
}
