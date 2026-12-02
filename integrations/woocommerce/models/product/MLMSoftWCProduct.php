<?php

namespace MLMSoft\integrations\woocommerce\models\product;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use WC_Product;
use MLMSoft\traits\ProductTrait;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\interfaces\MLMSoftProductInterface;

/**
 * @since 3.15.10
 */
class MLMSoftWCProduct extends WC_Product implements MLMSoftProductInterface
{
    use ProductTrait;

    /**
     * Constructor.
     */
    public function __construct( $product = 0 )
    {
        parent::__construct( $product );
        if ( $product instanceof WC_Product ) {
            $this->originType = $product->get_type();
        }
    }
    
    public function getVolume($alias)
    {
        $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $alias;
        return $this->get_meta($alias, true);
    }

    public static function getVolumeFromProduct($product, $alias)
    {
        $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $alias;
        return $product->get_meta($alias, true);
    }
}