<?php
/**
 * File: MLMSoftCouponLoggerSchema.php
 *
 * Class MLMSoftCouponLoggerSchema
 *
 * @since 3.24.0
 * 
 * Creates a custom table for storing action logs.
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\logger\MLMSoftLoggerAbstractSchema;

class MLMSoftCouponLoggerSchema extends MLMSoftLoggerAbstractSchema
{
    /**
     * 
     */
    const LOG_TABLE = 'msi_ewallet_coupons_logs';

    /**
     * Schema version.
     *
     * @var int
     */
    protected $schema_version = 1;

    /**
     * Construct.
     */
    public function __construct()
    {
        $this->tables = array(
            self::LOG_TABLE,
        );
    }

    /**
     * Get table definition.
     *
     * @param string $table Table name.
     */
    protected function getTableDefinition( $table ): string
    {
        global $wpdb;
        $table_name      = $wpdb->$table;
        $charset_collate = $wpdb->get_charset_collate();
        switch ( $table ) {
            case self::LOG_TABLE:
                $default_date = self::DEFAULT_DATE;
                return "CREATE TABLE $table_name (
                        log_id bigint(20) unsigned NOT NULL auto_increment,
                        action_id varchar(40) NOT NULL,
                        account_id bigint(20) unsigned NOT NULL,
                        coupon_code text NOT NULL,
                        message text NOT NULL,
                        log_date_gmt datetime NULL default '{$default_date}',
                        log_date_local datetime NULL default '{$default_date}',
                        PRIMARY KEY  (log_id),
                        KEY action_id (action_id),
                        KEY log_date_gmt (log_date_gmt)
                        ) $charset_collate";

            default:
                return '';
        }
    }

} // end class.

# --- EOF
