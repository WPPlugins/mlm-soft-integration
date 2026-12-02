<?php
/**
 * @since 3.15.10
 */
namespace MLMSoft\traits;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\integrations\woocommerce\WCIntegrationOptions;

trait ProductTrait
{
    /** @var string */
    protected $originType;

    public function getOriginType()
    {
        return $this->originType;
    }

    public function getVolumes()
    {
        $productVolumeFields = WCIntegrationOptions::getInstance()->volumeProductFields;
        $result = [];

        foreach ($productVolumeFields as $field) {
            $propertyAlias = $field['volumeProperty'];
            $value = $this->getVolume($propertyAlias);
            $result[$propertyAlias] = $value;
        }

        return $result;
    }
}

# --- EOF