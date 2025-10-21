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
            try {
                $coupon->payFromWallet($operationTypeId);
            } catch (Exception $exception) {
                $coupon->delete(true);
                throw $exception;
            }
            as_schedule_single_action(time() + EWalletCouponModule::E_WALLET_EXPIRATION_TIME, EWalletCouponModule::E_WALLET_COUPON_EXPIRED_ACTION, [$coupon->get_code()]);
            $this->cart->apply_coupon($coupon->get_code());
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