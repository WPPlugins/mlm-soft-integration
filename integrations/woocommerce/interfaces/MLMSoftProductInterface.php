<?php
/**
 * @since 3.15.10
 */
namespace MLMSoft\integrations\woocommerce\interfaces;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

interface MLMSoftProductInterface
{
    public function getVolume($alias);
    public static function getVolumeFromProduct($product, $alias);
}

# --- EOF