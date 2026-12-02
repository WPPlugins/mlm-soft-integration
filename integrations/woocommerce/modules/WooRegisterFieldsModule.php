<?php
declare(strict_types=1);
/**
 * File: WooRegisterFieldsModule.php
 *
 * Class WooRegisterFieldsModule
 *
 * @since 3.30.0
 */

namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftReferral;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\enums\RegisterFieldStatus;
use MLMSoft\integrations\woocommerce\enums\SponsorProfileField;
use MLMSoft\integrations\woocommerce\enums\SponsorDisplay;
use MLMSoft\integrations\woocommerce\models\registerField\MLMSoftWooRegisterField;
use MLMSoft\integrations\woocommerce\models\registerField\MLMSoftWooSeparatorField;
use MLMSoft\integrations\woocommerce\models\registerField\MLMSoftWooRegisterFieldCollection;
use MLMSoft\integrations\woocommerce\modules\WooBillingPhoneFieldModule;

class WooRegisterFieldsModule
{
    /**
     * @var MLMSoftWooRegisterFieldCollection|null
     * @since 3.50.1 Null until the first getCollection().
     */
    protected $collection;

    /**
     * @var array
     */
    protected $registerFieldsOpt;

    /**
     * Constructor.
     *
     * @since 3.50.1 Builds nothing: the field collection (getRegisterFields(), it translates the field labels)
     *   is built on first use by getCollection(). Creating the module before `init` then no longer triggers the WordPress
     *   6.7+ notice "_load_textdomain_just_in_time was called incorrectly" for `mlmsoft-integration`.
     */
    public function __construct()
    {
    }

    /**
     * The register fields collection, built once on first use.
     *
     * @since 3.50.1
     *
     * @return MLMSoftWooRegisterFieldCollection
     */
    protected function getCollection(): MLMSoftWooRegisterFieldCollection
    {
        if ( is_null($this->collection) ) {
            $this->collection = new MLMSoftWooRegisterFieldCollection($this->getRegisterFields());
        }
        return $this->collection;
    }

    /**
     *
     */
    public function getRegisterFieldsOption(): array
    {
        if ( is_null($this->registerFieldsOpt) ) {
            $this->registerFieldsOpt = WCIntegrationOptions::getInstance()->registerFields;
        }

        if ( empty($this->registerFieldsOpt) ) {
            /**
             * If option is empty then return empty array.
             */
            return [];
        }

        return $this->registerFieldsOpt;
    }

    /**
     * Get an array of fields for output on the my-account and checkout registration pages.
     *
     * @since 3.30.0
     */
    public function getAccountFields(string $fieldSection = 'all'): array
    {
        /**
         * Example of array:
         * Array
         *   (
         *       [type] => number
         *       [label] => Sponsor ID
         *       [required] => 1
         *       [placeholder] => Sponsor ID
         *       [field_name] => wc_integration_sponsor_id
         *       [class] => Array
         *           (
         *               [0] => form-row-wide
         *           )
         *   )
         *
         */

        $fields = $this->getOptionFields();

        $accountFields = [];
        $splitKey = '';

        foreach( $fields as $id=>$field ) {
            if ( isset($field['enabled']) && $field['enabled'] ) {
                $accountFields[$id] = [];
                foreach( $field as $key=>$value ) {
                    if ( strpos($key, '_') === 0 ) {
                        $accountFields[$id][ substr($key, 1) ] = $value;
                    }
                }

                /**
                 * Split option array by the separator key.
                 */
                if ( isset($field['kind']) && $field['kind'] === MLMSoftWooSeparatorField::FIELD_KIND ) {
                    $splitKey = $field['id'];
                }
            }
        }

        $keys = array_keys($accountFields);
        $index = array_search($splitKey, $keys, true);

        if ($index === false) {
            // Do nothing.
        } else {
            $beforeKeys = array_slice($keys, 0, $index);
            $afterKeys  = array_slice($keys, $index + 1);

            if ( 'top' == $fieldSection ) {
                $accountFields = array_intersect_key($accountFields, array_flip($beforeKeys));
            } else if ( 'bottom' == $fieldSection ) {
                $accountFields  = array_intersect_key($accountFields, array_flip($afterKeys));
            } else {
                /**
                 * Remove separator field.
                 */
                unset($accountFields[$splitKey]);
            }
        }

        if ( ! empty($accountFields) ) {
            /**
             * Set prop `label` from saved field property.
             * Set prop `custom_attributes` from saved field property.
             */
            foreach( $accountFields as $key=>$accountField ) {

                /**
                 * @since 3.30.0 @todo $accountFields[$key]['label'] = $fields[$key]['label'].'(new)';
                 */
                $accountFields[$key]['label'] = $fields[$key]['label'];
                $customAttributes = ['data-msi-field-kind' => $fields[$key]['kind']];

                if ( isset( $fields[$key]['readonly_enabled'] ) &&  (bool) $fields[$key]['readonly_enabled'] ) {
                    $customAttributes = array_merge(
                        $customAttributes,
                        ['readonly' => 'readonly']
                    );
                }
                $accountFields[$key]['custom_attributes'] = $customAttributes;
            }
        }

        return $accountFields;
    }

