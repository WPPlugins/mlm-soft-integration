<?php

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use WC_Coupon;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\models\order\MLMSoftWCOrder;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules\EWalletCouponModule;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger;

class EWalletOrder extends MLMSoftWCOrder
{
    /**
     * @return bool
     */
    public function isEWalletCouponApplied()
    {
        return !empty($this->getEWalletCouponCode());
    }

    /**
     * @param EWalletCoupon $coupon
     * @throws Exception
     */
    public function applyEWalletCoupon($coupon)
    {
        $accountId = $this->getCurrentAccountId();
        $coupon = EWalletCouponModule::prepareCoupon($coupon, $accountId);
        
        /**
         * @since 3.7.1 Fixed getting $operationTypeId.
         * $operationTypeId = $this->couponModule->getPayWalletOperationTypeId();
         */
        $operationTypeId = EWalletCouponModule::getInstance()->getPayWalletOperationTypeId();
        
        try {
            $coupon->payFromWallet($operationTypeId);
        } catch (Exception $exception) {
            $coupon->delete(true);
            throw $exception;
        }
        $this->apply_coupon($coupon->get_code());
    }

    /**
     * @param EWalletCoupon $coupon
     * @throws Exception
     */
    public function removeEWalletCoupon()
    {
        $coupon = $this->getEWalletCoupon();

        /**
         * The order still lists the coupon code, but the coupon post is gone — there is nothing
         * to cancel and no bonus to return. Going on would have written to the missing coupon
         * and inserted it again as a broken one.
         *
         * @see EWalletCoupon::$insertAllowed
         * @see MLM-4382
         * @since 3.35.3
         */
        if ( empty($coupon) || ! $coupon->get_id() ) {
            $logger = new MLMSoftCouponLogger();
            $logger->log([
                'action_id'   => MLMSoftCouponLogger::INCOMPLETE,
                'coupon_code' => (string) $this->getEWalletCouponCode(),
                'account_id'  => (string) $this->getOwnedAccountId(),
                'message'     => 'Order #'.$this->get_id().': the coupon post no longer exists. Nothing to cancel.',
            ]);
            unset($logger);

            return;
        }

        $accountId = $this->getCurrentAccountId();
        $coupon = EWalletCouponModule::prepareCoupon($coupon, $accountId, true);

        $operationTypeId = EWalletCouponModule::getInstance()->getCancelPaymentWalletOperationTypeId();

        try {
            /**
             * @since 3.20.2
             */
            $cancelled = $coupon->cancelPayment($operationTypeId);
        } catch (Exception $exception) {
            /**
             * Put the coupon back only while the bonuses are still debited.
             *
             * @see EWalletCoupon::hasNothingToReturn()
             * @see MLM-4382
             * @since 3.35.3
             */
            if ( ! $coupon->hasNothingToReturn() ) {
                $this->apply_coupon($coupon->get_code());
            }

            throw $exception;
        }

        /**
         * @since 3.20.2
         */
        if ( $cancelled ) {

            /**
             * @since 3.24.0
             */
            $logger = new MLMSoftCouponLogger();
            $logger->log([
                'action_id'   => 'coupon_remove',
                'coupon_code' => $coupon->get_code(),
                'account_id'  => $accountId,
                'message'     => 'Remove coupon. CancelPaymentWalletOperationTypeId: '.$operationTypeId,
            ]);
            unset($logger);

            $this->remove_coupon($coupon->get_code());
            $coupon->delete();
        }
    }

    public function getEWalletCoupon()
    {
        $code = $this->getEWalletCouponCode();
        if (empty($code)) {
            return null;
        }
        return new EWalletCoupon($code);
    }

    public function getEWalletCouponCode()
    {
        $coupons = $this->get_coupons();
        /** @var WC_Coupon $coupon */
        foreach ($coupons as $coupon) {
            if (EWalletCoupon::isEWalletCoupon($coupon->get_code())) {
                return $coupon->get_code();
            }
        }
        return null;
    }

    public function getCurrentAccountId()
    {
        $accountId = $this->getOwnedAccountId();
        if (!$accountId) {
            throw new Exception(MLMSoftPlugin::translate('Account ID not found'));
        }
        return $accountId;
    }
}

# --- EOF
