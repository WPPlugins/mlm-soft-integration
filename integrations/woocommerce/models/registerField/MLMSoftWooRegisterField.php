<?php
declare(strict_types=1);
/**
 * File: MLMSoftWooRegisterField.php
 *
 * Class MLMSoftWooRegisterField
 *
 * @since 3.30.0
 */

namespace MLMSoft\integrations\woocommerce\models\registerField;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MLMSoftWooRegisterField
{
    //
    const FIELD_KIND = 'register_field';
    //        
    protected string $_field_name;
    protected string $_additional_meta_key;
    protected string $_type;
    protected string $_label;
    protected string $_placeholder;
    protected bool $_required;
    //
    protected string $id;
    protected bool $enabled;
    protected string $label;
    protected array $attribute;
    protected string|null $sponsor_profile_field;
    protected array|null $sponsor_profile_fields;
    /**
     * @since 3.48.0
     */
    protected string|null $sponsor_display;
    /**
     * @since 3.45.0
     */
    protected array|null $country_flag;
    /**
     * @since 3.48.2
     */
    protected bool|null $external;

    /**
     * Standard WordPress props that must be present in `$attrs`.
     *
     * @since 3.45.0
     */
    const REQUIRED_STANDARD_PROPS = [
        '_field_name',
        '_additional_meta_key',
        '_type',
        '_label',
        // '_placeholder',
        '_required',
    ];

    /**
     * Constructor.
     * 
     * Of course, we could use inheritance and create a child class for each field.
     * But now we're set here all sorts of properties of the fields.
     */
    public function __construct(array $attrs) 
    {
        /**
         * @since 3.45.0
         */
        $this->checkRequiredStandardProps($attrs);

        /**
         * Standard WordPress props.
         */
        $this->_field_name         = $attrs['_field_name'] ?? '_default_field_name';
        $this->_additional_meta_key = $attrs['_additional_meta_key'] ?? '';
        $this->_type        = $attrs['_type'] ?? '';
        $this->_label       = $attrs['_label'] ?? '';
        $this->_placeholder = $attrs['_placeholder'] ?? '';
        $this->_required    = $attrs['_required'] ?? false;
        
        /**
         * Custom props.
         */
        $this->id           = $attrs['id'] ?? 'default_field_id';
        $this->enabled      = $attrs['enabled'] ?? false;
        $this->label        = $attrs['label'] ?? '';
        $this->attribute    = $attrs['attribute'] ?? [];
        $this->sponsor_profile_field  = $attrs['sponsor_profile_field'] ?? null;
        $this->sponsor_profile_fields = $attrs['sponsor_profile_fields'] ?? null;
        /**
         * @since 3.48.0
         */
        $this->sponsor_display = $attrs['sponsor_display'] ?? null;
        /**
         * @since 3.45.0
         */
        $this->country_flag = $attrs['country_flag'] ?? null;
        /**
         * @since 3.48.2
         */
        $this->external = $attrs['external'] ?? null;
    }

    /**
     * Check that all required Standard WordPress props are present in `$attrs`.
     *
     * @since 3.45.0
     */
    protected function checkRequiredStandardProps(array $attrs): void
    {
        $missing = array_diff(static::REQUIRED_STANDARD_PROPS, array_keys($attrs));

        if ( ! empty($missing) ) {
            $this->logMissingProps($missing, $attrs);
        }
    }

    /**
     * Log a warning about missing props to debug.log.
     *
     * @since 3.45.0
     */
    protected function logMissingProps(array $missing, array $attrs): void
    {
        if ( ! defined('WP_DEBUG') || ! WP_DEBUG ) {
            return;
        }

        $fieldName = $attrs['_field_name'] ?? $attrs['id'] ?? 'unknown';

        error_log(
            sprintf(
                'MLM Soft Warning: %s for field "%s" is missing required props: %s',
                static::class,
                $fieldName,
                implode(', ', $missing)
            )
        );
    }

    /**
     * 
     */
    public function getKind(): string
    {
        return static::FIELD_KIND;
    }

    /**
     * 
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * 
     */
    public function getFieldName(): string
    {
        return $this->_field_name;
    }

    /**
     * 
     */
    public function getAdditionalMetaKey(): string
    {
        return $this->_additional_meta_key;
    }

    /**
     * 
     */
    public function getType(): string
    {
        return $this->_type;
    }

    /**
     * 
     */    
    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * 
     */
    public function isRequired(): bool
    {
        return $this->_required;
    }

    /**
     * 
     */    
    public function toArray(): array
    {
        /**
         * First of all, set the general properties of the field.
         * @since 3.45.0
         */
        $field = [
            '_field_name'          => $this->_field_name,
            '_additional_meta_key' => $this->_additional_meta_key,
            '_type'                => $this->_type,
            '_label'               => $this->_label,
            '_placeholder'         => $this->_placeholder,
            '_required'            => $this->_required,
            //
            'kind'         => static::FIELD_KIND,
            'id'           => $this->id,
            'enabled'      => $this->enabled,
            'label'        => $this->label
        ];

        /**
         * Let's set additional props.
         */
        if ( ! is_null($this->sponsor_profile_field) ) {
            $field['sponsor_profile_field']  = $this->sponsor_profile_field;
            $field['sponsor_profile_fields'] = $this->sponsor_profile_fields;
            $field['sponsor_display']        = $this->sponsor_display; // @since 3.48.0
        }

        /**
         * Let's set additional `attribute` prop.
         */
        if ( ! empty($this->attribute) ) {

            /**
             * Convert array
             *  [attribute] => Array
             *      (
             *          [readonly] => Array
             *              (
             *                  [label] => Sponsor ID field readonly attribute
             *                  [enabled] => 1
             *              )
             *
             *      )
             * to
             *   [readonly_label] => Sponsor ID field readonly attribute
             *   [readonly_enabled] => 1
             */
            foreach( $this->attribute as $key=>$attributes ) {
                foreach( $attributes as $attribute_key=>$attribute_value ) {
                    $field[$key.'_'.$attribute_key] = $attribute_value;
                }
            }
        }
        
        /**
         * Let's set `country_flag` prop.
         * 
         * @since 3.45.0
         */
        if ( ! is_null($this->country_flag) ) {
            $field['country_flag']  = $this->country_flag;
        }

        /**
         * Let's set `external` prop.
         *
         * @since 3.48.2
         */
        if ( ! is_null($this->external) ) {
            $field['external'] = $this->external;
        }

        return $field;
    }

}   // end class.

# --- EOF
