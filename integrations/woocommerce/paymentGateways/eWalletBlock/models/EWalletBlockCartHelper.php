<?php
declare(strict_types=1);

/**
 * File: EWalletBlockCartHelper.php
 *
 * Class EWalletBlockCartHelper
 *
 * @since 3.12.0
 */

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\traits\SingletonTrait;

class EWalletBlockCartHelper
{
    use SingletonTrait;

    /**
     * Constructor.
     */
    public function __construct() {}

    /**
     * @since 3.12.0
     */
    public static function has_block_in_checkout(): bool
    {
        $has_block_in_checkout = \WC_Blocks_Utils::has_block_in_page( wc_get_page_id('checkout'), 'woocommerce/checkout' );

        if ( is_null($has_block_in_checkout) ) {
            $has_block_in_checkout = false;
        }

        return $has_block_in_checkout;
    }

}

# --- EOF
