<?php
/**
 * File: EWalletCartHelper.php
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use WC_Cart;
use WC_Coupon;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions; // @since 3.9.0
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules\EWalletCouponModule;
use MLMSoft\traits\SingletonTrait;
use MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\models\EWalletBlockCartHelper;
use MLMSoft\integrations\woocommerce\enums\CouponDiscountType;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon; // @since 3.26.0
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger; // @since 3.35.3
// use MLMSoft\integrations\woocommerce\models\user\MLMSoftWCUser; // @deprecated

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
     * @since 3.26.0 Added param $couponType
     * 
     * @param string $couponType If the value is empty, we check for the presence of a coupon of any type.
     * @return bool
     */
    public function isCouponAppliedToCart(CouponDiscountType | string $couponType = '')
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

                            /**
                             * @since 3.26.0
                             */
                            if ( empty($couponType) ) {
                                return true;
                            }

                            $coupon = new EWalletCoupon($couponCode);
                            if ( $coupon->get_discount_type() == $couponType ) {
                                return true;
                            }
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
                /**
                 * @since 3.26.0
                 */
                if ( empty($couponType) || $couponType == $coupon->get_discount_type() ) {
                    return true;
                }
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

            /**
             * @since 3.15.9
             * @since 3.26.0 @deprecated
             */
            /** @disregard */
            // if ( ! defined('MLMSOFT_PREVENT_CHECKING_APPLYING_COUPON') || ! MLMSOFT_PREVENT_CHECKING_APPLYING_COUPON ) {
                /**
                 * @since 3.15.8
                 * @since 3.26.0 @deprecated
                 */
                // if ( ! $this->isExpiredApplyingCouponFlag(CouponDiscountType::FIXED_CART) ) {
                //      return;
                // }

                /**
                 * @since 3.15.8
                 * @since 3.26.0 @deprecated
                 */
                // if ( $this->isCouponAppliedToCart() ) {
                //      return;
                // }
            // }
            
            /**
             * @since 3.15.8
             * @since 3.26.0 @deprecated
             */   
            // $this->setApplyingCouponFlag(CouponDiscountType::FIXED_CART);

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

            // if (1) {
            //     // @debug log 
            //     $start0 = microtime( true );
            // }
            try {
                $coupon->payFromWallet($operationTypeId);
            } catch (Exception $exception) {
                $coupon->delete(true);
                throw $exception;
            }

            /**
             * @since 3.17.1 Added 4th parameter string $group.
             * @since 3.33.0 @todo Add the ability to obtain the result of the `as_schedule_single_action` function to check the correct start of a task in the scheduler.
             * @since 3.46.0 The delay is taken from the `e_wallet_payment_timeout` option.
             */
            as_schedule_single_action(
                time() + EWalletCouponModule::getExpirationTime(),
                EWalletCouponModule::E_WALLET_COUPON_EXPIRED_ACTION,
                [$coupon->get_code()],
                EWalletCouponModule::E_WALLET_COUPON_SCHEDULER_GROUP
            );

            // if (1) {
            //     // @debug log 
            //     $start1 = microtime( true );
            // }

            $this->cart->apply_coupon($coupon->get_code());

            // if (1) {
            //     // @debug log 
            //     $end = microtime( true );
            //     error_log(print_r('FUNC '.__FUNCTION__.' -> Time interval $start1-$start0 LOG :: '.$start1-$start0, true));
            //     error_log(print_r('FUNC '.__FUNCTION__.' -> Time interval $end-$start1    LOG :: '.$end-$start1, true));
            //     error_log(print_r('FUNC '.__FUNCTION__.' -> Time interval $end-$start0    LOG :: '.$end-$start0, true));
            // }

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
        /**
         * The cart (or the checkout block) still carries the code of a coupon that no longer
         * exists — cancelled, expired or deleted while the session outlived it. There is nothing
         * to cancel and no bonus to return; the only thing to do is to drop the stale code, so
         * the customer's cart heals itself instead of showing a phantom "-0" line.
         *
         * Before 3.35.3 this path went on to write to the missing coupon, which inserted it
         * again as a broken coupon that could never be cancelled or removed.
         *
         * @see EWalletCoupon::$insertAllowed
         * @see MLM-4382
         * @since 3.35.3
         */
        if ( ! $coupon->get_id() ) {
            $logger = new MLMSoftCouponLogger();
            $logger->log([
                'action_id'   => MLMSoftCouponLogger::INCOMPLETE,
                'coupon_code' => $coupon->get_code(),
                // No coupon post, hence no account id meta to read.
                'account_id'  => '',
                'message'     => 'The coupon post no longer exists. The stale code has been dropped from the cart.',
            ]);
            unset($logger);

            if ( ! empty($this->cart) ) {
                $this->cart->remove_coupon($coupon->get_code());
            }

            return;
        }

        if (!empty($this->cart)) {
            $accountId = self::getCurrentAccountId();
            $coupon = EWalletCouponModule::prepareCoupon($coupon, $accountId, true);
            
            /**
             * @todo If the coupon was "resurrected" because it was saved in the WooCommerce session, you may need to clear the session of the invalid coupon.
             * @since 3.35.3 @WIP
             */
            // if ( (float) $coupon->get_amount() == 0.0 ) {}

            $operationTypeId = $this->couponModule->getCancelPaymentWalletOperationTypeId();
            try {
                /**
                 * @since 3.20.2
                 */
                $cancelled = $coupon->cancelPayment($operationTypeId);
                if ( $cancelled ) {
                    /**
                     * @since 3.32.2 The remove_coupon parameter has been fixed.
                     */
                    $this->cart->remove_coupon($coupon->get_code());
                }
            } catch (Exception $exception) {
                /**
                 * The coupon goes back only while the bonuses are still debited — the customer
                 * must keep the discount they paid for. A coupon with nothing to return has no
                 * such claim, and putting it back is exactly what made it unremovable.
                 *
                 * @see EWalletCoupon::hasNothingToReturn()
                 * @see MLM-4382
                 * @since 3.35.3
                 */
                if ( ! ( $coupon instanceof EWalletCoupon && $coupon->hasNothingToReturn() ) ) {
                    $this->cart->apply_coupon($coupon->get_code());
                }

                throw $exception;
            }

            /**
             * @since 3.20.2
             */
            if ( $cancelled ) {
                $coupon->delete();
            }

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
                    /**
                     * @since 3.20.2
                     */
                    $cancelled = $coupon->cancelPayment($operationTypeId);                     
                } catch (Exception $exception) {
                    throw $exception;
                }

                /**
                 * @since 3.20.2
                 */
                if ( $cancelled ) {
                    $coupon->delete();
                }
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

    /**
     * @since 3.15.8
     * @since 3.26.0 @deprecated
     */
    // public function setApplyingCouponFlag(string $discountType = ''): void
    // {
    //     if ( '' == $discountType ) {
    //         return;
    //     }

    //     update_user_meta(
    //         get_current_user_id(), 
    //         MLMSoftWCUser::APPLY_COUPON_META_PREFIX.$discountType,
    //         time() + EWalletCouponModule::APPLY_COUPON_EXPIRATION_TIME
    //     );
    // }

    /**
     * @since 3.15.8
     * @since 3.26.0 @deprecated
     */
    // public function isExpiredApplyingCouponFlag(string $discountType = ''): bool
    // {
    //     // if ( '' == $discountType ) {
    //     //     return true;
    //     // }

    //     $timestamp = (int) get_user_meta(
    //         get_current_user_id(), 
    //         MLMSoftWCUser::APPLY_COUPON_META_PREFIX.$discountType, 
    //         true
    //     );

    //     if ( $timestamp < time() ) {
    //         return true;
    //     }

    //     return false;
    // }
}

# --- EOF
