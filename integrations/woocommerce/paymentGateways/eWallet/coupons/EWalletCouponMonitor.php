<?php
/**
 * File: EWalletCouponMonitor.php
 *
 * Class EWalletCouponMonitor
 *
 * @since 3.33.0
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\coupons;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use ActionScheduler;
use ActionScheduler_Action;
use ActionScheduler_NullAction;
use ActionScheduler_Store;
use Throwable;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules\EWalletCouponModule;
use MLMSoft\traits\SingletonTrait;

/**
 * Service class for monitoring changes in the status of Action Scheduler tasks in relation to e-wallet coupons.
 * 
 * The statuses of Action Scheduler: pending -> in-progress -> complete | failed | canceled.
 *
 * @see woocommerce\packages\action-scheduler\classes\abstracts\ActionScheduler_Store.php
 */
class EWalletCouponMonitor
{
    use SingletonTrait;

    /**
     * The target hook being monitored.
     *
     * @var string
     */
    public const TARGET_HOOK = EWalletCouponModule::E_WALLET_COUPON_EXPIRED_ACTION;

    /**
     * The value of the `action_id` column in the coupon log.
     *
     * @see MLMSoftCouponLogger::log()
     *
     * @var string
     */
    public const LOG_ACTION_ID = 'coupon_scheduler_action';

    /**
     * Cache "task ID -> coupon code".
     * Needed for hooks that arrive after a task has been deleted from storage
     * (`action_scheduler_deleted_action`), when the task arguments cannot be obtained.
     *
     * @var array<int, string>
     */
    private static $couponCodes = [];

    /**
     * @var MLMSoftCouponLogger|null
     */
    private $logger = null;

    /**
     * Constructor.
     */
    public function __construct()
    {
        if ( ! class_exists( 'ActionScheduler' ) ) {
            return;
        }

        /**
         * The task has been saved to storage (status `pending`).
         *
         * do_action( 'action_scheduler_stored_action', $action_id );
         *
         * @see woocommerce\packages\action-scheduler\classes\data-stores\ActionScheduler_DBStore.php:133
         */
        add_action( 'action_scheduler_stored_action', [ $this, 'onStoredAction' ], 10, 1 );

        /**
         * The task has been taken into work (status `in-progress`).
         *
         * do_action( 'action_scheduler_before_execute', $action_id, $context );
         *
         * @see woocommerce\packages\action-scheduler\classes\abstracts\ActionScheduler_Abstract_QueueRunner.php:90
         */
        add_action( 'action_scheduler_before_execute', [ $this, 'onBeforeExecute' ], 10, 2 );

        /**
         * The task has passed the status check and is running.
         *
         * do_action( 'action_scheduler_begin_execute', $action_id, $context );
         *
         * @see woocommerce\packages\action-scheduler\classes\abstracts\ActionScheduler_Abstract_QueueRunner.php:98
         */
        add_action( 'action_scheduler_begin_execute', [ $this, 'onBeginExecute' ], 10, 2 );

        /**
         * The task callback worked without exceptions.
         *
         * do_action( 'action_scheduler_after_execute', $action_id, $action, $context );
         *
         * @see woocommerce\packages\action-scheduler\classes\abstracts\ActionScheduler_Abstract_QueueRunner.php:110
         */
        add_action( 'action_scheduler_after_execute', [ $this, 'onAfterExecute' ], 10, 3 );

        /**
         * The task is marked as completed in the storage (статус `complete`).
         *
         * do_action( 'action_scheduler_completed_action', $action_id );
         *
         * @see woocommerce\packages\action-scheduler\classes\data-stores\ActionScheduler_DBStore.php:1330
         */
        add_action( 'action_scheduler_completed_action', [ $this, 'onCompletedAction' ], 10, 1 );

        /**
         * The task execution ended with an exception (статус `failed`).
         *
         * do_action( 'action_scheduler_failed_execution', $action_id, $e, $context );
         *
         * @see woocommerce\packages\action-scheduler\classes\abstracts\ActionScheduler_Abstract_QueueRunner.php:188
         */
        add_action( 'action_scheduler_failed_execution', [ $this, 'onFailedExecution' ], 10, 3 );

        /**
         * The task did not pass the pre-execution check.
         *
         * do_action( 'action_scheduler_failed_validation', $action_id, $e, $context );
         *
         * @see woocommerce\packages\action-scheduler\classes\abstracts\ActionScheduler_Abstract_QueueRunner.php:197
         */
        add_action( 'action_scheduler_failed_validation', [ $this, 'onFailedValidation' ], 10, 3 );

        /**
         * The task is stuck in the `in-progress` status and is marked as `failed` by the collector.
         *
         * do_action( 'action_scheduler_failed_action', $action_id, $timeout );
         *
         * @see woocommerce\packages\action-scheduler\classes\ActionScheduler_QueueCleaner.php:374
         */
        add_action( 'action_scheduler_failed_action', [ $this, 'onFailedAction' ], 10, 2 );

        /**
         * PHP encountered a fatal error while executing the task.
         *
         * do_action( 'action_scheduler_unexpected_shutdown', $action_id, $error );
         *
         * @see woocommerce\packages\action-scheduler\classes\ActionScheduler_FatalErrorMonitor.php:91
         */
        add_action( 'action_scheduler_unexpected_shutdown', [ $this, 'onUnexpectedShutdown' ], 10, 2 );

        /**
         * The task has been cancelled (status `canceled`).
         *
         * do_action( 'action_scheduler_canceled_action', $action_id );
         *
         * @see woocommerce\packages\action-scheduler\classes\data-stores\ActionScheduler_DBStore.php:708
         */
        add_action( 'action_scheduler_canceled_action', [ $this, 'onCanceledAction' ], 10, 1 );

        /**
         * The task has been removed from storage.
         *
         * do_action( 'action_scheduler_deleted_action', $action_id );
         *
         * @see woocommerce\packages\action-scheduler\classes\data-stores\ActionScheduler_DBStore.php:810
         */
        add_action( 'action_scheduler_deleted_action', [ $this, 'onDeletedAction' ], 10, 1 );
    }

