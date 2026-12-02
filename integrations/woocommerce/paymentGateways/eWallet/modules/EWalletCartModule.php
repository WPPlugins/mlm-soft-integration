<?php declare(strict_types=1); 
/**
 * File: EWalletCartModule.php
 */
namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCartHelper;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\traits\SingletonTrait;
use WC_Coupon;
use WC_Discounts;

class EWalletCartModule
{
    use SingletonTrait;

    /**
     * @since 3.31.0
     * 
     * @var EWalletCartHelper
     */
    protected $cartHelper;

    /**
     * Set by `cartUpdated()` when it intentionally removes an e-wallet coupon (cart contents
     * changed, so the coupon's fixed amount no longer matches the total) — read by
     * `mayBeReapplyOrphanedCoupon()` to tell that apart from a coupon that went missing through
     * an unintended means (a session reset, a payment-provider redirect), which is the only case
     * it should be restoring.
     *
     * @since 3.42.0
     *
     * @var bool
     */
    protected $couponIntentionallyRemoved = false;

    /**
     * Constructor.
     */
    public function __construct()
    {
        /**
         * @see woocommerce\includes\class-wc-payment-gateways.php
         */
        add_filter('woocommerce_available_payment_gateways', [$this, 'removeGatewayIfPaid']);
        add_filter('woocommerce_cart_totals_coupon_label', [$this, 'getCouponLabel'], 10, 2);
        add_action('woocommerce_removed_coupon', [$this, 'couponRemoved']);

        /**
         * @since 3.42.0 Using `maybeCartUpdatedOnQuantitySet` callback.
         */
        // add_action('woocommerce_cart_item_set_quantity', [$this, 'cartUpdated']);
        add_action('woocommerce_cart_item_set_quantity', [$this, 'maybeCartUpdatedOnQuantitySet']);

        add_action('woocommerce_add_to_cart', [$this, 'cartUpdated']);
        add_action('woocommerce_cart_item_removed', [$this, 'cartUpdated']);
        add_action('woocommerce_cart_item_restored', [$this, 'cartUpdated']);

        /**
         * @since 3.31.0
         * 
         * @see woocommerce\includes\class-wc-cart.php
         */
        add_action('woocommerce_before_calculate_totals', [$this, 'mayBeReapplyOrphanedCoupon']);
    }

    /**
     * @since 3.31.0
     */
    public function getCartHelper(): EWalletCartHelper
    {
        if ( is_null($this->cartHelper) ) {
            $this->cartHelper = EWalletCartHelper::getInstance();
        }

        return $this->cartHelper;
    }

    /**
     * @since 3.31.0
     */
    public function mayBeReapplyOrphanedCoupon()
    {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
            return;
        }

        if ( ! is_user_logged_in() ) {
            return;
        }

        /**
         * The coupon isn't missing by accident — `cartUpdated()` removed it on purpose earlier
         * in this same request, because the cart contents (and so the coupon's fixed amount)
         * just changed. Restoring it here would immediately race the very removal that made it
         * "orphaned" in the first place: WooCommerce recalculates totals several times per
         * add_to_cart request, so the next pass would find the coupon back and either drop it
         * again or collide with it, surfacing WooCommerce's own "Coupon code already applied!"
         * notice — carrying a raw internal coupon code — to a customer who did nothing wrong.
         *
         * @see MLM-4262 (unrelated: multiple-recalculations guard below, not this race)
         * @since 3.42.0
         */
        if ( $this->couponIntentionallyRemoved ) {
            return;
        }

        if ( $this->getCartHelper()->isCouponAppliedToCart() ) {
            return;
        }

        /**
         * Totals are recalculated several times per request — the cart session load, the
         * `[woocommerce_cart]` shortcode and the shipping calculator each call
         * `calculate_totals()` — so one re-attach attempt per request is enough. Without this
         * the customer saw everything this method runs into repeated once per recalculation.
         *
         * @see MLM-4262
         * @since 3.32.2
         */
        static $alreadyAttempted = false;
        if ( $alreadyAttempted ) {
            return;
        }
        $alreadyAttempted = true;

        static $remoteUserAccountId = null;
        if ( is_null($remoteUserAccountId) ) {
            /**
             * A logged-in WP user (e.g. an administrator) may have no MLM-Soft account
             * linked at all, so `getCurrentAccountId()` throwing here is expected, not
             * a fault — there is simply no orphaned coupon to look for.
             */
            try {
                $remoteUserAccountId = EWalletCartHelper::getCurrentAccountId();
            } catch (Exception $exception) {
                return;
            }
        }
       
        global $wpdb;
        $pre = $wpdb->prefix;

