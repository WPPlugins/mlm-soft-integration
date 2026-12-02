<?php
/**
 * @since 3.15.10
 */

namespace MLMSoft\integrations\woocommerce\models\product;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use WC_Product;
use WC_Product_Variation;
use MLMSoft\traits\ProductTrait;
use MLMSoft\integrations\woocommerce\interfaces\MLMSoftProductInterface;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\models\product\MLMSoftWCProduct;
use Automattic\WooCommerce\Enums\ProductType;

class MLMSoftWCProductVariation extends WC_Product_Variation implements MLMSoftProductInterface
{
    use ProductTrait;

    protected $parentProduct;

    /**
     * Constructor.
     */
    public function __construct( $product = 0 )
    {
        parent::__construct( $product );
        $this->originType = ProductType::VARIATION;
    }

    public function getVolume($alias)
    {
        $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $alias;
        if ( is_null($this->parentProduct) ) {
            $this->parentProduct = new MLMSoftWCProduct( $this->get_parent_id() );
        }
        return $this->parentProduct->get_meta($alias, true);
    }

    public static function getVolumeFromProduct($product, $alias)
    {
        $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $alias;
        $parentProduct = new WC_Product( $product->get_parent_id() );
        return $parentProduct->get_meta($alias, true);
    }
}

# --- EOF