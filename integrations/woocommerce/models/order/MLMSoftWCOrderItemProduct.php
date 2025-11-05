<?php
/**
 * File: MLMSoftWCOrderItemProduct.php
 * 
 * @since 3.14.0
 */
namespace MLMSoft\integrations\woocommerce\models\order;

use WC_Order_Item_Product;

class MLMSoftWCOrderItemProduct extends WC_Order_Item_Product
{
    /**
     * 
     */
    public const META_PREFIX = '_msi_';

    /**
     * Metadata.
     *
     * @var array
     */
    protected $metaData;

    /**
     * Constructor.
     */
    public function __construct($id)
    {
        parent::__construct($id);
        if ( is_null($this->metaData) ) {
            $this->setMetaData();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Setters
    |--------------------------------------------------------------------------
    */

    /**
     * 
     */
    public function setVolumeProductFields($volumeProductFields = []): void
    {
        if ( empty($volumeProductFields) ) {
            return;
        }

        foreach( $volumeProductFields as $key=>$value) {
            wc_update_order_item_meta( 
                $this->get_id(), 
                self::META_PREFIX.$key, 
                $value
            );
        }
    }

    /**
     * 
     */
    protected function setMetaData(): void
    {
        $metaData = $this->get_meta_data();
        foreach( $metaData as $meta) {
            $data = $meta->get_data();
            if ( 0 === strpos($data['key'], self::META_PREFIX) ) {
                $this->metaData[ str_replace(self::META_PREFIX, '', $data['key']) ] = $data['value'];
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Getters
    |--------------------------------------------------------------------------
    */

    /**
     * Returns the value of meta data.
     *
     * @param string $key Key to get.
     * @return mixed Property value or NULL if it does not exists.
     */
    public function getMeta($key = ''): mixed
    {
        if ( is_null($this->metaData) ) {
            return null;
        }
        if ( array_key_exists( $key, $this->metaData ) ) {
            return $this->metaData[ $key ];
        }
        return null;
    }

    /**
     * Gets meta data.
     */
    public function getMetaData(): array | null
    {
        return $this->metaData;
    }

    /**
     * Gets the item CV/PV.
     */
    public function getPV(): float | null
    {
        $pv = $this->getMeta('PV');
        if ( is_null($pv) ) {
            return null;
        }
        return floatval( $pv );
    }

    /**
     * Gets the item CV/PV.
     */
    public function getCV(): float | null
    {
        return $this->getPV();
    }

    /**
     * Gets the item total CV/PV.
     */
    public function getPVTotal(): float | null
    {
        $pv = $this->getPV();
        if ( is_null($pv) ) {
            return null;
        }
        return $pv * $this->get_quantity();
    }

    /**
     * Gets the item total CV/PV.
     */
    public function getCVTotal(): float | null
    {
        return $this->getPVTotal();
    }

}

# --- EOF