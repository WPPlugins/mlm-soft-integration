<?php declare(strict_types=1); 
/**
 * File: EWalletCoupon.php
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use WC_Coupon;
use WP_Error;
use MLMSoft\core\MLMSoftMailer;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\enums\CouponDiscountType;
use Automattic\WooCommerce\Enums\OrderStatus;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCartHelper;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\EWalletApi;

class EWalletCoupon extends WC_Coupon
{
    public const COUPON_AMOUNT_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'coupon_amount';
    public const COUPON_PAYMENT_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'coupon_payment';
    public const COUPON_CANCEL_PAYMENT_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'coupon_cancel_payment';

    public const WALLET_ID_META_KEY = 'wallet_id';
    public const ACCOUNT_ID_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'account_id';
    public const PAY_AMOUNT_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'pay_amount';
    public const ORDER_ID_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'order_id';

    public const WALLET_CODE_PREFIX = 'e-wallet-pay_';

    private const BONUSES_RESERVED = MLMSoftPlugin::PLUGIN_PREFIX . 'bonuses_reserved';

    /**
     * @since 3.20.2
     */
    public const BACKTRACE_COUPON_CANCEL_PAY_BONUSES_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'backtrace_cancel_pay_bonuses';

    /**
     * Addresses already notified about a cancellation attempt of this coupon, one row each.
     *
     * @see self::filterNotifiedRecipients()
     *
     * @since 3.48.0
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.    
    public const CANCEL_NOTIFIED_EMAIL_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'coupon_cancel_notified_email';

    /**
     * @since 3.26.0
     */
    public const APPLYING_COUPON_META_PREFIX  = MLMSoftPlugin::PLUGIN_PREFIX . 'applying_coupon_';

    /**
     * @since 3.26.0
     */    
    public const APPLYING_COUPON_EXPIRATION_TIME = 10; // sec

    /**
     * The number of scheduler task reassignments performed for this coupon.
     *
     * @see EWalletCouponMonitor
     *
     * @since 3.33.0
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.       
    public const SCHEDULER_RETRY_COUNT_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'scheduler_retry_count';

    /**
     * The maximum number of scheduler task reassignments.
     * Once the limit is reached, the coupon requires manual processing.
     *
     * @since 3.33.0
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.       
    public const SCHEDULER_MAX_RETRY_ATTEMPTS = 3;

    /**
     * The base delay before the task is reassigned, in seconds.
     *
     * It must not be less than the `action_scheduler_failure_period` filter value (300 by default),
     * otherwise a task that is still physically running may be duplicated.
     *
     * @see woocommerce\packages\action-scheduler\classes\ActionScheduler_QueueCleaner.php:355
     *
     * @since 3.33.0
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.       
    public const SCHEDULER_RETRY_DELAY = 300; // sec

    /**
     * @var MLMSoftCouponLogger
     *
     * @since 3.24.0
     */
    protected $logger;

    /**
     * Whether this object is allowed to insert a brand new coupon post.
     *
     * `new EWalletCoupon($code)` keeps the code but leaves the id at 0 when the code does not
     * resolve to a published coupon (@see WC_Coupon::__construct()), and `WC_Data::save()`
     * inserts a new post whenever the id is 0. Every writer working from a code that has been
     * cancelled, expired or deleted therefore used to resurrect the coupon as a fresh post
     * carrying nothing but the defaults — no wallet id, no pay amount, zero amount — which can
     * never be cancelled again.
     *
     * Only `create()` legitimately inserts a coupon, so it is the only place that raises this.
     *
     * @see MLM-4382
     * @since 3.35.3
     *
     * @var bool
     */
    private $insertAllowed = false;

    /**
     * Constructor.
     */
    public function __construct($data = '')
    {
        parent::__construct($data);

        /**
         * @since 3.24.0
         */
        if ( is_null($this->logger) ) {
            $this->logger = new MLMSoftCouponLogger();
        }
    }

    /**
     * @param integer $accountId
     * @param integer $walletId
     * @param float $amount
     * @param integer $expirationTime
     * @param string  $couponType
     * @return EWalletCoupon
     */
    public static function create(
        $accountId, 
        $walletId, 
        $amount, 
        $expirationTime = 3600, 
        $couponType = CouponDiscountType::FIXED_CART
    ) {
        /**
         * @since 3.26.0
         */
        if ( ! self::isExpiredApplyingCoupon($couponType) ) {
            $error = new WP_Error();
            $error->add(
                'error', 
                MLMSoftPlugin::translate('The payment process is in progress...'),
                'error'
            );
            return $error;
        }

        /**
         * @since 3.26.0
         */
        if ( EWalletCartHelper::getInstance()->isCouponAppliedToCart($couponType) ) {
            $error = new WP_Error();
            $error->add(
                'error', 
                MLMSoftPlugin::translate('Coupon already applied to cart'),
                'error'
            );
            return $error;
        }

        /**
         * @since 3.26.0
         */
        self::setApplyingCouponFlag($couponType);

        $amount = apply_filters(self::COUPON_AMOUNT_FILTER, $amount);

        /**
         * Using the walletId in the coupon code.
         * @since 3.6.3
         */
        $code = self::createCouponCode($walletId);
        $coupon = new EWalletCoupon();
        $coupon->set_code($code);
        $coupon->set_description('');
        /**
         * @since 3.26.0 $couponType variable is used instead of a constant.
         */        
        $coupon->set_discount_type($couponType);
        $coupon->set_amount($amount);
        $coupon->set_individual_use(false);
        $coupon->set_usage_limit(1);
        $coupon->setWalletId($walletId);
        $coupon->setAccountId($accountId);
        $coupon->setPayAmount($amount);
        $coupon->set_date_expires(time() + $expirationTime);

        /**
         * @see self::$insertAllowed
         * @since 3.35.3
         */
        $coupon->insertAllowed = true;

        $coupon->save();
        return $coupon;
    }

    /**
     * Refuse to insert a coupon post that only `create()` may create.
     *
     * A coupon code outlives its post: it stays in the customer's session, in the persistent
     * cart and in the line items of orders long after the coupon has been cancelled, has
     * expired or has been deleted. Saving an object built from such a code used to insert a
     * new, structurally broken coupon (MLM-4382) which then haunted the cart forever, so the
     * write is dropped instead — the caller keeps a usable object, the database stays clean.
     *
     * @see self::$insertAllowed
     * @see MLM-4382
     * @since 3.35.3
     *
     * @return int Coupon id, 0 when the write was refused.
     */
    public function save()
    {
        if ( ! $this->get_id() && ! $this->insertAllowed ) {
            $this->logger->log([
                'action_id'   => MLMSoftCouponLogger::INCOMPLETE,
                'coupon_code' => $this->get_code(null),
                'account_id'  => $this->getAccountId(),
                'message'     => 'The coupon post no longer exists. Refused to insert it again.',
            ]);

            return 0;
        }

        return parent::save();
    }

    /**
     * Whether cancelling this coupon owes the customer nothing.
     *
     * True for the coupons resurrected by the pre-3.35.3 writers described in
     * `self::$insertAllowed`: with no wallet id there is no wallet to credit, and with a zero
     * amount there is nothing to credit it with, so no bonus was ever debited for them. Such a
     * coupon can be released safely, whereas a coupon that does carry a wallet id and an amount
     * must keep failing loudly until the wallet operation goes through.
     *
     * @see MLM-4382
     * @since 3.35.3
     */
    public function hasNothingToReturn(): bool
    {
        return '' === (string) $this->getWalletId()
            && 0.0 === (float) $this->getPayAmount()
            && 0.0 === (float) $this->get_amount(null);
    }

    /**
     * @since 3.26.0
     */
    public static function isExpiredApplyingCoupon(string $discountType = ''): bool
    {
        if ( '' == $discountType ) {
            return true;
        }

        $timestamp = (int) get_user_meta(
            get_current_user_id(), 
            self::APPLYING_COUPON_META_PREFIX.$discountType, 
            true
        );

        if ( $timestamp < time() ) {
            return true;
        }

        return false;
    }

    /**
     * @since 3.26.0
     */
    public static function setApplyingCouponFlag(string $discountType = ''): void
    {
        if ( '' == $discountType ) {
            return;
        }

        update_user_meta(
            get_current_user_id(), 
            self::APPLYING_COUPON_META_PREFIX.$discountType, 
            time() + self::APPLYING_COUPON_EXPIRATION_TIME
        );        
    }

    /**
     * @param string $code
     * @return bool
     */
    public static function isEWalletCoupon($code)
    {
        return str_starts_with($code, self::WALLET_CODE_PREFIX);
    }

    /**
     * The number of scheduler task reassignments already performed.
     *
     * @since 3.33.0
     *
     * @return integer
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.       
    public function getSchedulerRetryCount()
    {
        return (int) $this->get_meta(self::SCHEDULER_RETRY_COUNT_META_KEY, true);
    }

    /**
     * Whether the scheduler task may be reassigned one more time.
     *
     * @since 3.33.0
     *
     * @return bool
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.       
    public function canRetryScheduler()
    {
        return $this->getSchedulerRetryCount() < self::SCHEDULER_MAX_RETRY_ATTEMPTS;
    }

    /**
     * Increase the reassignment counter.
     *
     * @since 3.33.0
     *
     * @return integer The number of reassignments performed.
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.       
    public function increaseSchedulerRetryCount()
    {
        $retryCount = $this->getSchedulerRetryCount() + 1;

        $this->update_meta_data(self::SCHEDULER_RETRY_COUNT_META_KEY, $retryCount);
        $this->save();

        return $retryCount;
    }

    /**
     * Progressive delay before the next reassignment attempt.
     *
     * @since 3.33.0
     *
     * @return integer Seconds.
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.       
    public function getSchedulerRetryDelay()
    {
        return self::SCHEDULER_RETRY_DELAY * ($this->getSchedulerRetryCount() + 1);
    }

    /**
     * @param integer $walletId
     */
    public function setWalletId($walletId)
    {
        $this->update_meta_data(self::WALLET_ID_META_KEY, $walletId);
    }

    /**
     * @return string
     */
    public function getWalletId()
    {
        return $this->get_meta(self::WALLET_ID_META_KEY, true);
    }

    /**
     * @param integer $orderId
     */
    public function setOrderId($orderId)
    {
        /**
         * @since 3.24.0
         */
        $this->logger->log([
            'action_id'   => MLMSoftCouponLogger::ATTACHED,
            'coupon_code' => $this->get_code(null),
            'account_id'  => $this->getAccountId(),
            'message'     => 'Coupon is attached to the order #'.$orderId.'.',
        ]);

        $this->update_meta_data(self::ORDER_ID_META_KEY, $orderId);
    }

    /**
     * @return integer
     */
    public function getOrderId()
    {
        return $this->get_meta(self::ORDER_ID_META_KEY, true);
    }

    /**
     * @param $accountId
     */
    public function setAccountId($accountId)
    {
        $this->update_meta_data(self::ACCOUNT_ID_META_KEY, $accountId);
    }

    /**
     * @return string
     */
    public function getAccountId()
    {
        return $this->get_meta(self::ACCOUNT_ID_META_KEY, true);
    }

    /**
     * @param float $amount
     */
    public function setPayAmount($amount)
    {
        $this->update_meta_data(self::PAY_AMOUNT_META_KEY, $amount);
    }

    /**
     * @return float
     */
    public function getPayAmount()
    {
        return $this->get_meta(self::PAY_AMOUNT_META_KEY, true);
    }

    /**
     * @return bool
     */
    public function isPaid()
    {
        return (bool)$this->get_meta(self::BONUSES_RESERVED, true);
    }

    /**
     * @since 3.35.3 Add second param $logAction
     * 
     * @param bool $value
     * @param bool $logAction
     */
    public function setPaid($value = true, $logAction = true)
    {
        /**
         * @since 3.24.0
         * @since 3.35.3 Checking $logAction before writing to the log.
         */
        if ( $logAction ) {
            $reserved = $value ? 'debited from account':'returned to account';
            $this->logger->log([
                'action_id'   => MLMSoftCouponLogger::BONUSES_RESERVED,
                'coupon_code' => $this->get_code(null),
                'account_id'  => $this->getAccountId(),
                'message'     => 'Bonuses: '. $reserved,
            ]);
        }
        
        $this->update_meta_data(self::BONUSES_RESERVED, $value);
        $this->save();
    }

    /**
     * @param integer $operationTypeId
     * @throws Exception
     */
    public function payFromWallet($operationTypeId)
    {
        if ($this->isPaid()) {
            return;
        }

        $paymentAmount = $this->getPayAmount();
        if (empty($paymentAmount) || !$paymentAmount) {
            $paymentAmount = $this->get_amount(null);
        }

        $amount = -abs($paymentAmount);
        $comment = MLMSoftPlugin::translate('Pay with bonuses. Coupon {{couponCode}}', ['couponCode' => $this->get_code()]);

        /**
         * @since 3.24.0 Added 4th param.
         */
        $this->createWalletOperation($operationTypeId, $amount, $comment, $this->get_code());

        $this->setPaid();
    }

    /**
     * 
     * @param integer $operationTypeId
     * @throws Exception
     * 
     * @since 3.20.2 Added a boolean value as a return value.
     */
    public function cancelPayment($operationTypeId): bool
    {
        if (!$this->isPaid()) {
            return false;
        }

        /**
         * Prevent payment cancellation if the order status is "Completed".
         * 
         * @since 3.20.2
         */
        $orderId = (int) $this->getOrderId();
        if ( $orderId > 0 ) {
            $order = wc_get_order($orderId);
            if ( OrderStatus::COMPLETED === $order->get_status() ) {

                /**
                 * @since 3.21.0
                 */
                if ( WCIntegrationOptions::getInstance()->backtraceCancelPayEnabled ) {
                    $backtrace = wp_debug_backtrace_summary(null, 0, false);
                    add_post_meta( 
                        $this->get_id(), 
                        self::BACKTRACE_COUPON_CANCEL_PAY_BONUSES_KEY,
                        $backtrace
                    );
                    /**
                     * @since 3.21.0
                     */
                    $this->emailNotification($this->get_code(), $backtrace, $order);
                }

                /**
                 * @since 3.24.0
                 * @since 3.26.0 Fixed typo.
                 */
                $this->logger->log([
                    'action_id'   => MLMSoftCouponLogger::CANCEL,
                    'coupon_code' => $this->get_code(),
                    'account_id'  => $this->getAccountId(),
                    'message'     => 'Order #'.$order->get_id().' has status '.$order->get_status().' Payment cancellation has been stopped.',
                ]);

                return false;
            }
        }

        /**
         * A coupon with no wallet id and a zero amount cannot be cancelled through the API:
         * `createWalletOperation()` throws `The coupon was not created correctly` before it
         * reaches the wallet, so the reserved flag was never cleared and every later attempt
         * threw again — the coupon became impossible to remove from the cart. Nothing was ever
         * debited for it (@see self::hasNothingToReturn()), so release it locally and report the
         * cancellation as done, letting the caller drop and delete it.
         *
         * @see MLM-4382
         * @since 3.35.3
         */
        if ( $this->hasNothingToReturn() ) {
            $this->logger->log([
                'action_id'   => MLMSoftCouponLogger::INCOMPLETE,
                'coupon_code' => $this->get_code(),
                'account_id'  => $this->getAccountId(),
                'message'     => 'No wallet id and a zero amount: nothing to return. Bonuses reservation released locally.',
            ]);

            $this->setPaid(false, false);

            return true;
        }

        $paymentCancellationAmount = $this->getPayAmount();
        if (empty($paymentCancellationAmount) || !$paymentCancellationAmount) {
            $paymentCancellationAmount = $this->get_amount(null);
        }

        /**
         * Using automatic typecoercion.
         * 
         * @since 3.48.1
         */
        $amount = abs($paymentCancellationAmount * 1);

        $comment = MLMSoftPlugin::translate('Cancel payment. Coupon {{couponCode}}', ['couponCode' => $this->get_code()]);

        /**
         * @since 3.21.0
         */
        if ( WCIntegrationOptions::getInstance()->backtraceCancelPayEnabled ) {
            /**
             * @since 3.20.2
             */
            $backtrace = wp_debug_backtrace_summary(null, 0, false);
            add_post_meta( 
                $this->get_id(), 
                self::BACKTRACE_COUPON_CANCEL_PAY_BONUSES_KEY,
                $backtrace
            );

            /**
             * If we require notification of coupon cancellation for other reasons,
             * please remove the comment from the line below.
             * 
             * @since 3.21.0
             */
            // $this->emailNotification($this->get_code(), $backtrace);
        }

        /**
         * @since 3.24.0 Added 4th param.
         */
        $this->createWalletOperation($operationTypeId, $amount, $comment, $this->get_code());

        $this->setPaid(false);

        /**
         * @since 3.20.2
         */
        return true;
    }

    /**
     * @since 3.21.0
     */
    private function emailNotification(string $couponCode, string | array $backtrace = '', $order = null): void
    {
        if ( WCIntegrationOptions::getInstance()->backtraceEmailEnabled ) {
            
            $emailItems = WCIntegrationOptions::getInstance()->backtraceEmailList;
            $recipients = [];
            foreach($emailItems as $item) {
                if ( $item->valid ) {
                    $recipients[] = $item->email;
                }
            }

            /**
             * One notification per address per coupon.
             *
             * `cancelPayment()` is reached once per `woocommerce_cart_item_removed`, and a single
             * request can fire that hook several times — e.g. WPC Product Bundles removing a
             * bundle and then each of its child items on `woocommerce_cart_loaded_from_session`
             * (order #349913: three calls in one request, three identical emails). The coupon is
             * refused every time, stays in the cart, and the next removal reaches it again.
             *
             * @since 3.48.0
             */
            $recipients = $this->filterNotifiedRecipients($recipients);

            if ( empty($recipients) ) {
                return;
            }

            /**
             * @debug action
             */
            // if ( is_null($order) ) {
            //     $order = wc_get_order('74998');
            // }

            $mailer = new MLMSoftMailer();

            /**
             * Email subject.
             */
            $subject = str_replace(
                ['https://', 'http://'],
                '', 
                home_url()
            ).' — coupon cancellation';

            /**
             * Email message.
             */
            $message[] = $subject.': '.$couponCode;
            $message[] = '';
            if ( ! is_null($order) ) {
                $message[] = 'Order ID     : '.$order->get_id();
                $message[] = 'Order status : '.$order->get_status();
            }
            $message[] = '<span style="text-decoration:underline;">Backtrace</span>';

            foreach( $backtrace as $key=>$line ) {
                if ( empty($line) ) {
                    continue;
                }
                $message[] = '<span style="white-space:nowrap;font-weight:500;">'.$line.'</span>';
            }

            foreach( $recipients as $recipient ) {
                /**
                 * @since 3.48.0 Keep the `wp_mail()` result for the log.
                 */
                $mailSent = $mailer->sendMessage(
                    $recipient,
                    $subject,
                    implode('<br />', $message)
                );

                /**
                 * @since 3.48.0
                 */
                // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.                
                $this->logger->log([
                    'action_id'   => MLMSoftCouponLogger::EMAIL_NOTIFICATION,
                    'coupon_code' => $couponCode,
                    'account_id'  => $this->getAccountId(),
                    'message'     => 'Email notification '.( $mailSent ? 'sent' : 'failed' ).': '.$recipient
                        .( is_null($order) ? '' : '. Order #'.$order->get_id().' has status '.$order->get_status() ).'.',
                ]);
            }
        }
    }

    /**
     * Drop duplicate addresses and the ones already notified about this coupon, then mark the
     * rest as notified — before sending, since SMTP takes seconds and a parallel request must
     * not slip through in the meantime.
     *
     * Kept in post meta (one row per address), so the guard holds across requests as well:
     * the coupon stays in the cart of a completed order and every later cart change hits it.
     *
     * @since 3.48.0
     *
     * @param string[] $recipients
     * @return string[]
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.    
    private function filterNotifiedRecipients(array $recipients): array
    {
        $recipients = array_unique(
            array_filter(
                array_map(static fn($email) => strtolower(trim((string) $email)), $recipients)
            )
        );

        $couponId = $this->get_id();
        if ( ! $couponId ) {
            return $recipients;
        }

        $notified = array_map('strtolower', (array) get_post_meta($couponId, self::CANCEL_NOTIFIED_EMAIL_META_KEY, false));

        $pending = [];
        foreach ( $recipients as $email ) {
            if ( in_array($email, $notified, true) ) {
                continue;
            }
            add_post_meta($couponId, self::CANCEL_NOTIFIED_EMAIL_META_KEY, $email);
            $pending[] = $email;
        }

        return $pending;
    }

    /**
     * @param integer $operationTypeId
     * @param float $amount
     * @param string $comment
     * @throws \HttpException
     */
    private function createWalletOperation($operationTypeId, $amount, $comment, string $coupon_code = '')
    {
        $accountId = $this->getAccountId();
        $walletId = $this->getWalletId();

        if (!$accountId || !$walletId) {
            throw new Exception(MLMSoftPlugin::translate('The coupon was not created correctly'));
        }

        $mlmSoftPlugin = MLMSoftPlugin::getInstance();

        /** @disregard */
        $mlmSoftPlugin->api3->post("account/$accountId/wallet/$walletId/operation", [
            'operationTypeId' => $operationTypeId,
            'amount' => $amount,
            'comment' => $comment
        ]);

        /**
         * The balance has changed.
         *
         * @since 3.51.0 MLM-4610
         */
        EWalletApi::flushWalletsCache($accountId);
        
        /**
         * @since 3.24.0
         */
        $operationId = WCIntegrationOptions::getInstance()->walletOperationIdToCancelPayWithBonuses;
        $this->logger->log([
            'action_id'   => $operationTypeId == $operationId ? MLMSoftCouponLogger::CANCELLED : MLMSoftCouponLogger::PAID,
            'coupon_code' => $coupon_code,
            'account_id'  => $accountId,
            'message'     => 'Amount: '.$amount .'. ' .$comment
        ]);
    }

    /**
     * @param int $walletId EWallet ID.
     */
    private static function createCouponCode($walletId)
    {
        /**
         * Using the walletId in the coupon code.
         * @since 3.6.3
         * Example: e-wallet-pay_{walletId}_{time}-{randomBytes}
         */
        $walletId .= '_';
        $code = self::WALLET_CODE_PREFIX . $walletId . time();
        $randomBytes = bin2hex(random_bytes(8));
        return $code . '-' . $randomBytes;
    }
}

# --- EOF