    /**
     * The task has been queued: status `pending`.
     *
     * @param int $actionId
     */
    public function onStoredAction( $actionId )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        $coupon = $this->getCouponFromAction( $actionId, $action );

        $this->logEvent(
            $actionId,
            'scheduled',
            'status: ' . ActionScheduler_Store::STATUS_PENDING,
            $coupon
        );
    }

    /**
     * The task is being processed: status is `in-progress`.
     *
     * @param int    $actionId
     * @param string $context  Execution context: WP Cron, Async Request, WP CLI.
     */
    public function onBeforeExecute( $actionId, $context = '' )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        /**
         * Remember the coupon code while the task is still in storage:
         * in delete hooks, task arguments are no longer available.
         */
        $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'before_execute',
            'status: ' . ActionScheduler_Store::STATUS_RUNNING . ', context: ' . $this->prepareContext( $context ),
            null, // $coupon,
            $couponCode
        );
    }

    /**
     * The task has passed the status check and has been submitted for execution.
     *
     * @param int    $actionId
     * @param string $context Execution context.
     */
    public function onBeginExecute( $actionId, $context = '' )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }
        
        // $coupon = $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'begin_execute',
            'context: ' . $this->prepareContext( $context ),
            null, // $coupon,
            $couponCode
        );
    }

    /**
     * The task callback worked without exceptions.
     *
     * Here `$action` comes as a ready-made object, no additional request to the storage is required.
     *
     * @param int                     $actionId
     * @param ActionScheduler_Action  $action
     * @param string                  $context Execution context.
     */
    public function onAfterExecute( $actionId, $action = null, $context = '' )
    {
        $actionId = (int) $actionId;

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }
        
        // $coupon = $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'after_execute',
            'context: ' . $this->prepareContext( $context ),
            null, // $coupon,
            $couponCode
        );

        /**
         * The target hook is the coupon expiration,
         * this means that at this step the coupon is considered expired.
         *
         * @see EWalletCouponModule::couponExpired()
         */
        $this->handleCouponExpiration( $actionId, $couponCode, null );
    }

    /**
     * The task is marked as completed in the store: status `complete`.
     *
     * @param int $actionId
     */
    public function onCompletedAction( $actionId )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        // $coupon = $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'completed',
            'status: ' . ActionScheduler_Store::STATUS_COMPLETE,
            null,   // $coupon,
            $couponCode
        );

        /**
         * Задача выполнена — привязка купона к задаче больше не актуальна.
         */
        $this->forgetCouponCode( $actionId );
    }

    /**
     * The task execution ended with an exception: status `failed`.
     *
     * @param int                  $actionId
     * @param \Exception|Throwable $error
     * @param string               $context Execution context.
     */
    public function onFailedExecution( $actionId, $error = null, $context = '' )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        // $coupon = $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'failed_execution',
            'status: ' . ActionScheduler_Store::STATUS_FAILED
                . ', context: ' . $this->prepareContext( $context )
                . ', error: ' . $this->prepareErrorMessage( $error ),
            null, // $coupon,
            $couponCode
        );

        /**
         * Response to unsuccessful execution (notification, re-assignment of the task, etc.).
         */

        /**
         * The `couponExpired()` callback may have crashed before the bonuses were returned
         * to the account (an API error, for example): the coupon stays paid and the money
         * stays reserved. The task is reassigned.
         *
         * @see EWalletCouponModule::couponExpired()
         *
         * @since 3.33.0
         */
        // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.
        $this->rescheduleAction(
            $actionId,
            $action,
            'failed_execution: ' . $this->prepareErrorMessage( $error )
        );
    }

    /**
     * The task did not pass the pre-execution check (for example, the status has already been changed).
     *
     * @param int                  $actionId
     * @param \Exception|Throwable $error
     * @param string               $context Execution context.
     */
    public function onFailedValidation( $actionId, $error = null, $context = '' )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        // $coupon = $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'failed_validation',
            'context: ' . $this->prepareContext( $context )
                . ', error: ' . $this->prepareErrorMessage( $error ),
            null, // $coupon,
            $couponCode
        );
    }

    /**
     * The task is stuck in the `in-progress` status and is marked as `failed` by the collector.
     *
     * @param int $actionId
     * @param int $timeout  Timeout in seconds after which the task is considered frozen.
     */
    public function onFailedAction( $actionId, $timeout = 0 )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        // $coupon = $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'timed_out',
            'status: ' . ActionScheduler_Store::STATUS_FAILED . ', timeout: ' . (int) $timeout . ' sec',
            null, // $coupon,
            $couponCode
        );

        /**
         * Response to a frozen task (re-setting, manual processing of a coupon, etc.).
         */

        /**
         * The task was frozen in the `in-progress` status and was interrupted by the collector.
         * It is unknown at which step the callback stopped, so the task is reassigned:
         * `couponExpired()` is guarded by the `get_usage_count()` and `isPaid()` checks
         * and will not return the bonuses twice.
         *
         * @see EWalletCoupon::SCHEDULER_RETRY_DELAY — the delay is not less than the timeout,
         *      so a task that is still physically running is not duplicated.
         *
         * @since 3.33.0
         */
        // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.        
        $this->rescheduleAction(
            $actionId,
            $action,
            'timed_out after ' . (int) $timeout . ' sec'
        );
    }

    /**
     * PHP encountered a fatal error while executing the task.
     *
     * @param int        $actionId
     * @param array|null $error    Array from `error_get_last()`.
     */
    public function onUnexpectedShutdown( $actionId, $error = null )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        $coupon  = $this->getCouponFromAction( $actionId, $action );
        $message = is_array( $error ) && isset( $error['message'] ) ? $error['message'] : 'Unknown fatal error';

        $this->logEvent(
            $actionId,
            'unexpected_shutdown',
            'error: ' . $message,
            $coupon
        );

        /**
         * Response to unsuccessful execution (notification, re-assignment of the task, etc.).
         */

        /**
         * `ActionScheduler_FatalErrorMonitor` calls `mark_failure()` before this hook,
         * so the task leaves the `in-progress` status immediately. `ActionScheduler_QueueCleaner`
         * only scans `in-progress` tasks, which means `action_scheduler_failed_action`
         * will never fire for this task and `onFailedAction()` will not pick it up.
         * The task has to be reassigned right here.
         *
         * @see woocommerce\packages\action-scheduler\classes\ActionScheduler_FatalErrorMonitor.php:88
         * @see woocommerce\packages\action-scheduler\classes\ActionScheduler_QueueCleaner.php:354
         *
         * @since 3.33.0
         */
        // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.        
        $this->rescheduleAction(
            $actionId,
            $action,
            'unexpected_shutdown: ' . $message
        );
    }

    /**
     * Task cancelled: status `canceled`.
     *
     * @param int $actionId
     */
    public function onCanceledAction( $actionId )
    {
        $actionId = (int) $actionId;
        $action   = $this->getAction( $actionId );

        if ( ! $this->isTargetAction( $action ) ) {
            return;
        }

        // $coupon = $this->getCouponFromAction( $actionId, $action );
        $couponCode = $this->recallCouponCode( $actionId );

        $this->logEvent(
            $actionId,
            'canceled',
            'status: ' . ActionScheduler_Store::STATUS_CANCELED,
            null, // $coupon,
            $couponCode
        );
    }

    /**
     * The task has been removed from storage.
     *
     * By this point the task entry has already been deleted, so the coupon code is taken
     * from the cache filled in the previous steps.
     *
     * @param int $actionId
     */
    public function onDeletedAction( $actionId )
    {
        $actionId   = (int) $actionId;
        $couponCode = $this->recallCouponCode( $actionId );

        if ( '' === $couponCode ) {
            return;
        }

        $this->logEvent(
            $actionId,
            'deleted',
            'The scheduler action has been deleted',
            $this->getCoupon( $couponCode ),
            $couponCode
        );

        $this->forgetCouponCode( $actionId );
    }

    /**
     * Handling coupon expiration.
     *
     * The coupon cancellation itself is carried out in `EWalletCouponModule::couponExpired()`,
     * Here the fact that the scheduler has been triggered is recorded and place is left for additional logic.
     *
     * @param int                $actionId
     * @param string             $couponCode
     * @param EWalletCoupon|null $coupon
     */
    private function handleCouponExpiration( $actionId, $couponCode, $coupon = null )
    {
        if ( ! $coupon instanceof EWalletCoupon ) {
            $this->logEvent(
                $actionId,
                'expired',
                'Coupon not found by the scheduler action args',
                null,
                $couponCode
            );
            // return;
        }

        /**
         * @since 3.33.0 place for additional logic for processing expired coupons.
         */
    }

    /**
     * Reassigning the coupon expiration task.
     *
     * The task is placed with the same hook, arguments and group as in `EWalletCartHelper`,
     * so it is processed by `EWalletCouponModule::couponExpired()` in the usual way.
     *
     * @see EWalletCartHelper — `as_schedule_single_action( ..., [ $coupon->get_code() ], ... )`.
     *
     * @since 3.33.0
     *
     * @param int                         $actionId The ID of the failed task.
     * @param ActionScheduler_Action|null $action   The failed task.
     * @param string                      $reason   The reason for the reassignment.
     *
     * @return int The ID of the new task or 0 if the task has not been reassigned.
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.
    private function rescheduleAction( int $actionId, $action, string $reason ): int
    {
        $couponCode = $this->recallCouponCode( $actionId );

        /**
         * The cache is filled within a single request. If the task failed in another process,
         * the coupon code is taken from the arguments of the task itself.
         */
        if ( '' === $couponCode ) {
            $couponCode = $this->getCouponCodeFromAction( $action );
        }

        if ( '' === $couponCode ) {
            return 0;
        }

        $coupon = $this->getCoupon( $couponCode );

        /**
         * The coupon has already been deleted — the task has nothing to process.
         */
        if ( is_null( $coupon ) ) {
            $this->logEvent(
                $actionId,
                'reschedule_skipped',
                'Coupon not found. Reason: ' . $reason,
                null,
                $couponCode
            );
            $this->forgetCouponCode( $actionId );
            return 0;
        }

        /**
         * The same early exits as in `EWalletCouponModule::couponExpired()`:
         * the coupon has been used or the bonuses have already been returned to the account.
         */
        $usageCount = (int) $coupon->get_usage_count( null );
        if ( $usageCount > 0 || ! $coupon->isPaid() ) {
            $this->logEvent(
                $actionId,
                'reschedule_skipped',
                'Nothing to process: usage count ' . $usageCount
                    . ', paid: ' . ( $coupon->isPaid() ? 'yes' : 'no' )
                    . '. Reason: ' . $reason,
                $coupon
            );
            $this->forgetCouponCode( $actionId );
            return 0;
        }

        /**
         * A task for this coupon is already queued (`pending` or `in-progress`),
         * a duplicate is not needed.
         *
         * @see woocommerce\packages\action-scheduler\functions.php:399
         */
        $isScheduled = as_has_scheduled_action(
            self::TARGET_HOOK,
            [ $couponCode ],
            EWalletCouponModule::E_WALLET_COUPON_SCHEDULER_GROUP
        );

        if ( $isScheduled ) {
            $this->logEvent(
                $actionId,
                'reschedule_skipped',
                'The action is already scheduled. Reason: ' . $reason,
                $coupon
            );
            return 0;
        }

        if ( ! $coupon->canRetryScheduler() ) {
            $this->logEvent(
                $actionId,
                'reschedule_limit_reached',
                'Attempts: ' . EWalletCoupon::SCHEDULER_MAX_RETRY_ATTEMPTS
                    . '. Reason: ' . $reason
                    . '. Manual processing is required',
                $coupon
            );

            /**
             * @since 3.33.0 place for escalation: administrator notification, order status change, etc.
             */
            return 0;
        }

        $delay = $coupon->getSchedulerRetryDelay();

        $newActionId = (int) as_schedule_single_action(
            time() + $delay,
            self::TARGET_HOOK,
            [ $couponCode ],
            EWalletCouponModule::E_WALLET_COUPON_SCHEDULER_GROUP
        );

        if ( $newActionId <= 0 ) {
            $this->logEvent(
                $actionId,
                'reschedule_failed',
                'The scheduler did not accept the action. Reason: ' . $reason,
                $coupon
            );
            return 0;
        }

        $attempt = $coupon->increaseSchedulerRetryCount();

        self::$couponCodes[ $newActionId ] = $couponCode;
        $this->forgetCouponCode( $actionId );

        $this->logEvent(
            $newActionId,
            'rescheduled',
            'Attempt ' . $attempt . ' of ' . EWalletCoupon::SCHEDULER_MAX_RETRY_ATTEMPTS
                . ', delay: ' . $delay . ' sec'
                . ', previous action ID ' . $actionId
                . '. Reason: ' . $reason,
            $coupon
        );

        return $newActionId;
    }

    /**
     * Recording an event in the coupon log.
     *
     * @param int                $actionId
     * @param string             $event      Short name of the event.
     * @param string             $message    Additional event details.
     * @param EWalletCoupon|null $coupon
     * @param string             $couponCode Coupon code if the coupon object is not available.
     */
    private function logEvent(
        int $actionId,
        string $event,
        string $message = '',
        $coupon = null,
        string $couponCode = ''
    ) {
        if ( $coupon instanceof EWalletCoupon ) {
            $couponCode = $coupon->get_code();
            $accountId  = $coupon->getAccountId();
        } else {
            $accountId = '';
        }

        $text = 'Scheduler action ID ' . $actionId . ', event: ' . $event;
        if ( '' !== $message ) {
            $text .= '. ' . $message;
        }

        $logger = $this->getLogger();
        $logger->log([
            'action_id'   => self::LOG_ACTION_ID,
            'account_id'  => $accountId,
            'coupon_code' => $couponCode,
            'message'     => $text,
        ]);
    }

    /**
     * Getting a task from storage Action Scheduler.
     *
     * @param int $actionId
     * @return ActionScheduler_Action|null
     */
    private function getAction( int $actionId )
    {
        if ( $actionId <= 0 ) {
            return null;
        }

        try {
            $action = ActionScheduler::store()->fetch_action( $actionId );
        } catch ( Throwable $e ) {
            return null;
        }

        if ( ! $action instanceof ActionScheduler_Action || $action instanceof ActionScheduler_NullAction ) {
            return null;
        }

        return $action;
    }

    /**
     * Check whether the task belongs to the target hook.
     *
     * @param ActionScheduler_Action|null $action
     * @return bool
     */
    private function isTargetAction( $action ): bool
    {
        if ( ! $action instanceof ActionScheduler_Action ) {
            return false;
        }

        return self::TARGET_HOOK === $action->get_hook();
    }

    /**
     * Receiving a coupon based on task arguments with memorization of the coupon code.
     *
     * @see EWalletCartHelper — the task is posed as follows `as_schedule_single_action( ..., [ $coupon->get_code() ], ... )`.
     *
     * @param int                         $actionId
     * @param ActionScheduler_Action|null $action
     * @return EWalletCoupon|null
     */
    private function getCouponFromAction( int $actionId, $action )
    {
        $couponCode = $this->getCouponCodeFromAction( $action );

        if ( '' === $couponCode ) {
            return null;
        }

        self::$couponCodes[ $actionId ] = $couponCode;

        return $this->getCoupon( $couponCode );
    }

    /**
     * Extracting the coupon code from the task arguments.
     *
     * @param ActionScheduler_Action|null $action
     * @return string
     */
    private function getCouponCodeFromAction( $action ): string
    {
        if ( ! $action instanceof ActionScheduler_Action ) {
            return '';
        }

        $args = $action->get_args();

        if ( ! is_array( $args ) || empty( $args ) ) {
            return '';
        }

        /**
         * Both options are supported: positional `[ $code ]` and named `[ 'coupon_code' => $code ]`.
         */
        $couponCode = $args['coupon_code'] ?? reset( $args );

        if ( ! is_string( $couponCode ) || '' === $couponCode ) {
            return '';
        }

        if ( ! EWalletCoupon::isEWalletCoupon( $couponCode ) ) {
            return '';
        }

        return $couponCode;
    }

    /**
     * Create a coupon object using its code.
     *
     * @param string $couponCode
     * @return EWalletCoupon|null
     */
    private function getCoupon( string $couponCode )
    {
        if ( '' === $couponCode ) {
            return null;
        }

        try {
            $coupon = new EWalletCoupon( $couponCode );
        } catch ( Throwable $e ) {
            return null;
        }

        /**
         * The coupon may have already been deleted, in which case the ID will be null.
         */
        if ( ! $coupon->get_id() ) {
            return null;
        }

        return $coupon;
    }

    /**
     * The coupon code remembered from previous stages of the task lifecycle.
     *
     * @param int $actionId
     * @return string
     */
    private function recallCouponCode( int $actionId ): string
    {
        return self::$couponCodes[ $actionId ] ?? '';
    }

    /**
     * Removing coupon code from cache.
     *
     * @param int $actionId
     */
    private function forgetCouponCode( int $actionId )
    {
        unset( self::$couponCodes[ $actionId ] );
    }

    /**
     * Casting the execution context to a string.
     *
     * @param mixed $context
     * @return string
     */
    private function prepareContext( $context ): string
    {
        return is_string( $context ) && '' !== $context ? $context : 'unknown';
    }

    /**
     * Casting the error object to a string.
     *
     * @param mixed $error
     * @return string
     */
    private function prepareErrorMessage( $error ): string
    {
        if ( $error instanceof Throwable ) {
            return $error->getMessage();
        }

        return is_string( $error ) && '' !== $error ? $error : 'Unknown error';
    }

    /**
     * Lazy logger initialization.
     *
     * @return MLMSoftCouponLogger
     */
    private function getLogger(): MLMSoftCouponLogger
    {
        if ( is_null( $this->logger ) ) {
            $this->logger = new MLMSoftCouponLogger();
        }

        return $this->logger;
    }
}

# --- EOF