        /**
         * @since 3.31.0 @todo Make const EWalletCoupon::BONUSES_RESERVED as public.
         */
        $couponCodes = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.post_title AS coupon_code FROM {$pre}posts AS p
                    JOIN {$pre}postmeta AS pm_account ON p.ID = pm_account.post_id
                    -- MLMSoftLocalUser::ACCOUNT_ID_META_KEY
                    AND pm_account.meta_key = %s 
                    -- $remoteUserAccountId
                    AND pm_account.meta_value = %s 
                    JOIN {$pre}postmeta AS pm_usage ON p.ID = pm_usage.post_id 
                    AND pm_usage.meta_key = 'usage_count' 
                    AND pm_usage.meta_value = '0' 
                    JOIN {$pre}postmeta AS pm_bonuses ON p.ID = pm_bonuses.post_id
                    -- EWalletCoupon::BONUSES_RESERVED
                    AND pm_bonuses.meta_key = %s
                    AND pm_bonuses.meta_value = '1'
                    -- A coupon worth nothing must never be re-attached: it shows the customer a
                    -- zero discount line and, having no wallet to credit, can never be cancelled
                    -- either. @see MLM-4382, @since 3.35.3
                    JOIN {$pre}postmeta AS pm_wallet ON p.ID = pm_wallet.post_id
                    -- EWalletCoupon::WALLET_ID_META_KEY
                    AND pm_wallet.meta_key = %s
                    AND pm_wallet.meta_value <> ''
                    JOIN {$pre}postmeta AS pm_amount ON p.ID = pm_amount.post_id
                    AND pm_amount.meta_key = 'coupon_amount'
                    AND pm_amount.meta_value + 0 > 0
                    LEFT JOIN {$pre}postmeta AS pm_order ON p.ID = pm_order.post_id
                    -- EWalletCoupon::ORDER_ID_META_KEY, @since 3.32.2
                    AND pm_order.meta_key = %s
                    WHERE p.post_type = 'shop_coupon'
                    AND p.post_status = 'publish'
                    -- EWalletCoupon::WALLET_CODE_PREFIX
                    AND p.post_title LIKE %s
                    -- The coupon is not attached to an order yet, @since 3.32.2
                    AND ( pm_order.meta_id IS NULL OR pm_order.meta_value = '' )
                    ORDER BY p.ID DESC
                ",
                MLMSoftLocalUser::ACCOUNT_ID_META_KEY,
                $remoteUserAccountId,
                'mlmsoft_v3_bonuses_reserved',
                EWalletCoupon::WALLET_ID_META_KEY,
                EWalletCoupon::ORDER_ID_META_KEY,
                EWalletCoupon::WALLET_CODE_PREFIX.'%'
            ),
            OBJECT_K
        );

        if ( $wpdb->num_rows == 0 ) {
            return;
        } else if ( $wpdb->num_rows > 1 ) {
            // @since 3.31.0 @todo
            return;
        }

        $couponCode = array_key_first($couponCodes);

        /**
         * WooCommerce can still refuse the coupon, most visibly once the customer's own
         * unpaid order holds it: `WC_Checkout::create_order()` calls
         * `WC_Abstract_Order::hold_applied_coupons()`, and a held coupon counts towards the
         * usage limit until the payment goes through, so re-applying it fails with "coupon
         * usage limit reached". This is a background re-attach — a refusal has to stay silent
         * rather than push core's coupon errors at the customer.
         *
         * @see MLM-4262
         * @since 3.32.2
         */
        $coupon = new WC_Coupon($couponCode);

        /**
         * Don't use $coupon->is_valid() this method has been deprecated since WooCommerce 3.2.0.
         * @see class-wc-coupon.php
         */
        // if ( ! $coupon->is_valid() ) {
        //     return;
        // }

        $discounts = new WC_Discounts(WC()->cart);
        $result = $discounts->is_coupon_valid($coupon);
        if ( is_wp_error($result) ) {
            /**
             * Coupon is invalid.
             * The $result contains a message about why the coupon did not work.
             */
            return;
        }

        /**
         * Here we have one orphaned coupon, let's apply it again.
         */
        WC()->cart->apply_coupon($couponCode);
    }

    /**
     * @param array $gateways
     * @return mixed
     */
    public function removeGatewayIfPaid($gateways)
    {
        /**
         * @since 3.31.0 Added checking for `checkout_pay_page`.
         */
        if ( $this->getCartHelper()->isCouponAppliedToCart() || is_checkout_pay_page() ) {
            unset($gateways[MLMSoftEWalletGateway::GATEWAY_ID]);
        }
        return $gateways;
    }

    /**
     * @param string $label
     * @param WC_Coupon $coupon
     * @return string
     */
    public function getCouponLabel($label, $coupon)
    {
        if (EWalletCoupon::isEWalletCoupon($coupon->get_code())) {
            /**
             * @since 3.7.1 Added filter for customizing translation.
             * @since 3.32.4 Changed filter name to prevent conflict with filter in MLMSoftPlugin::translate function.
             */
            return apply_filters('mlmsoft_integration_coupon_label_message', MLMSoftPlugin::translate('Payment from an e-wallet'));
        }
        return $label;
    }

    /**
     * @param string $code
     */
    public function couponRemoved($code)
    {
        if (EWalletCoupon::isEWalletCoupon($code)) {
            $coupon = new EWalletCoupon($code);
            if (!$coupon->get_id()) {
                return;
            }
            
            /**
             * Prevent the removing of the coupon and the return of points to the bonus wallet 
             * in case of problems on the payment system payment page.
             * @see issue #3172.
             *
             * @since 3.9.6
             */
            global $wpdb;
            $pre = $wpdb->prefix;

            $orderId = $wpdb->get_var( 
                $wpdb->prepare( 
                    "SELECT order_id FROM {$pre}woocommerce_order_items WHERE order_item_name = %s LIMIT 1;", 
                    $code
                ) 
            );
       
            if ( (int) $orderId > 0 ) {
                
                $order = wc_get_order($orderId);

                /**
                 * Before remove the coupon, check the order status.
                 * The `CHECKOUT_DRAFT` constant will be added to the `OrderStatus` class starting with Woocommerce 10.3.0.
                 * 
                 * @since 3.11.0
                 */
                if ( $order->get_status() !== 'checkout-draft' ) {
                    $paymentMethod = $order->get_payment_method();
                    $datePaid = $order->get_date_paid();
                    
                    if ( ! empty($paymentMethod) && empty($datePaid) ) {
                        // In this case, do not remove the coupon.
                        return;
                    }
                }
            }
            
            try {
                EWalletCartHelper::getInstance()->removeEWalletCoupon($coupon);
            } catch (Exception $exception) {
                wc_add_notice($exception->getMessage(), 'error');
            }
        }
    }

    /**
     * `normalize_cart()` (WooCommerce Store API's `CartController`) silently clamps a cart
     * item's quantity to its current `QuantityLimits` — most commonly because available stock
     * dropped below what is already in the cart — and does so from `AbstractCartRoute::
     * get_response()`, which runs on *every* request to `/wc/store/v1/cart`, including a plain
     * read: WooCommerce core's own MiniCart block ships a JS module that GETs that exact
     * endpoint on every page it renders on, and this plugin's own host themes have been seen
     * doing the same server-side for unrelated hydration purposes. When a clamp happens, the
     * `set_cart_item_quantity()` it calls ends up firing `woocommerce_cart_item_set_quantity`
     * unconditionally, via `WC_Cart::set_quantity()` — the same hook `cartUpdated()` listens on
     * below to treat "the cart changed" as a reason to drop the e-wallet coupon. The result: a
     * customer's wallet coupon (and its reserved bonuses) could vanish from nothing more than
     * loading a page, with no cart-changing action on their part.
     *
     * A customer genuinely changing their cart's quantity always does so through a write
     * request — a classic cart page form POST, or a Store API PUT/PATCH/POST — never a GET or
     * HEAD, which by HTTP convention has no customer-visible side effects. That makes the
     * current request's method a reliable way to tell a real quantity change apart from an
     * automatic, read-triggered correction, regardless of which caller ends up invoking
     * `normalize_cart()`.
     *
     * @since 3.42.0
     *
     * @see self::cartUpdated()
     */
    public function maybeCartUpdatedOnQuantitySet()
    {
        $requestMethod = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
        if ( in_array( $requestMethod, [ 'GET', 'HEAD' ], true ) ) {
            return;
        }

        $this->cartUpdated();
    }

    /**
     * @since 3.11.0
     * @since 3.35.2 @see NWP-169 `removeEWalletCoupon()` throws when the coupon's account/wallet
     * postmeta is missing (e.g. a stale or corrupted eWallet coupon left in the
     * cart), and this method is hooked on `woocommerce_cart_item_removed` (among
     * others) with no exception handler — an uncaught exception there crashes the
     * whole cart-item-removal request, so the item never actually gets removed.
     * `couponRemoved()` above already guards the identical call the same way.
     */
    public function cartUpdated()
    {
        $eWalletCartHelper = EWalletCartHelper::getInstance();
        $coupon = $eWalletCartHelper->getCartCoupon();
        if (!empty($coupon)) {
            try {
                EWalletCartHelper::getInstance()->removeEWalletCoupon($coupon);

                /**
                 * @since 3.42.0 @see self::$couponIntentionallyRemoved
                 */
                $this->couponIntentionallyRemoved = true;
            } catch (Exception $exception) {
                wc_add_notice($exception->getMessage(), 'error');
            }
        }
    }
}

# --- EOF
