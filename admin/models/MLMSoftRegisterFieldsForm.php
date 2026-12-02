<?php
declare(strict_types=1);
/**
 * File: MLMSoftRegisterFieldsForm.php
 *
 * Class MLMSoftRegisterFieldsForm
 *
 * @since 3.30.0
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\enums\RegisterFieldStatus;
use MLMSoft\integrations\woocommerce\enums\SponsorProfileField;
use MLMSoft\integrations\woocommerce\enums\SponsorDisplay;
use MLMSoft\integrations\woocommerce\modules\WooRegisterFieldsModule;

class MLMSoftRegisterFieldsForm
{
    /**
     * @var string
     */
    const REGISTER_FIELDS_SUPPORT_ENABLED = 'register_fields_support_enabled';

    /**
     * Constructor.
     */
    public function __construct(){}

    /**
     *
     */
    public function getParams(): array
    {
        return [];
    }

    /**
     *
     */
    public function getOptions(): array
    {
        $opts = WCIntegrationOptions::getInstance();
        return [
            'registerFieldsSupportEnabled' => $opts->registerFieldsSupportEnabled ?? true,
            'registerFields' => $this->getRegisterFields()
        ];
    }

    /**
     *
     */
    public function getRegisterFields(): array
    {
        $module = new WooRegisterFieldsModule();
        return $module->getOptionFields();
    }

    /**
     * @param array $request
     */
    public function saveFields($request): bool
    {
        /**
         * @since 3.49.4 Fix for missing `formFields`.
         */
        $fields = json_decode($request['formFields'] ?? '');

        if ( ! is_array($fields) ) {
            return false;
        }

        $enabledFormFields = [
            self::REGISTER_FIELDS_SUPPORT_ENABLED => ''
        ];

        foreach( $enabledFormFields as $enabledFormField => $value ) {

            foreach( $fields as $field ) {
                if ( $field->name === $enabledFormField ) {
                    $value = is_string($field->value) ? trim($field->value) : $field->value;
                    if ( $field->type == 'checkbox' ) {
                        $value = $field->checked;
                    }
                    $enabledFormFields[$enabledFormField] = sanitize_text_field($value);
                }
            }

        }

        $registerFields = $this->handleFields($fields);

        WCIntegrationOptions::getInstance()->__set(
            'registerFields',
            $registerFields
        );

        /**
         * @since 3.32.1 Type casting for option.
         */
        if ( isset($enabledFormFields[self::REGISTER_FIELDS_SUPPORT_ENABLED]) ) {
            WCIntegrationOptions::getInstance()->__set(
                'registerFieldsSupportEnabled',
                (bool) $enabledFormFields[self::REGISTER_FIELDS_SUPPORT_ENABLED]
            );
        }

        return true;
    }

    /**
     *
     */
    protected function handleFields(array $fields): array
    {
        $registerFields = [];
        foreach( $fields as $field ) {
            if ( isset($field->dataSet, $field->dataSet->registerField) ) {
                if ( ! isset($registerFields[ $field->dataSet->registerField ]) && $field->dataSet->registerFieldType == 'status' ) {
                    $registerFields[$field->dataSet->registerField] = [];
                    $registerFields[$field->dataSet->registerField]['id'] = $field->dataSet->registerField;
                }
            }
        }

        $types = [
            'status',
            'label',
            'attribute',
            'sponsor_profile_field',
            'country_flag', // @since 3.45.0
            'sponsor_display' // @since 3.48.0
        ];

        foreach( $types as $type ) {
            foreach( $fields as $field ) {
                if ( isset($field->dataSet, $field->dataSet->registerFieldType) ) {
                    if ($type == $field->dataSet->registerFieldType) {
                        switch ($type) {
                            case 'country_flag':
                                /**
                                 * @since 3.45.0
                                 */
                                if ( isset($field->dataSet, $field->dataSet->registerFieldProp) ) {
                                    switch ($field->dataSet->registerFieldProp) {
                                        case 'enabled':
                                            $registerFields[ $field->dataSet->registerField ]['country_flag']['enabled'] = $field->checked;
                                            break;
                                        case 'country_list':
                                            $registerFields[ $field->dataSet->registerField ]['country_flag']['country_list'] = $field->value;
                                            break;
                                    }
                                }
                                break;
                            case 'label':
                                $registerFields[ $field->dataSet->registerField ]['label'] = $field->value ?? '';
                                break;
                            case 'status':
                                /**
                                 * External and External & Required are allowed for `billing_phone` only.
                                 * @since 3.48.2
                                 */
                                if ( RegisterFieldStatus::isExternal((string) $field->value) && $field->dataSet->registerField != WCIntegration::BILLING_PHONE_FIELD_NAME ) {
                                    $field->value = RegisterFieldStatus::DISABLED;
                                }
                                $value = false;
                                 if ( $field->value == RegisterFieldStatus::REQUIRED || $field->value == RegisterFieldStatus::EXTERNAL_REQUIRED ) {
                                    $value = true;
                                }
                                $registerFields[ $field->dataSet->registerField ]['required'] = $value;
                                $registerFields[ $field->dataSet->registerField ]['status']   = $field->value;
                                break;
                            case 'attribute':
                                // [type] => checkbox
                                if ( isset($field->dataSet->registerFieldAttribute) ) {
                                    $value = false;
                                    if ( $field->checked == '1' || $field->checked == 1 ) {
                                        $value = true;
                                    }
                                    $registerFields[ $field->dataSet->registerField ]['attribute'][ $field->dataSet->registerFieldAttribute ] = $value;
                                }
                                break;
                            case 'sponsor_profile_field':
                                $value = $field->value ?? SponsorProfileField::ID;
                                $registerFields[ $field->dataSet->registerField ][$type] = $value;
                                if ( $value == SponsorProfileField::ID ) {
                                    $registerFields[ $field->dataSet->registerField ]['id'] = WCIntegration::SPONSOR_ID_FIELD_NAME;
                                } else {
                                    $registerFields[ $field->dataSet->registerField ]['id'] = WCIntegration::SPONSOR_REF_CODE_FIELD_NAME;
                                }
                                break;
                            case 'sponsor_display':
                                /**
                                 * @since 3.48.0
                                 */
                                $value = in_array($field->value, SponsorDisplay::values(), true) ? $field->value : SponsorDisplay::DISABLED;
                                $registerFields[ $field->dataSet->registerField ][$type] = $value;
                                break;
                            default:
                                $registerFields[ $field->dataSet->registerField ][$type] = $field->value ?? '';
                        }
                    }
                }
            }
        }

        return $registerFields;
    }

}   // end class.

# --- EOF
