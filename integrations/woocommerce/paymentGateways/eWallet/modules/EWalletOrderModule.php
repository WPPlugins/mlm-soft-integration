<?php declare(strict_types=1); 
/**
 * File: EWalletOrderModule.php
 */
namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletOrder;
use WC_Order;
use MLMSoft\traits\SingletonTrait;

class EWalletOrderModule
{
    use SingletonTrait;

    public function __construct()
    {
        add_action('woocommerce_order_status_changed', [$this, 'statusChanged'], 10, 4);
        add_action('woocommerce_checkout_order_created', [$this, 'checkoutOrderCreated'], 10, 4);

        /**
         * @see MLM-3911
         * @since 3.46.0
         */
        add_filter('woocommerce_cancel_unpaid_order', [$this, 'keepUnpaidOrderWithPendingCoupon'], 10, 2);
    }

    /**
     * @param $orderId
     * @param $statusFrom
     * @param $statusTo
     * @param $order
     * @throws \Exception
     */
    public function statusChanged($orderId, $statusFrom, $statusTo, $order)
    {
        if ($statusTo == 'cancelled') {
            $eWalletOrder = new EWalletOrder($orderId);
            if ($eWalletOrder->isEWalletCouponApplied()) {
                $eWalletOrder->removeEWalletCoupon();
            }
        }
    }

    /**
     * @param WC_Order $order
     * @throws Exception
     */
    public function checkoutOrderCreated($order)
    {
        /**
         * @see NWP-183
         * @since 3.49.0
         */
        $this->releaseDetachedCoupons($order);

        $eWalletOrder = new EWalletOrder($order);
        $coupon = $eWalletOrder->getEWalletCoupon();

        /**
         * The coupon is looked up by the code stored in the order line items, and that code
         * outlives the coupon post. Attaching the order id to a coupon that is already gone used
         * to insert it again as a broken coupon.
         *
         * @see \MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon::$insertAllowed
         * @see MLM-4382
         * @since 3.35.3
         */
        if (!empty($coupon) && $coupon->get_id()) {
            $coupon->setOrderId($order->get_id());
            $coupon->save();
        }
    }

    /**
     * Returns the bonuses of e-wallet coupons the order has lost when the checkout resumed it.
     *
     * The order is created with coupon A, which gets `mlmsoft_v3_order_id`, and WooCommerce holds A
     * for the order. The card payment is not completed and the customer comes back to the checkout:
     * `WC_Cart::check_cart_coupons()` counts the hold as a use and removes A from the cart,
     * `EWalletCartModule::couponRemoved()` keeps the bonuses because the order is unpaid, and
     * `EWalletCartModule::mayBeReapplyOrphanedCoupon()` skips a coupon attached to an order. The
     * customer pays with bonuses again (coupon B), and `WC_Checkout::create_order()` resumes the same
     * pending order (`order_awaiting_payment`) with B in place of A. A still points at the order,
     * so once the order is completed `EWalletCoupon::cancelPayment()` refuses to return its bonuses,
     * both from the expiration task and from the admin panel.
     *
     * Here the order is still unpaid, so the cancellation goes through. Coupons that are still in
     * the order, or have been used, are left alone.
     *
     * @todo Classic checkout only: the checkout block does not fire `woocommerce_checkout_order_created`.
     *
     * @see NWP-183
     * @since 3.49.0
     *
     * @param WC_Order $order
     */
    private function releaseDetachedCoupons($order): void
    {
        if ( ! $order instanceof WC_Order || ! $order->get_id() ) {
            return;
        }

        global $wpdb;
        $pre = $wpdb->prefix;

        $codes = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT p.post_title FROM {$pre}postmeta AS pm
                    JOIN {$pre}posts AS p ON p.ID = pm.post_id
                    WHERE pm.meta_key = %s
                    AND pm.meta_value = %s
                    AND p.post_type = 'shop_coupon'
                    AND p.post_status = 'publish'
                    AND p.post_title LIKE %s
                ",
                EWalletCoupon::ORDER_ID_META_KEY,
                (string) $order->get_id(),
                $wpdb->esc_like(EWalletCoupon::WALLET_CODE_PREFIX).'%'
            )
        );

        if ( empty($codes) ) {
            return;
        }

        $orderCodes = array_map('wc_strtolower', $order->get_coupon_codes());
        $operationTypeId = EWalletCouponModule::getInstance()->getCancelPaymentWalletOperationTypeId();
        $logger = new MLMSoftCouponLogger();

        foreach ( $codes as $code ) {
            if ( in_array(wc_strtolower($code), $orderCodes, true) ) {
                continue;
            }

            $coupon = new EWalletCoupon($code);
            if ( ! $coupon->get_id() || $coupon->get_usage_count() > 0 || ! $coupon->isPaid() ) {
                continue;
            }

            /**
             * Checkout must not fail because of a coupon the order no longer carries: on an error
             * the coupon stays as it was and is left to the expiration task.
             */
            try {
                $cancelled = $coupon->cancelPayment($operationTypeId);
            } catch (Exception $exception) {
                $logger->log([
                    'action_id'   => MLMSoftCouponLogger::CANCEL,
                    'coupon_code' => $code,
                    'account_id'  => $coupon->getAccountId(),
                    'message'     => 'Order #'.$order->get_id().' resumed without the coupon. Payment cancellation failed: '.$exception->getMessage(),
                ]);
                continue;
            }

            if ( ! $cancelled ) {
                continue;
            }

            $logger->log([
                'action_id'   => MLMSoftCouponLogger::CANCELLED,
                'coupon_code' => $code,
                'account_id'  => $coupon->getAccountId(),
                'message'     => 'Order #'.$order->get_id().' resumed without the coupon. Payment cancelled.',
            ]);

            $coupon->delete();
        }
    }

    /**
     * Leaves an unpaid order paid partly with bonuses to the e-wallet coupon expiration task.
     *
     * WooCommerce cancels unpaid orders after "Hold stock (minutes)" (60 by default), so a longer
     * `e_wallet_payment_timeout` would never take effect: the order would be cancelled and the
     * bonuses returned earlier. While the expiration task of the order's coupon is still pending,
     * that task cancels the order on time. Without a pending task the order is left to WooCommerce,
     * so it is never kept forever.
     *
     * @see EWalletCouponModule::couponExpired()
     * @see wc_cancel_unpaid_orders()
     * @see MLM-3911
     * @since 3.46.0
     *
     * @param bool     $cancel
     * @param WC_Order $order
     * @return bool
     */
    public function keepUnpaidOrderWithPendingCoupon($cancel, $order)
    {
        if ( ! $cancel || ! $order instanceof WC_Order || ! function_exists('as_has_scheduled_action') ) {
            return $cancel;
        }

        $code = (new EWalletOrder($order))->getEWalletCouponCode();
        if ( empty($code) ) {
            return $cancel;
        }

        $taskPending = as_has_scheduled_action(
            EWalletCouponModule::E_WALLET_COUPON_EXPIRED_ACTION,
            [$code],
            EWalletCouponModule::E_WALLET_COUPON_SCHEDULER_GROUP
        );

        return $taskPending ? false : $cancel;
    }
}

# --- EOF
