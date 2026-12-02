<?php
/**
 * File: MLMSoftCouponLogEntry.php
 *
 * Class MLMSoftCouponLogEntry
 *
 * @since 3.24.0
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MLMSoftCouponLogEntry
{
    /**
     * ID for log entry.
     *
     * @var int $log_id
     */
    protected $log_id;

    /**
     * Action's ID for log entry.
     *
     * @var int $action_id
     */
    protected $action_id = '';

    /**
     * Log entry's coupon code.
     *
     * @var string $coupon_code
     */
    protected $coupon_code = '';

    /**
     * Log entry's accound id.
     *
     * @var int $account_id
     */
    protected $account_id;

    /**
     * Log entry's message.
     *
     * @var string $message
     */
    protected $message = '';

    /**
     * Log entry's date GMT.
     *
     * @var string
     */
    protected $log_date_gmt;

    /**
     * Log entry's local date.
     *
     * @var string
     */
    protected $log_date_local;

    /**
     * Constructor
     */
    public function __construct( object $entry )
    {
        $log_id = '';
        if ( ! empty( $entry->log_id ) ) {
            $log_id = $entry->log_id;
        }
        $this->log_id = $log_id;

        $action_id = '';
        if ( ! empty( $entry->action_id ) ) {
            $action_id = $entry->action_id;
        }        
        $this->action_id = $action_id;

        $coupon_code = '';
        if ( ! empty( $entry->coupon_code ) ) {
            $coupon_code = $entry->coupon_code;
        }
        $this->coupon_code = $coupon_code;

        $account_id = '';
        if ( ! empty( $entry->account_id ) ) {
            $account_id = $entry->account_id;
        }
        $this->account_id = $account_id;

        $message = '';
        if ( ! empty( $entry->message ) ) {
            $message = $entry->message;
        }
        $this->message = empty($message) ? ' — ' : $message;

        $log_date_gmt = '';
        if ( ! empty( $entry->log_date_gmt ) ) {
            $log_date_gmt = $entry->log_date_gmt;
        }
        $this->log_date_gmt = $log_date_gmt;        

        $log_date_local = '';
        if ( ! empty( $entry->log_date_local ) ) {
            $log_date_local = $entry->log_date_local;
        }
        $this->log_date_local = $log_date_local;
    }

    /**
     * Get ID of log entry.
     */
    public function get_log_id() {
        return $this->log_id;
    }

    /**
     * Get action ID of log entry.
     */
    public function get_action_id() {
        return $this->action_id;
    }

    /**
     * Get account ID of log entry.
     */
    public function get_account_id() {
        return $this->account_id;
    }

    /**
     * Get log entry message.
     */
    public function get_message() {
        return $this->message;
    }

    /**
     * Get log entry excerpt of message.
     */
    public function get_excerpt( int | null $excerptLength = 40 ) {
        if ( is_null($excerptLength) || (int) $excerptLength < 1 ) {
            return $this->get_message();
        }
        return mb_substr($this->message, 0, $excerptLength);
    }

    /**
     * Returns the date when this log entry was created.
     *
     * @return string
     */
    public function get_date_gmt() {
        return $this->log_date_gmt;
    }

    /**
     * Returns the date when this log entry was created.
     *
     * @return string
     */
    public function get_date_local() {
        return $this->log_date_local;
    }    

}   // end class.

# --- EOF