    /**
     * Sponsor info shown under the sponsor field when the sponsor came from the referral,
     * according to the `sponsor_display` setting of the field: Full name / ID + Full name.
     *
     * Empty string if the setting is Disabled or was never saved (keeps the form as it was before 3.48.0).
     *
     * @since 3.48.0
     */
    public function getSponsorDescription(MLMSoftReferral $referral): string
    {
        $field   = $this->getOptionField(WCIntegration::SPONSOR_ID_FIELD_NAME);
        $display = $field['sponsor_display'] ?? null;

        if ( ! in_array($display, SponsorDisplay::values(), true) || SponsorDisplay::DISABLED === $display ) {
            return '';
        }

        $id       = (string) $referral->getAccountField('id', '');
        $fullName = trim(preg_replace('/\s+/u', ' ', (string) $referral->getFullName()));

        switch ( $display ) {
            case SponsorDisplay::FULL_NAME:
                $parts = [$fullName !== '' ? $fullName : $id];
                break;
            default:
                $parts = [$id, $fullName];
        }

        $sponsor = implode(' — ', array_filter($parts, fn($part) => $part !== ''));

        if ( '' === $sponsor ) {
            return '';
        }

        return MLMSoftPlugin::translate('Sponsor: {{sponsor}}', ['sponsor' => esc_html($sponsor)]);
    }

    /**
     * @since 3.45.0
     */
    public function getOptionField(string $field = ''): array|null
    {
        if ( empty($field) ) {
            return null;
        }
        
        $fields = $this->getOptionFields();

        return $fields[$field] ?? null;
    }    

    /**
     *
     */
    public function getOptionFields(): array
    {
        /**
         * @since 3.50.1 Lazy collection.
         */
        return $this->getCollection()->getFieldsAsArray(
            $this->getRegisterFieldsOption()
        );
    }

