<?php declare(strict_types=1); 
/**
 * File: EWalletCouponModule.php
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use WC_Cart;
use WC_Coupon;
use WC_Discounts;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\EWalletApi;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\integrations\woocommerce\models\order\MLMSoftWCOrder;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\traits\SingletonTrait;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger;

class EWalletCouponModule
{
    use SingletonTrait;

    public const E_WALLET_COUPON_EXPIRED_ACTION = MLMSoftPlugin::PLUGIN_PREFIX . 'e_wallet_coupon_expired';
    public const E_WALLET_EXPIRATION_TIME = 7200; // 2 Hours

    /**
     * Limits of the `e_wallet_payment_timeout` option, in minutes.
     *
     * @see EWalletCouponModule::getExpirationTime()
     * @since 3.46.0
     */
    public const E_WALLET_PAYMENT_TIMEOUT_MIN = 5;
    public const E_WALLET_PAYMENT_TIMEOUT_MAX = 10080; // 7 days

    /**
     * @since 3.17.1
     */
    public const E_WALLET_COUPON_SCHEDULER_GROUP = 'msi_coupon';

    public const ORDER_TOTAL_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'order_total';
    public const EXTERNAl_CURRENCY_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'external_currency';

    /**
     * Rounding tolerance when comparing a coupon amount against the calculated maximum.
     *
     * @since 3.32.0
     */
    private const AMOUNT_TOLERANCE = 0.01;

    public function __construct()
    {
        add_action('woocommerce_decrease_coupon_usage_count', [$this, 'decreaseCouponUsageCount']);
        add_action(self::E_WALLET_COUPON_EXPIRED_ACTION, [$this, 'couponExpired'], 10, 1);

        /**
         * Keep an e-wallet coupon usable only by the account its bonuses were debited from,
         * and only for as much of the order as the maximum payable percentage allows.
         *
         * @see MLM-4262
         * @since 3.32.0
         */
        add_filter('woocommerce_coupon_is_valid', [$this, 'validateCouponOwner'], 10, 3);
        add_action('woocommerce_checkout_process', [$this, 'validateCouponAmount']);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'validateCouponAmountForStoreApi']);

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
     * 
     * @param string    $action The Ajax nonce action.
     * @param false|int $result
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
     * Reject an e-wallet coupon presented by anyone other than the account that paid for it.
     *
     * An e-wallet coupon is a payment receipt, not a promo code: the bonuses behind it are
     * already debited from one specific NRM account. WooCommerce, however, treats it as an
     * ordinary `fixed_cart` coupon, and its code is displayed in the cart, so it could be
     * copied and pasted into the standard promo code field of any other customer's checkout.
     * Besides paying for somebody else's order, that also bypassed the maximum payable
     * percentage: the amount is validated once, against the cart the coupon was created for.
     *
     * @see MLM-4262
     * @since 3.32.0
     *
     * @param bool $valid
     * @param WC_Coupon $coupon
     * @param WC_Discounts $discounts
     * @return bool
     * @throws Exception Caught by `WC_Discounts::is_coupon_valid()` and shown as a cart error.
     */
    public function validateCouponOwner($valid, $coupon, $discounts = null)
    {
        if ( ! $valid || ! EWalletCoupon::isEWalletCoupon($coupon->get_code()) ) {
            return $valid;
        }

        /**
         * Enforce in the cart/checkout context only. Recalculating an existing order (order
         * edit screen, REST, WP-CLI) validates coupons against a WC_Order while running as
         * whoever is logged in, so the same check there would strip e-wallet coupons from
         * orders that are already placed and paid for.
         */
        if ( ! $discounts instanceof WC_Discounts
            || ! method_exists($discounts, 'get_object')
            || ! $discounts->get_object() instanceof WC_Cart
        ) {
            return $valid;
        }

        $eWalletCoupon = new EWalletCoupon($coupon->get_code());
        $couponAccountId = $eWalletCoupon->getAccountId();

        /**
         * Coupons created before the account id was stored carry none: `prepareCoupon()`
         * back-fills it from the current user, so there is nothing to compare against yet.
         */
        if ( ! $couponAccountId ) {
            return $valid;
        }

        $currentAccountId = $this->getCurrentAccountId();

        if ( (string) $couponAccountId === (string) $currentAccountId ) {
            return $valid;
        }

        $logger = new MLMSoftCouponLogger();
        $logger->log([
            'action_id'   => MLMSoftCouponLogger::REJECTED,
            'coupon_code' => $coupon->get_code(),
            'account_id'  => $couponAccountId,
            'message'     => 'Coupon rejected: presented by account ' . ( $currentAccountId ?: 'unknown' ) . '.',
        ]);

        throw new Exception(
            MLMSoftPlugin::translate('This payment from an e-wallet belongs to another account')
        );
    }

    /**
     * Re-check the coupon amount against the maximum payable percentage before the order is
     * created.
     *
     * The percentage is otherwise validated only once, in `EWalletApi::endpointPayWithBonuses()`,
     * against the cart total at the moment the coupon is created. The amount is then frozen, so
     * anything that lowers the payable total afterwards — switching to a cheaper or free
     * shipping method, or applying the coupon to a different, smaller cart — pushes the bonus
     * share above the configured limit, up to a fully bonus-paid order.
     *
     * Runs where the shipping method, fees and taxes are final and no payment has been taken
     * yet: `woocommerce_checkout_process` on the classic checkout, and
     * `woocommerce_store_api_checkout_update_order_from_request` on the checkout block, which
     * fires after the draft order is built and before the payment is processed. Deliberately
     * not hooked to the cart page: shipping may not be picked there yet, and a total without
     * it would look like the limit was exceeded.
     *
     * When the limit is exceeded the payment is cancelled — the bonuses go back to the wallet —
     * and checkout is stopped, so the customer can pay with bonuses again for the amount
     * actually allowed.
     *
     * @see MLM-4262
     * @since 3.32.0
     */
    public function validateCouponAmount()
    {
        $error = $this->getCouponAmountError();

        if ( $error ) {
            wc_add_notice($error, 'error');
        }
    }

    /**
     * The checkout block counterpart of `validateCouponAmount()`: the Store API turns a
     * `RouteException` into an error response for the shopper, whereas notices added at this
     * point would go unnoticed and the order would be paid for.
     *
     * @see MLM-4262
     * @since 3.32.0
     *
     * @throws RouteException
     */
    public function validateCouponAmountForStoreApi()
    {
        $error = $this->getCouponAmountError();

        if ( $error ) {
            throw new RouteException(MLMSoftPlugin::PLUGIN_PREFIX . 'coupon_amount_exceeded', $error, 400);
        }
    }

    /**
     * Cancels the payment when the amount paid from the wallet no longer fits the maximum
     * payable percentage.
     *
     * @since 3.32.0
     *
     * @return string|null The message to show the customer, or null when nothing is wrong.
     */
    private function getCouponAmountError()
    {
        $cart = WC()->cart;

        if ( empty($cart) ) {
            return null;
        }

        /** @var EWalletCoupon[] $coupons */
        $coupons = [];
        foreach ( $cart->get_coupons() as $cartCoupon ) {
            if ( EWalletCoupon::isEWalletCoupon($cartCoupon->get_code()) ) {
                $coupons[] = new EWalletCoupon($cartCoupon->get_code());
            }
        }

        if ( empty($coupons) ) {
            return null;
        }

        $paidAmount = 0.0;

        /**
         * The percentage applies to what the customer would owe without paying from the wallet,
         * which is what the cart total was when the coupon was created — so the e-wallet
         * discounts are added back to the current total.
         */
        $orderTotal = (float) $cart->get_total('edit');

        foreach ( $coupons as $coupon ) {
            $discount = (float) $cart->get_coupon_discount_amount($coupon->get_code(), false);
            $orderTotal += $discount;

            /**
             * Coupons created before the paid amount was stored carry none — what the cart
             * actually takes off is the money the customer is not paying either way.
             */
            $payAmount = (float) $coupon->getPayAmount();
            $paidAmount += $payAmount > 0 ? $payAmount : $discount;
        }

        if ( $paidAmount <= 0 ) {
            return null;
        }

        $orderTotal = round($orderTotal, 2);
        $maxAmount = null;

        foreach ( $coupons as $coupon ) {
            /**
             * Third-party restrictions are deliberately not applied here: a filter callback
             * typically derives its own limit from the current cart total, which at this point
             * is already reduced by the very coupons being checked. They stay enforced where
             * the total is still intact — when the coupon is created.
             */
            $walletMaxAmount = $this->getWalletMaxAmount($coupon->getWalletId(), $orderTotal, false);
            $maxAmount = is_null($maxAmount) ? $walletMaxAmount : min($maxAmount, $walletMaxAmount);
        }

        if ( $paidAmount <= $maxAmount + self::AMOUNT_TOLERANCE ) {
            return null;
        }

        $logger = new MLMSoftCouponLogger();
        $cancelled = true;

        foreach ( $coupons as $coupon ) {
            $logger->log([
                'action_id'   => MLMSoftCouponLogger::REJECTED,
                'coupon_code' => $coupon->get_code(),
                'account_id'  => $coupon->getAccountId(),
                'message'     => 'Payment with bonuses ' . $paidAmount . ' exceeds the maximum '
                    . $maxAmount . ' allowed for the order being placed (total ' . $orderTotal
                    . '). Cancelling the payment.',
            ]);

            $cancelled = $this->cancelPaymentAndRemoveCoupon($coupon) && $cancelled;
        }

        $message = $cancelled
            ? 'Payment with bonuses ({{amount}}) exceeds the maximum for this order ({{maxAmount}}). The bonuses have been returned to your wallet, please pay with bonuses again.'
            : 'Payment with bonuses ({{amount}}) exceeds the maximum for this order ({{maxAmount}}). The payment could not be cancelled automatically, please contact support.';

        return MLMSoftPlugin::translate($message, ['amount' => $paidAmount, 'maxAmount' => $maxAmount]);
    }

    /**
     * Return the bonuses to the wallet and drop the coupon from the cart.
     *
     * @since 3.32.0
     *
     * @param EWalletCoupon $coupon
     * @return bool Whether the payment was actually cancelled.
     */
    private function cancelPaymentAndRemoveCoupon($coupon): bool
    {
        try {
            if ( ! $coupon->cancelPayment($this->getCancelPaymentWalletOperationTypeId()) ) {
                return false;
            }

            /**
             * `WC_Cart::remove_coupon()` takes a code, and re-entering this module through
             * `woocommerce_removed_coupon` is harmless: `cancelPayment()` is a no-op once the
             * bonuses have been returned.
             */
            WC()->cart->remove_coupon($coupon->get_code());
            $coupon->delete();
        } catch (Exception $exception) {
            $logger = new MLMSoftCouponLogger();
            $logger->log([
                'action_id'   => MLMSoftCouponLogger::CANCEL,
                'coupon_code' => $coupon->get_code(),
                'account_id'  => $coupon->getAccountId(),
                'message'     => 'Failed to cancel the payment: ' . $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @since 3.32.0
     *
     * @return string|int|null The NRM account id of the current user, if any.
     */
    private function getCurrentAccountId()
    {
        if ( ! is_user_logged_in() ) {
            return null;
        }

        try {
            return MLMSoftLocalUser::loadFromCurrent()->getAccountId();
        } catch (Exception $exception) {
            return null;
        }
    }

    /**
     * @param EWalletCoupon $coupon
     * @param mixed         $accountId
     * @param boolean       $setPaid
     */
    public static function prepareCoupon($coupon, $accountId, $setPaid = false)
    {
        /**
         * The code no longer resolves to a coupon post — it was cancelled, expired or deleted
         * while its code stayed behind in a cart, a session or an order. Writing to it used to
         * insert a fresh, structurally broken coupon (no wallet id, no pay amount, zero amount)
         * carrying a `bonuses_reserved` flag that no cancellation could ever clear.
         *
         * @see EWalletCoupon::$insertAllowed
         * @see MLM-4382
         * @since 3.35.3
         */
        if ( ! $coupon->get_id() ) {
            return $coupon;
        }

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
             * @since 3.24.0
             */
            $logger = new MLMSoftCouponLogger();
            $logger->log([
                'action_id'   => MLMSoftCouponLogger::EXPIRED,
                'coupon_code' => $code,
                'account_id'  => $coupon->getAccountId(),
                'message'     => 'Coupon expired. Trying to cancel payment.',
            ]);

            /**
             * @since 3.19.2
             */
            $usageCount = $coupon->get_usage_count(null);

            /**
             * The rule to cancel an unpaid order with an expired coupon has been changed.
             * @since 3.15.6
             */
            if ( $usageCount == 0 && $coupon->isPaid() ) {

                /**
                 * Cancel an order containing an expired coupon.
                 * 
                 * @since 3.11.0
                 * @since 3.15.10 Check the result of the `cancelOrder` function before proceeding.
                 */
                if ( $this->cancelOrder($code) ) {

                    /**
                     * @since 3.24.0
                     */
                    $logger->log([
                        'action_id'   => MLMSoftCouponLogger::EXPIRED,
                        'coupon_code' => $code,
                        'account_id'  => $coupon->getAccountId(),
                        'message'     => 'Coupon expired. Unpaid order cancelled.',
                    ]);

                    return;
                } 
            }

            /**
             * @since 3.15.7
             */
            if ( $usageCount > 0 ) {
                return;
            }

            $operationTypeId = $this->getCancelPaymentWalletOperationTypeId();

            /**
             * @since 3.20.2
             */            
            if ( $coupon->cancelPayment($operationTypeId) ) {

                /**
                 * @since 3.24.0
                 */
                $logger->log([
                    'action_id'   => MLMSoftCouponLogger::EXPIRED,
                    'coupon_code' => $code,
                    'account_id'  => $coupon->getAccountId(),
                    'message'     => 'Coupon expired. Payment cancelled.',
                ]);

                $coupon->delete();

            } else {

                /**
                 * @since 3.24.0
                 */
                $logger->log([
                    'action_id'   => MLMSoftCouponLogger::EXPIRED,
                    'coupon_code' => $code,
                    'account_id'  => $coupon->getAccountId(),
                    'message'     => 'Coupon expired. The payment was not cancelled for some reason.',
                ]);                
            }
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
    public function cancelOrder(string $code): bool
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

        /**
         * @since 3.17.1
         */
        $statusesToCancel = [
            OrderStatus::PENDING,
            // OrderStatus::ON_HOLD
        ];

        $status = $orders[0]->get_status();
        if ( in_array($status, $statusesToCancel ) ) {
            /**
             * At the time the scheduler executes the code, the order may have the status "pending" thus the order is considered expired.
             */
            $orders[0]->update_status(OrderStatus::CANCELLED);

            /**
             * Comment: display notification in "Order Notes".
             * @since 3.17.1
             */
            $note = 'The order (with status %1s) was cancelled along with the coupon %2s';
            $orders[0]->add_order_note(
                MLMSoftWCOrder::ORDER_NOTE_PREFIX . ' ' . sprintf(MLMSoftPlugin::translate($note), $status, $code)
            );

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

                /**
                 * @since 3.20.2
                 */
                if ( $coupon->cancelPayment($operationTypeId) ) {
                    $coupon->delete();
                }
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
     * The maximum that may be paid from a given wallet: the global percentage limit, narrowed
     * by the per-wallet percentage configured for the current currency, narrowed by whatever
     * `EWalletApi::GATEWAY_E_WALLETS_FILTER` subscribers allow for the current cart.
     *
     * That filter used to shape the wallet list shown to the customer only, while the amount
     * accepted by the API was validated against the plain option values — so per-product and
     * per-category wallet restrictions built on top of it could be bypassed by calling the
     * endpoint directly. It is now part of the server-side limit.
     *
     * @see MLM-4262
     * @since 3.32.0
     *
     * @param string|int $walletId
     * @param float|null $orderTotal Defaults to the current cart / order being paid.
     * @param bool $applyRestrictions Whether to consult GATEWAY_E_WALLETS_FILTER subscribers.
     * @return float Zero when paying from this wallet is not allowed at all.
     */
    public function getWalletMaxAmount($walletId, $orderTotal = null, bool $applyRestrictions = true): float
    {
        $orderTotal = is_null($orderTotal) ? (float) $this->getOrderTotal() : (float) $orderTotal;

        $maxPercent = (float) WCIntegrationOptions::getInstance()->maxPercentToPayBonuses;
        $maxAmount = round($orderTotal * ($maxPercent / 100), 2);

        $walletMaxAmount = $this->getWalletPercentLimit($walletId, $orderTotal);
        if ( ! is_null($walletMaxAmount) ) {
            $maxAmount = min($maxAmount, $walletMaxAmount);
        }

        if ( ! $applyRestrictions ) {
            return (float) $maxAmount;
        }

        $wallets = apply_filters(
            EWalletApi::GATEWAY_E_WALLETS_FILTER,
            [['id' => $walletId, 'maxAmount' => $maxAmount]]
        );

        foreach ( (array) $wallets as $wallet ) {
            if ( ! isset($wallet['id']) || $wallet['id'] != $walletId ) {
                continue;
            }

            if ( isset($wallet['maxAmount']) ) {
                $maxAmount = min($maxAmount, (float) $wallet['maxAmount']);
            }

            return (float) $maxAmount;
        }

        /**
         * The wallet was dropped from the list, i.e. it may not be used for this cart at all.
         */
        return 0.0;
    }

    /**
     * The per-wallet percentage limit configured for the current currency, if any.
     *
     * @since 3.32.0
     *
     * @param string|int $walletId
     * @param float $orderTotal
     * @return float|null Null when no limit is configured for this wallet and currency.
     */
    private function getWalletPercentLimit($walletId, float $orderTotal)
    {
        $currencyWalletMatches = WCIntegrationOptions::getInstance()->currencyWalletMatch;

        if ( empty($currencyWalletMatches) ) {
            return null;
        }

        $currency = get_woocommerce_currency();

        foreach ( $currencyWalletMatches as $match ) {
            if ( $match['currency'] != $currency || $walletId != $match['walletId'] ) {
                continue;
            }

            if ( empty($match['maxPercent']) ) {
                continue;
            }

            $maxPercent = (float) $match['maxPercent'];
            if ( $maxPercent <= 0 ) {
                continue;
            }

            return round($orderTotal * ($maxPercent / 100), 2);
        }

        return null;
    }

    /**
     * Time given to pay for an order after the bonuses have been debited, in seconds.
     * When it runs out, an unpaid order is cancelled and the bonuses are returned to the wallet.
     *
     * Read from the `e_wallet_payment_timeout` option (minutes). An empty or invalid value
     * falls back to `E_WALLET_EXPIRATION_TIME`, so nothing changes until the option is saved.
     *
     * @see MLM-3911
     * @since 3.46.0
     */
    public static function getExpirationTime(): int
    {
        $minutes = (int) WCIntegrationOptions::getInstance()->eWalletPaymentTimeout;

        if ( $minutes <= 0 ) {
            $seconds = self::E_WALLET_EXPIRATION_TIME;
        } else {
            $minutes = max(self::E_WALLET_PAYMENT_TIMEOUT_MIN, min(self::E_WALLET_PAYMENT_TIMEOUT_MAX, $minutes));
            $seconds = $minutes * MINUTE_IN_SECONDS;
        }

        /**
         * Filter the expiration of payment waiting time for an order with a used coupon.
         *
         * @since 3.46.0
         *
         * @param int $seconds Time in seconds.
         */
        $seconds = (int) apply_filters( 'mlmsoft_integration_e_wallet_expiration_time', $seconds );

        return $seconds > 0 ? $seconds : self::E_WALLET_EXPIRATION_TIME;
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

# --- EOF
