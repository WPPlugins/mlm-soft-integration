<?php declare(strict_types=1); 
/**
 * File: MLMSoftCouponLogger.php
 *
 * Class MLMSoftCouponLogger
 *
 * @since 3.24.0
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\logger\MLMSoftLogger;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLoggerSchema;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogEntry;

class MLMSoftCouponLogger extends MLMSoftLogger
{
    /**
     * @since 3.26.0
     * @var string
     */
    const CREATE = 'coupon_create';

    /**
     * @var string
     */
    const CREATED = 'coupon_created';

    /**
     * @var string
     */
    const APPLIED_SUCCESS = 'coupon_applied';

    /**
     * @var string
     */
    const APPLIED_ERROR = 'coupon_applied_error';

    /**
     * @var string
     */
    const PAID = 'coupon_paid';

    /**
     * @var string
     */
    const ATTACHED = 'coupon_attached';
 
    /**
     * @var string
     */    
    const BONUSES_RESERVED = 'coupon_bonuses_reserved';

    /**
     * @since 3.26.0 Fixed typo.
     * @var string 
     */
    const CANCEL = 'coupon_cancel';

    /**
     * @var string
     */
    const CANCELLED = 'coupon_cancelled';

    /**
     * @var string
     */
    const EXPIRED = 'coupon_expired';

    /**
     * A coupon was refused: presented by another account, or its amount exceeded the maximum
     * payable percentage for the order being placed.
     *
     * @see MLM-4262
     * @since 3.32.0
     * @var string
     */
    const REJECTED = 'coupon_rejected';

    /**
     * A coupon code with no coupon behind it any more, or a coupon that carries neither a wallet
     * id nor an amount: a write was refused, or the bonuses reservation was released locally
     * because there was nothing to return.
     *
     * @see MLM-4382
     * @since 3.35.3
     * @var string
     */
    const INCOMPLETE = 'coupon_incomplete';

    /**
     * An email notification about a coupon cancellation attempt was sent (or failed to send).
     *
     * @see EWalletCoupon::emailNotification()
     * @since 3.48.0
     * @var string
     */
    const EMAIL_NOTIFICATION = 'coupon_email_notification';

    /**
     * Construct.
     */
    public function __construct()
    {
        $this->init();
    }

    /**
     * Add a record to an action log.
     *
     * @param array $params
     */
    public function log( array $params = [] ): int
    {
        $default_params = [
            'action_id'   => '',
            'coupon_code' => '',
            'account_id'  => '',
            'message'     => '',
            'date'        => '',
        ];

        $params = wp_parse_args($params, $default_params);

        [
            'action_id'       => $action_id,
            'coupon_code'     => $coupon_code,
            'account_id'      => $account_id,
            'message'         => $message,
            'date'            => $date
        ] = $params;

        if ( empty( $date ) ) {
            $date = as_get_datetime_object();
        } else {
            $date = clone $date;
        }
       
        $date_gmt = $date->format('Y-m-d H:i:s');

        /**
         * @see woocommerce\packages\action-scheduler\classes\abstracts\ActionScheduler_TimezoneHelper.php
         */
        \ActionScheduler_TimezoneHelper::set_local_timezone( $date );
        $date_local = $date->format('Y-m-d H:i:s');
        
        /** @var \wpdb $wpdb */ //phpcs:ignore Generic.Commenting.DocComment.MissingShort
        global $wpdb;
        $wpdb->insert(
            $wpdb->msi_ewallet_coupons_logs,
            array(
                'action_id'      => $action_id,
                'coupon_code'    => $coupon_code,
                'account_id'     => $account_id,
                'message'        => $message,
                'log_date_gmt'   => $date_gmt,
                'log_date_local' => $date_local,
            ),
            array( 
                '%s',   // $action_id,
                '%s',   // $coupon_code
                '%d',   // $account_id
                '%s',   // $message
                '%s',   // $date_gmt
                '%s'    // $date_local
            )
        );

        return $wpdb->insert_id;
    }

    /**
     * Initialize the data store.
     *
     * @codeCoverageIgnore
     */
    public function init(): void
    {
        $tableMaker = new MLMSoftCouponLoggerSchema();
        $tableMaker->registerTables();

        parent::init();
    }

    /**
     * Retrieve an action's log entries from the database.
     *
     * @param string $couponCode Coupon code.
     *
     * @return MLMSoftCouponLogEntry[]
     */
    public function getCouponLogs( string $couponCode = '' )
    {
        if ( '' == $couponCode ) {
            return [];
        }

		/** @var \wpdb $wpdb */ //phpcs:ignore Generic.Commenting.DocComment.MissingShort
		global $wpdb;

		$records = $wpdb->get_results( 
            $wpdb->prepare( 
                "SELECT * FROM {$wpdb->msi_ewallet_coupons_logs} WHERE coupon_code=%s",
                $couponCode
            ) 
        );

		return array_map( 
            array($this, 'createEntryFromDbRecord'),
            $records 
        );
    }   

    /**
     * Create an action log entry from a database record.
     *
     * @param object $record Log entry database record object.
     *
     * @return MLMSoftCouponLogEntry
     */
    private function createEntryFromDbRecord( $record ): MLMSoftCouponLogEntry
    {
        if ( empty( $record ) ) {
            return new MLMSoftCouponNullLogEntry(null);
        }

        return new MLMSoftCouponLogEntry($record);
    }

}   // end class.

# --- EOF
