<?php
/**
 * File: EWalletApi.php
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use MLMSoft\core\MLMSoftDebug;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCartHelper;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules\EWalletCouponModule;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\lib\helpers\ArrayHelper;
use MLMSoft\traits\SignedAjaxApiTrait;
use MLMSoft\traits\SingletonTrait;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger;

class EWalletApi
{
    use SignedAjaxApiTrait;
    use SingletonTrait;

    public const API_ENDPOINT = 'e-wallet-api';
    public const GATEWAY_E_WALLETS_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'gateway_e_wallets';

    /**
     * Transient prefix of the cached `account/{id}/wallet` answer for get-payment-info.
     *
     * @since 3.51.0 MLM-4610
     */
    public const WALLETS_CACHE_PREFIX = MLMSoftPlugin::PLUGIN_PREFIX . 'ewallet_wallets_';

    /**
     * Seconds the wallets of an account are cached for get-payment-info.
     *
     * @since 3.51.0 MLM-4610
     */
    public const WALLETS_CACHE_TTL = 45;

    /**
     * @since 3.51.0 MLM-4610 The wallets cache is dropped when an order is created.
     */
    public function __construct()
    {
        $this->addHandler('get-payment-info', [$this, 'getPaymentInfo']);
        $this->addHandler('pay-with-bonuses', [$this, 'endpointPayWithBonuses']);
        $this->initAdmin(self::API_ENDPOINT, true);

        add_action('woocommerce_checkout_order_processed', [$this, 'flushCurrentWalletsCache'], 10, 0);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'flushCurrentWalletsCache'], 10, 0);
    }

    /**
     * Wallets of the account from NRM, cached for WALLETS_CACHE_TTL seconds. The checkout asks
     * for the payment info on every update (newave.kz: ~4.5 times per order, 11% of the CPU of
     * all AJAX requests), the balance changes only with a wallet operation, and every operation
     * of this plugin drops the cache (see flushWalletsCache()).
     *
     * @since 3.51.0 MLM-4610
     *
     * @param int|string $accountId
     *
     * @return array
     */
    public function getWallets($accountId)
    {
        $key = self::WALLETS_CACHE_PREFIX . $accountId;
        $wallets = get_transient($key);
        if ( is_array($wallets) ) {
            return $wallets;
        }

        $wallets = MLMSoftPlugin::getInstance()->api3->get("account/$accountId/wallet");
        if ( is_array($wallets) ) {
            set_transient($key, $wallets, self::WALLETS_CACHE_TTL);
        }

        return is_array($wallets) ? $wallets : [];
    }

    /**
     * @since 3.51.0 MLM-4610
     *
     * @param int|string $accountId
     *
     * @return void
     */
    public static function flushWalletsCache($accountId): void
    {
        if ( empty($accountId) ) {
            return;
        }
        delete_transient(self::WALLETS_CACHE_PREFIX . $accountId);
    }

    /**
     * Drop the wallets cache of the current user.
     *
     * @since 3.51.0 MLM-4610
     *
     * @return void
     */
    public function flushCurrentWalletsCache(): void
    {
        $accountId = MLMSoftLocalUser::loadFromCurrent()->getAccountId();
        if ( ! $accountId ) {
            $accountId = MLMSoftDebug::debugAccountId();
        }
        self::flushWalletsCache($accountId);
    }

    /**
     * @since 3.51.0 MLM-4610 The wallets come from getWallets(). The limits depend on the cart and
     *               are computed on every call.
     */
    public function getPaymentInfo()
    {
        $accountId = $this->getAccountId();
        $wallets = $this->getWallets($accountId);
        $currencyWalletMatches = WCIntegrationOptions::getInstance()->currencyWalletMatch;
        $currency = get_woocommerce_currency();
        $currentMatches = [];
        if (!empty($currencyWalletMatches)) {
            foreach ($currencyWalletMatches as $match) {
                if ($match['currency'] == $currency) {
                    $currentMatches[] = $match;
                }
            }
        }

        $walletMap = ArrayHelper::map($wallets, 'id', function ($array) {
            return $array;
        });

        $couponModule = EWalletCouponModule::getInstance();
        $maxAmount = $couponModule->getMaxAmount();
        $orderTotal = $couponModule->getOrderTotal();

        $result = [];
        foreach ($currentMatches as $match) {
            $walletId = $match['walletId'];
            if (!empty($walletMap[$walletId])) {
                $maxPercent = $match['maxPercent'] / 100;
                if ($maxPercent > 0) {
                    $walletMap[$walletId]['maxAmount'] = round($orderTotal * $maxPercent, 2);
                }
                $result[] = $walletMap[$walletId];
            }
        }
        $wallets = apply_filters(self::GATEWAY_E_WALLETS_FILTER, $result);

        $currency = $couponModule->getExternalCurrency();
        return [
            'wallets' => $wallets,
            'currency' => $currency,
            'maxAmount' => $maxAmount
        ];
    }

    /**
     * @param array $body
     */
    public function endpointPayWithBonuses($body)
    {
        if (!isset($body, $body['amount'], $body['walletId'])) {
            $this->sendError(MLMSoftPlugin::translate('Request validation error (required fields)'));
        }
        $amount = floatval($body['amount']);
        $walletId = $body['walletId'];
        $maxAmount = $this->getMAxAmountForWallet($walletId);
        if ($amount > $maxAmount) {
            $this->sendError(MLMSoftPlugin::translate('Amount must be less than {{maxAmount}}', ['maxAmount' => $maxAmount]));
        }
        $accountId = $this->getAccountId();

        /**
         * Whatever happens below, the balance may change: the next get-payment-info asks NRM.
         *
         * @since 3.51.0 MLM-4610
         */
        self::flushWalletsCache($accountId);

        /**
         * Added filter before creating a coupon.
         *
         * @since 3.7.1
         */
        $origin = 'checkout';
        $orderPayOption = get_option('woocommerce_checkout_pay_endpoint', 'order-pay');
        $referer = isset($_SERVER['HTTP_REFERER']) ? sanitize_text_field($_SERVER['HTTP_REFERER']) : '';    
        if (false !== strpos($referer, $orderPayOption)) {
            parse_str($referer, $parsed);
            if ( ! empty($parsed['key']) ) {
                $orderKey = $parsed['key'];
                $order_id = wc_get_order_id_by_order_key($orderKey);
                $order = wc_get_order($order_id);
                if ($order) {
                    $origin = 'checkout/order-pay';
                } else {
                    $origin = false;
                }
            }
        }
        
        $total = 0;
        $subtotal = 0;
        $shipping_total = 0;
        if ( $origin ) {
            if ( 'checkout' == $origin ) {
                
                $total = WC()->cart->total;

                /**
                 * Subtotal with tax.
                 * @since 3.15.13
                 */
                $subtotal = WC()->cart->get_subtotal() + WC()->cart->get_taxes_total();
                $subtotal = round($subtotal, 2);
                $shipping_total = WC()->cart->get_shipping_total();

                /**
                 * @since 3.9.2
                 */
                $shipping_total_tax = WC()->cart->get_shipping_tax();
                if ( $shipping_total_tax > 0 ) {
                    $shipping_total += $shipping_total_tax;
                }
                
            } else {
                /**
                 * checkout/order-pay
                 */
                /** @disregard */
                $total = $order->get_total();

                /**
                 * Subtotal with tax.
                 * @since 3.15.13
                 */
                /** @disregard */
                $subtotal = $order->get_subtotal() + $order->get_total_tax();
                /** @disregard */
                $shipping_total = $order->get_shipping_total();

                /**
                 * @since 3.9.2
                 */
                /** @disregard */
                $shipping_total_tax = $order->get_shipping_tax();
                if ( $shipping_total_tax > 0 ) {
                    $shipping_total += $shipping_total_tax;
                }
            }                
        }
        
        $attrs = [
            'handler'   => 'pay-with-bonuses',
            'accountId' => $accountId,
            'amount'    => $amount,
            'maxAmount' => $maxAmount,
            'total'     => $total,
            'subtotal'  => $subtotal,
            'shipping_total' => $shipping_total,
            'walletId'       => $walletId,
            'origin'         => $origin,
            'orderId'        => $origin == 'checkout/order-pay' ? $order->get_id() : false
        ];
        
        /**
         * Allow 3rd parties to short circuit the logic and return their own value.
         */
        $response = apply_filters('mlmsoft_integration_coupon_create', null, $attrs);

        if ( ! is_null($response) ) {
            if ( is_wp_error($response) ) {
                $this->sendError($response->get_error_message());
            } elseif ( is_array($response) || is_string($response) ) {
                return $response;
            }
            return true;
        }

        $coupon = EWalletCoupon::create($accountId, $walletId, $amount, EWalletCouponModule::getExpirationTime()); // @since 3.46.0

        /**
         * @since 3.24.0
         */
        $logger = new MLMSoftCouponLogger();

        /**
         * @since 3.26.0
         */        
        if ( is_wp_error($coupon) ) {

            $logger->log([
                'action_id'   => MLMSoftCouponLogger::CREATE,
                'account_id'  => $accountId,
                'message'     => $coupon->get_error_message()
            ]);

            $this->sendError( $coupon->get_error_message() );
        }

        /**
         * @since 3.24.0
         */
        $logger->log([
            'action_id'   => MLMSoftCouponLogger::CREATED,
            'coupon_code' => $coupon->get_code(),
            'account_id'  => $accountId,
            'message'     => 'Coupon created'
        ]);

        try {
            EWalletCartHelper::getInstance()->applyEWalletCoupon($coupon);
        } catch (Exception $exception) {
            /**
             * @since 3.24.0
             */
            $logger->log([
                'action_id'   => MLMSoftCouponLogger::APPLIED_ERROR,
                'coupon_code' => $coupon->get_code(),
                'account_id'  => $accountId,
                'message'     => $exception->getMessage(),
            ]);
            $this->sendError($exception->getMessage());
        }

        /**
         * @since 3.24.0
         */
        $logger->log([
            'action_id'   => MLMSoftCouponLogger::APPLIED_SUCCESS,
            'coupon_code' => $coupon->get_code(),
            'account_id'  => $accountId,
            'message'     => 'Coupon applied on checkout page'
        ]);

        return true;
    }

    /**
     * 
     */
    /**
     * @since 3.52.2 The debug account (MLMSOFT_DEBUG_ACCOUNT, default 1) only for a logged-in
     *               administrator: in debug the endpoint is open to guests too (`wp_ajax_nopriv_`).
     */
    private function getAccountId()
    {
        $mlmsoftUser = MLMSoftLocalUser::loadFromCurrent();
        $accountId = $mlmsoftUser->getAccountId();
        if (!$accountId && is_user_logged_in() && current_user_can('manage_options')) {
            $accountId = MLMSoftDebug::debugAccountId();
        }
        if (!$accountId) {
            $this->sendError(MLMSoftPlugin::translate('Account ID not found'));
        }
        return $accountId;
    }

    /**
     * @since 3.32.0 The limit now also honours GATEWAY_E_WALLETS_FILTER subscribers, so that
     * third-party wallet restrictions are not merely cosmetic. [MLM-4262]
     */
    private function getMAxAmountForWallet(string | int $walletId)
    {
        return EWalletCouponModule::getInstance()->getWalletMaxAmount($walletId);
    }
}

# --- EOF