    /**
     * Adding a new field: use `billing_middle_name` field as an example.
     */
    public function getRegisterFields(): array
    {
        $registerFields = $this->getRegisterFieldsOption();
        $fields = [];

        /**
         * Field: billing_first_name
         */
        $enabled = false;
        $savedValues = [];        
        if ( ! empty($registerFields) && isset($registerFields['billing_first_name']) ) {
            $savedValues = $registerFields['billing_first_name'];
            $enabled = $savedValues['status'] === RegisterFieldStatus::DISABLED ? false : true;
        }
        $fields['firstName'] = new MLMSoftWooRegisterField(
            [
                '_field_name'          => 'billing_first_name',
                '_additional_meta_key' => 'first_name',
                '_type'                => 'text',
                '_label'               => 'First name',
                '_required'            => isset( $savedValues['required'] ) ? (bool) $savedValues['required'] : false,
                //
                'id'           => 'billing_first_name',  // need for itemsAdapter in registerFieldsSlice
                'enabled'      => $enabled,
                'label'        => $savedValues['label'] ?? 'First name'
            ]
        );

        /**
         * Field: billing_last_name
         */
        $enabled = false;
        $savedValues = [];        
        if ( ! empty($registerFields) && isset($registerFields['billing_last_name']) ) {
            $savedValues = $registerFields['billing_last_name'];
            $enabled = $savedValues['status'] === RegisterFieldStatus::DISABLED ? false : true;
        }
        $fields['lastName'] = new MLMSoftWooRegisterField(
            [
                '_field_name'          => 'billing_last_name',
                '_additional_meta_key' => 'last_name',
                '_type'                => 'text',
                '_label'               => 'Last name',
                '_required'            => isset( $savedValues['required'] ) ? (bool) $savedValues['required'] : false,
                //
                'id'           => 'billing_last_name',  // need for itemsAdapter in registerFieldsSlice
                'enabled'      => $enabled,
                'label'        => $savedValues['label'] ?? 'Last name'
            ]
        );

        /**
         * Field: billing_middle_name as an example of adding new field.
         *
         * @since 3.45.0
         */
        // $enabled = false;
        // $savedValues = [];
        // if ( ! empty($registerFields) && isset($registerFields['billing_middle_name']) ) {
        //     $savedValues = $registerFields['billing_middle_name'];
        //     $enabled = $savedValues['status'] === RegisterFieldStatus::DISABLED ? false : true;
        // }
        // $fields['middleName'] = new MLMSoftWooRegisterField(
        //     [
        //         '_field_name'          => 'billing_middle_name',
        //         '_additional_meta_key' => 'middle_name',
        //         '_type'                => 'text',
        //         '_label'               => 'Middle name',
        //         '_required'            => isset( $savedValues['required'] ) ? (bool) $savedValues['required'] : false,
        //         //
        //         'id'           => 'billing_middle_name',  // need for itemsAdapter in registerFieldsSlice
        //         'enabled'      => $enabled,
        //         'label'        => $savedValues['label'] ?? 'Middle name'
        //     ]
        // );

        /**
         * Field: billing_phone.
         * @see WCIntegration::BILLING_PHONE_FIELD_NAME
         * 
         * @since 3.45.0 Added `country_flag` prop.
         * @since 3.48.2 Added `external` prop (statuses External, External & Required): the field is rendered
         *   by third-party code, MSI does not output it.
         */
        $enabled = false;
        $external = false;
        $savedValues = [];
        $countryFlag = [];
        if ( ! empty($registerFields) && isset($registerFields['billing_phone']) ) {
            $savedValues = $registerFields['billing_phone'];
            $external    = RegisterFieldStatus::isExternal((string) $savedValues['status']);
            $enabled     = ($savedValues['status'] === RegisterFieldStatus::DISABLED || $external) ? false : true;
            $countryFlag = $savedValues['country_flag'] ?? $countryFlag;
        }

        /**
         * @since 3.48.2 Only in the admin: the value is used in the helper text of the settings page only,
         *               geolocation is not needed on every front-end request.
         */
        $country = is_admin() ? WooBillingPhoneFieldModule::getServerDetectedCountry() : '';

        // @translation
        $helperTextEnabled  = 'When checked, the phone field on the Checkout, My account and Change address pages with the country flag and a hint with a phone code will be displayed.';
        $helperTextEnabled .= 'The current version of the library being used '.WooBillingPhoneFieldModule::ITI_VERSION;
        $countryFlag['helper_text']['enabled']      = $helperTextEnabled;
        $countryFlag['helper_text']['country_list'] = 'ISO2 country codes, comma or space-separated (e.g. KZ, RU, US). Empty = all countries, server-detected default.';
        if ( '' !== $country ) {
            $countryFlag['helper_text']['country_list'] .= ' Detected now: '.strtoupper($country).'.';
        }
        $countryFlag['helper_text']['country_list'] .= ' ';
        $countryFlag['helper_text']['country_list'] .= 'One code = fixed, no switcher. Several = switch only between those.';

        $fields['billingPhone'] = new MLMSoftWooRegisterField(
            [
                '_field_name'          => WCIntegration::BILLING_PHONE_FIELD_NAME,
                '_additional_meta_key' => WCIntegration::BILLING_PHONE_FIELD_NAME,
                '_type'                => 'text',
                '_label'               => 'Phone',
                '_required'            => isset( $savedValues['required'] ) ? (bool) $savedValues['required'] : false,
                //
                'id'           => WCIntegration::BILLING_PHONE_FIELD_NAME,  // need for itemsAdapter in registerFieldsSlice
                'enabled'      => $enabled,
                'label'        => $savedValues['label'] ?? 'Phone',
                'external'     => $external,
                'country_flag' => $countryFlag
            ]
        );

        /**
         * Field: birth_date
         */
        $enabled = false;
        $savedValues = [];        
        if ( ! empty($registerFields) && isset($registerFields['birth_date']) ) {
            $savedValues = $registerFields['birth_date'];
            $enabled = $savedValues['status'] === RegisterFieldStatus::DISABLED ? false : true;
        }
        $fields['birthDate'] = new MLMSoftWooRegisterField(
            [
                '_field_name'          => 'birth_date',
                '_additional_meta_key' => 'birth_date',
                '_type'                => 'date',
                '_label'               => 'Birth date',
                '_required'            => isset( $savedValues['required'] ) ? (bool) $savedValues['required'] : false,
                //
                'id'           => 'birth_date',  // need for itemsAdapter in registerFieldsSlice
                'enabled'      => $enabled,
                'label'        => $savedValues['label'] ?? 'Birth date'
            ]
        );

        /**
         * Field separator: id: reg_email, name: email
         */
        $separatorFields = [];
        $separatorFields[] = [
            'id'    => 'reg_email',
            'name'  => 'email',
            'label' => 'Email'
        ];
        $generatePassword = get_option('woocommerce_registration_generate_password', 'yes');
        if ( 'yes' === $generatePassword ) {
            $description = 'Email is a standard field on the registration page provided by Woocommerce.';
        } else {
            $description = 'Email & Password is standard fields on the registration page provided by Woocommerce.';
            $separatorFields[] = [
                'id'    => 'reg_password',
                'name'  => 'password',
                'label' => 'Password',
            ];
        }

        $fields['regEmail'] = new MLMSoftWooSeparatorField(
            [
                '_field_name'          => 'email',
                '_additional_meta_key' => 'email',
                '_type'                => 'email',
                '_label'               => 'Email',
                '_placeholder'         => '',
                '_required'            => true,
                //
                'id'           => 'reg_email',  // need for itemsAdapter in registerFieldsSlice
                'enabled'      => true,
                'label'        => 'Email',
                'separator_description'  => $description,
                'separator_fields'       => $separatorFields
            ]
        );

        /**
         * Field: wc_integration_sponsor_id
         */
        /**
         * @since 3.30.0 @todo now set $enabled to false.
         */
        $enabled = false;
        $savedValues = [];        
        $sponsor_profile_field = SponsorProfileField::ID;
        if ( ! empty($registerFields) && isset($registerFields[WCIntegration::SPONSOR_ID_FIELD_NAME]) ) {
            $savedValues           = $registerFields[WCIntegration::SPONSOR_ID_FIELD_NAME];
            $enabled               = $savedValues['status'] === RegisterFieldStatus::DISABLED ? false : true;
            $sponsor_profile_field = empty($savedValues['sponsor_profile_field']) ? SponsorProfileField::ID : $savedValues['sponsor_profile_field'];
        }

        $sponsorProfileFields = [
            SponsorProfileField::ID => [
                'field_name'     => WCIntegration::SPONSOR_ID_FIELD_NAME,
                'type'           => 'number',
                'label'          => MLMSoftPlugin::translate('Sponsor ID'),
                'readonly_label' => 'Sponsor ID field readonly attribute'
            ],
            SponsorProfileField::REFERRAL_CODE => [
                'field_name'     => WCIntegration::SPONSOR_REF_CODE_FIELD_NAME,
                'type'           => 'text',
                'label'          => MLMSoftPlugin::translate('Invite code'),
                'readonly_label' => 'Sponsor referral code field readonly attribute'
            ]
        ];

        if ( $sponsor_profile_field == SponsorProfileField::ID ) {
            // SponsorProfileField::ID
            $fields['sponsorId'] = new MLMSoftWooRegisterField(
                [
                    '_field_name'          => WCIntegration::SPONSOR_ID_FIELD_NAME,
                    '_additional_meta_key' => WCIntegration::SPONSOR_ID_FIELD_NAME,
                    '_type'                => 'number',
                    '_label'               => MLMSoftPlugin::translate('Sponsor ID'),
                    '_placeholder'         => $savedValues['label'] ?? MLMSoftPlugin::translate('Sponsor ID'),
                    '_required'            => $savedValues['required'] ?? true,
                    //
                    'id'                    => WCIntegration::SPONSOR_ID_FIELD_NAME,  // need for itemsAdapter in registerFieldsSlice
                    'enabled'               => $enabled, // The field is enabled (highlighted) / disabled on the options `mlmsoft_v3_options_page_extra_options#registerFieldsForm` page.
                    'label'                 => $savedValues['label'] ?? MLMSoftPlugin::translate('Sponsor ID'),
                    'sponsor_profile_field'  => $sponsor_profile_field,
                    'sponsor_profile_fields' => $sponsorProfileFields,
                    'sponsor_display'        => $savedValues['sponsor_display'] ?? null, // @since 3.48.0
                    'attribute' => [
                        'readonly' => [
                            'label'   => 'Sponsor ID field readonly attribute',
                            'enabled' => isset( $savedValues['attribute'], $savedValues['attribute']['readonly'] ) ? (bool) $savedValues['attribute']['readonly'] : true,
                        ]
                    ]
                ]
            );
        } else {
            // SponsorProfileField::REFERRAL_CODE
            $fields['sponsorId'] = new MLMSoftWooRegisterField(
                [
                    '_field_name'          => WCIntegration::SPONSOR_REF_CODE_FIELD_NAME,
                    '_additional_meta_key' => WCIntegration::SPONSOR_REF_CODE_FIELD_NAME,
                    '_type'                => 'text',
                    '_label'               => 'Sponsor referral code',
                    '_placeholder'         => $savedValues['label'] ?? 'Sponsor referral code',
                    '_required'            => $savedValues['required'] ?? true,
                    //
                    'id'                    => WCIntegration::SPONSOR_ID_FIELD_NAME,  // need for itemsAdapter in registerFieldsSlice
                    'enabled'               => $enabled, // The field is enabled (highlighted) / disabled on the options `mlmsoft_v3_options_page_extra_options#registerFieldsForm` page.
                    'label'                 => $savedValues['label'] ?? 'Sponsor referral code',
                    'sponsor_profile_field'  => $sponsor_profile_field,
                    'sponsor_profile_fields' => $sponsorProfileFields,
                    'sponsor_display'        => $savedValues['sponsor_display'] ?? null, // @since 3.48.0
                    'attribute' => [
                        'readonly' => [
                            'label'   => 'Sponsor referral code field readonly attribute',
                            'enabled' => isset( $savedValues['attribute'], $savedValues['attribute']['readonly'] ) ? (bool) $savedValues['attribute']['readonly'] : true,
                        ]
                    ]
                ]
            );
        }

        return $fields;
    }

}   // end class.

# --- EOF
