<?php

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules;

use Exception;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\traits\SingletonTrait;
use WC_Coupon;
use Automattic\WooCommerce\Enums\OrderStatus;

class EWalletCouponModule
{
    use SingletonTrait;

    public const E_WALLET_COUPON_EXPIRED_ACTION = MLMSoftPlugin::PLUGIN_PREFIX . 'e_wallet_coupon_expired';
    public const E_WALLET_EXPIRATION_TIME = 7200; // 2 Hours

    public const ORDER_TOTAL_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'order_total';
    public const EXTERNAl_CURRENCY_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'external_currency';

    public function __construct()
    {
        add_action('woocommerce_decrease_coupon_usage_count', [$this, 'decreaseCouponUsageCount']);
        add_action(self::E_WALLET_COUPON_EXPIRED_ACTION, [$this, 'couponExpired'], 10, 1);
        
        /**
         * @since 3.9.5
         */
        add_action('wp_loaded', [$this, 'checkActions'], 5);
        
        /**
         * @see wp-includes\pluggable.php
         * 
         * @since 3.9.6
         */
        add_action('check_ajax_referer', [$this, 'checkAjaxActions'], 10, 2);        
    }

    /**
     * Prevent coupon being removed using ajax action.
     *
     * @see issue #3163.
     *
     * @since 3.9.6
     */
    public function checkAjaxActions($action, $result)
    {
        if ( $action !== 'remove-coupon' ) {
            return;
        }
        
        $couponCode = isset($_POST['coupon']) ? sanitize_text_field($_POST['coupon']) : '';
        
        if ( '' == $couponCode ) {
            return;
        }
        
        if ( ! EWalletCoupon::isEWalletCoupon( $couponCode ) ) {
           return;
        }
        
        $coupon = new EWalletCoupon($couponCode);
        
        if ( $coupon->get_usage_count() >= $coupon->get_usage_limit() ) {
            wp_die( -1, 403 );
        }
    }

    /**
     * @since 3.9.5
     */
    public function checkActions()
    {
        /**
         * Prevent coupon being removed from URL.
         *
         * @see `update_cart_action` function in woocommerce\includes\class-wc-form-handler.php
         */
        if ( isset( $_GET['remove_coupon'] ) ) {
            $couponCode = sanitize_text_field($_GET['remove_coupon']);
            if ( EWalletCoupon::isEWalletCoupon($couponCode) ) {
                $redirect = wc_get_page_permalink('myaccount');
                wp_redirect($redirect);
                exit();
            }
        }
    }

    /**
     * @param EWalletCoupon $coupon
     */
    public static function prepareCoupon($coupon, $accountId, $setPaid = false)
    {
        if (!$coupon->getAccountId()) {
            // The coupon was created before these changes
            $coupon->setAccountId($accountId);
            if ($setPaid) {
                $coupon->setPaid();
            }
            $coupon->save();
        }
        return $coupon;
    }

    /**
     * @param string $code
     * @throws Exception
     */
    public function couponExpired($code)
    {
        if (EWalletCoupon::isEWalletCoupon($code)) {
            $coupon = new EWalletCoupon($code);

            /**
             * The rule to cancel an unpaid order with an expired coupon has been changed.
             * @since 3.15.6
             */
            if ( $coupon->get_usage_count(null) == 0 && $coupon->isPaid() ) {
                /**
                 * Cancel an order containing an expired coupon.
                 * 
                 * @since 3.11.0
                 */
                $this->cancelOrder($code);
                return;
            }

            /**
             * @since 3.15.7
             */
            if ( $coupon->get_usage_count(null) > 0 ) {
                return;
            }

            $operationTypeId = $this->getCancelPaymentWalletOperationTypeId();
            $coupon->cancelPayment($operationTypeId);
            $coupon->delete();
        }
    }

    /**
     * Cancel an order containing an expired coupon.
     * Than coupon will be removed in `EWalletOrderModule` class.
     * 
     * @todo Maybe to use the option to switch the possibility of cancel or not of the order.
     * 
     * @since 3.11.0
     */
    public function cancelOrder($code): bool
    {
        global $wpdb;
        $pre = $wpdb->prefix;
        $order_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT order_id FROM {$pre}woocommerce_order_items WHERE order_item_type = 'coupon' AND order_item_name = %s",
                $code
            )
        );

        $orders = [];
        if (!empty($order_ids)) {
            foreach ($order_ids as $order_id) {
                $orders[] = wc_get_order($order_id);
            }
        }
        
        if ( empty($orders) ) {
            return false;
        }

        if ( $orders[0]->get_status() == OrderStatus::PENDING ) {
            /**
             * At the time the scheduler executes the code, the order may have the status "pending", thus the order is considered expired.
             */
            $orders[0]->update_status(OrderStatus::CANCELLED);
            return true;
        }

        return false;
    }

    /**
     * @param WC_Coupon $coupon
     */
    public function decreaseCouponUsageCount($coupon)
    {
        if (EWalletCoupon::isEWalletCoupon($coupon->get_code())) {
            $coupon = new EWalletCoupon($coupon->get_code());
            if ($coupon->getAccountId()) {
                $operationTypeId = $this->getCancelPaymentWalletOperationTypeId();
                $coupon->cancelPayment($operationTypeId);
                $coupon->delete();
            }
        }
    }

    /**
     * @return float
     */
    public function getMaxAmount()
    {
        $orderTotal = $this->getOrderTotal();
        $maxPercent = WCIntegrationOptions::getInstance()->maxPercentToPayBonuses;
        $maxPercent /= 100;
        return round($orderTotal * $maxPercent, 2);
    }

    /**
     * @return string
     */
    public function getExternalCurrency()
    {
        $currency = get_woocommerce_currency();
        return apply_filters(self::EXTERNAl_CURRENCY_FILTER, $currency);
    }

    /**
     * @return string
     * @throws Exception
     */
    public function getPayWalletOperationTypeId()
    {
        $walletOperationTypeId = WCIntegrationOptions::getInstance()->walletOperationIdToPayWithBonuses;
        if (!$walletOperationTypeId) {
            throw new Exception(MLMSoftPlugin::translate('Wallet operation type ID is not defined'));
        }
        return $walletOperationTypeId;
    }

    /**
     * @return string
     * @throws Exception
     */
    public function getCancelPaymentWalletOperationTypeId()
    {
        $walletOperationTypeId = WCIntegrationOptions::getInstance()->walletOperationIdToCancelPayWithBonuses;
        if (!$walletOperationTypeId) {
            throw new Exception(MLMSoftPlugin::translate('Wallet operation type ID is not defined'));
        }
        return $walletOperationTypeId;
    }

    /**
     * @return float|int
     */
    public function getOrderTotal()
    {
        $total = 0;
        $order_id = absint(get_query_var('order-pay'));

        if (0 < $order_id) {
            $order = wc_get_order($order_id);
            if ($order) {
                $total = (float)$order->get_total();
            }
        } elseif (0 < WC()->cart->total) {
            $total = (float)WC()->cart->total;
        }

        return apply_filters(self::ORDER_TOTAL_FILTER, $total);
    }
}
