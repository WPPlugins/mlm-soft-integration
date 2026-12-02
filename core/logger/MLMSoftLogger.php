<?php
/**
 * File: MLMSoftLogger.php
 *
 * Class MLMSoftLogger
 *
 * @since 3.24.0
 */

namespace MLMSoft\core\logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

abstract class MLMSoftLogger
{
	/**
	 * Instance.
	 *
	 * @var null|self
	 */
	private static $logger = null;

    /**
     * Get instance.
     *
     * @return MLMSoftLogger
     */
    public static function instance( string $class = '' )
    {
        if ( empty( self::$logger ) ) {
            self::$logger = new $class();
        }
        return self::$logger;
    }

    /**
     * Create log entry.
     *
     * @param array $params
     *
     * @return int The log entry ID
     */
    abstract public function log( array $params = [] );

    /**
     * Get action's log entry.
     *
     * @param string $entry_id Entry ID.
     *
     * return
     */
    // abstract public function get_entry( $entry_id );

    /**
     * Get action's logs.
     *
     * @param string $action_id Action ID.
     *
     * @return array
     */
    // abstract public function get_logs( $action_id );

    /**
     * Initialize.
     */
    public function init(){}

}   // end class.

# --- EOF
