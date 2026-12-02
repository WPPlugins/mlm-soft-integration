<?php
declare(strict_types=1);
/**
 * File: MLMSoftWooSeparatorField.php
 *
 * Class MLMSoftWooSeparatorField
 *
 * @since 3.30.0
 */

namespace MLMSoft\integrations\woocommerce\models\registerField;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MLMSoftWooSeparatorField extends MLMSoftWooRegisterField
{
    //
    const FIELD_KIND = 'separator_field';
    //    
    protected string $kind = self::FIELD_KIND;
    protected string $separator_description;
    protected array $separator_fields;

    /**
     * Constructor.
     */
    public function __construct(array $attrs) 
    {
        parent::__construct($attrs);
        $this->separator_description = $attrs['separator_description'] ?? null;        
        $this->separator_fields = $attrs['separator_fields'] ?? [];
    }

    /**
     * 
     */    
    public function toArray(): array
    {
        $field = parent::toArray();
        $field['separator_description'] = $this->separator_description;
        $field['separator_fields'] = $this->separator_fields;
        
        return $field;
    }

}   // end class.

# --- EOF
