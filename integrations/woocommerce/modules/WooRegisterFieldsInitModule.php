<?php
declare(strict_types=1);
/**
 * File: WooRegisterFieldsInitModule.php
 *
 * Class WooRegisterFieldsInitModule
 * 
 * This class is needed for the initial setup of fields (@see Register form tab) for the registration form on the `my-account` page.
 * Since the update affects the already configured `Sponsor ID` field, the options from the page 
 * `site/wp-admin/admin.php?page=mlmsoft_v3_options_page#/integrations/woocommerce` were used for initial setup.
 * 
 * @since 3.30.0
 */

namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\enums\RegisterFieldStatus;
use MLMSoft\integrations\woocommerce\enums\SponsorProfileField;

class WooRegisterFieldsInitModule
{
    /**
     * @var array
     */
    protected $initRegisterFields;

    /**
     * Constructor.
     */
    public function __construct() 
    {
        static $run = null;
        if ( ! is_null($run) ) {
            return;
        }
        $run = true;
        
        $option_name = WCIntegrationOptions::OPTIONS_PREFIX.'register_fields_support_enabled';
        $value = get_option($option_name);

        $start = false;
        if ($value !== false || get_option($option_name, '__NOT_EXISTS__') !== '__NOT_EXISTS__') {
            // Option exists. Do nothing
        } else {
            $option_name = WCIntegrationOptions::OPTIONS_PREFIX.'register_fields';
            $value = get_option($option_name);            
            if ($value !== false || get_option($option_name, '__NOT_EXISTS__') !== '__NOT_EXISTS__') {
                // Option exists. Do nothing
            } else {
                $start = true;
            }
        }

        if ( $start ) {
            $this->init();
        }
    }

    /**
     * 
     */
    public function init()
    {
        /**
         * @since 3.30.0
         */
        $neededOptions = [
            WCIntegrationOptions::OPTIONS_PREFIX.'registration_sponsor_field',              // => registrationSponsorField
            WCIntegrationOptions::OPTIONS_PREFIX.'registration_sponsor_field_status',       // => registrationSponsorFieldStatus
            WCIntegrationOptions::OPTIONS_PREFIX.'registration_sponsor_field_attribute'     // => registrationSponsorFieldAttribute
        ];

        $init = true;
        foreach ( $neededOptions as $optionName ) {
            $value = get_option($optionName);
            if ($value !== false || get_option($optionName, '__NOT_EXISTS__') !== '__NOT_EXISTS__') {
                // Option exists. Do nothing
            } else {
                $init = false;
                break;
            }
        }

        /**
         * Initialize if all $neededOptions exist only.
         */        
        if ( ! $init ) {
            return;
        }

        /**
         * Initial value.
         */
        // $initOpts = 'a:6:{s:18:"billing_first_name";a:4:{s:2:"id";s:18:"billing_first_name";s:8:"required";b:0;s:6:"status";s:8:"disabled";s:5:"label";s:10:"First name";}s:17:"billing_last_name";a:4:{s:2:"id";s:17:"billing_last_name";s:8:"required";b:0;s:6:"status";s:8:"disabled";s:5:"label";s:9:"Last name";}s:13:"billing_phone";a:4:{s:2:"id";s:13:"billing_phone";s:8:"required";b:0;s:6:"status";s:8:"disabled";s:5:"label";s:5:"Phone";}s:10:"birth_date";a:4:{s:2:"id";s:10:"birth_date";s:8:"required";b:0;s:6:"status";s:8:"disabled";s:5:"label";s:10:"Birth date";}s:9:"reg_email";a:3:{s:2:"id";s:9:"reg_email";s:8:"required";b:1;s:6:"status";s:8:"required";}s:25:"wc_integration_sponsor_id";a:6:{s:2:"id";s:25:"wc_integration_sponsor_id";s:8:"required";b:1;s:6:"status";s:8:"required";s:5:"label";s:19:"ID Спонсора";s:9:"attribute";a:1:{s:8:"readonly";b:1;}s:21:"sponsor_profile_field";s:2:"id";}}';
        /**
         * 2 options: reg_email, wc_integration_sponsor_id
         */
        $initOpts = 'a:2:{s:9:"reg_email";a:3:{s:2:"id";s:9:"reg_email";s:8:"required";b:1;s:6:"status";s:8:"required";}s:25:"wc_integration_sponsor_id";a:6:{s:2:"id";s:25:"wc_integration_sponsor_id";s:8:"required";b:1;s:6:"status";s:8:"required";s:5:"label";s:19:"ID Спонсора";s:9:"attribute";a:1:{s:8:"readonly";b:1;}s:21:"sponsor_profile_field";s:2:"id";}}';
        $this->initRegisterFields = maybe_unserialize($initOpts);

        // Example:
        //
        // Array
        // (
        //     [id] => wc_integration_sponsor_id
        //     [required] => 1
        //     [status] => required
        //     [label] => Sponsor ID
        //     [attribute] => Array
        //         (
        //             [readonly] => 1
        //         )

        //     [sponsor_profile_field] => id
        // )

        //
        $opt = $this->initRegisterFields[WCIntegration::SPONSOR_ID_FIELD_NAME];
        $wooOpts = WCIntegrationOptions::getInstance();

        //
        $id = WCIntegration::SPONSOR_ID_FIELD_NAME;
        $label = MLMSoftPlugin::translate('Sponsor ID');
        if ( SponsorProfileField::REFERRAL_CODE == $wooOpts->registrationSponsorField ) {
            $id = WCIntegration::SPONSOR_REF_CODE_FIELD_NAME;
            $label = MLMSoftPlugin::translate('Invite code');
        }

        //
        $status = $wooOpts->registrationSponsorFieldStatus;

        //
        $required = false;
        if ( RegisterFieldStatus::REQUIRED == $status ) {  
            $required = true;
        }

        //
        $attribute = ['readonly' => ''];
        if ( 'readonly' == $wooOpts->registrationSponsorFieldAttribute ) {
            $attribute = ['readonly' => '1'];
        }

        //
        $sponsor_profile_field = $wooOpts->registrationSponsorField;
        
        /**
         * 
         */
        $opt['id']        = $id;
        $opt['required']  = $required;
        $opt['status']    = $status;
        $opt['label']     = $label;
        $opt['attribute'] = $attribute;
        $opt['sponsor_profile_field'] = $sponsor_profile_field;

        $this->initRegisterFields[WCIntegration::SPONSOR_ID_FIELD_NAME] = $opt;
        
        WCIntegrationOptions::getInstance()->__set(
            'registerFieldsSupportEnabled',
            '1'
        );

        WCIntegrationOptions::getInstance()->__set(
            'registerFields',
            $this->initRegisterFields
        );

    }

}   // end class.

# --- EOF
