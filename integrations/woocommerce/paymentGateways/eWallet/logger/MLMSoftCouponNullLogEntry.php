<?php
/**
 * File: MLMSoftCouponNullLogEntry.php
 *
 * Class MLMSoftCouponNullLogEntry
 *
 * @since 3.24.0
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogEntry;

class MLMSoftCouponNullLogEntry extends MLMSoftCouponLogEntry
{
    /**
     * Constructor
     */
    public function __construct( object $entry = null ) {
        // nothing to see here.
    }

}   // end class.

# --- EOF
