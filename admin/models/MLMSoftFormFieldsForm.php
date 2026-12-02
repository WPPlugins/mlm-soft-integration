<?php declare(strict_types=1); 
/**
 * File: MLMSoftFormFieldsForm.php
 *
 * Class MLMSoftFormFieldsForm
 *
 * @since 3.15.0
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\integrations\woocommerce\WCIntegrationOptions;

class MLMSoftFormFieldsForm
{
    /**
     * @var string
     */
    const FORM_USE_BILLING_PHONE = 'use_billing_phone';

    /**
     * @var string
     */
    const FORM_BILLING_PHONE_FIELD_STATUS = 'billing_phone_field-status';

    /**
     * @var string
     */
    const FORM_USE_EXTERNAL_BILLING_PHONE = 'use_external_billing_phone';

    /**
     * @var string
     */
    const FORM_EXTERNAL_BILLING_PHONE_FIELD_STATUS = 'external_billing_phone_field-status';

    /**
     * @var string
     */    
    const BILLING_PHONE_FIELD_STATUS = 'billingPhoneFieldStatus';

    /**
     * @var string
     */    
    const EXTERNAL_BILLING_PHONE_FIELD_STATUS = 'externalBillingPhoneFieldStatus';    
    
    /**
     * Constructor.
     */
    public function __construct(){}
 
    /**
     *
     */
    public function getParams(): array
    {
        $opts = WCIntegrationOptions::getInstance();

        $billingPhoneFieldStatus = '';
        if ( $opts->billingPhoneFieldStatus === '' || is_null($opts->billingPhoneFieldStatus) ) {
            $billingPhoneFieldStatus = 'disabled';
        } else {
            $billingPhoneFieldStatus = $opts->billingPhoneFieldStatus;
        }

        $externalBillingPhoneFieldStatus = '';
        if ( $opts->externalBillingPhoneFieldStatus === '' || is_null($opts->externalBillingPhoneFieldStatus) ) {
            $externalBillingPhoneFieldStatus = 'disabled';
        } else {
            $externalBillingPhoneFieldStatus = $opts->externalBillingPhoneFieldStatus;
        }

        $dirname = dirname(__FILE__).'/';
        return [
            self::BILLING_PHONE_FIELD_STATUS          => $billingPhoneFieldStatus,
            self::EXTERNAL_BILLING_PHONE_FIELD_STATUS => $externalBillingPhoneFieldStatus,
            'templates' => [
                'aboutFormFields' => require_once($dirname.'templates/AboutFormFields.php')
            ]
        ];
    }

    /**
     * @param array $request
     */    
    public function saveFields($request): bool
    {
        /**
         * @since 3.49.4 Fix for missing `formFields`.
         */
        $formFields = json_decode($request['formFields'] ?? '');

        if ( ! is_array($formFields) ) {
            return false;
        }
   
        $fields = [];
        foreach($formFields as $field) {
            $fields[$field->name] =  $field;
        }

        /**
         * billing phone field
         */
        $useBillingPhoneField = $fields[self::FORM_USE_BILLING_PHONE];

        $status = 'disabled';
        if ( $useBillingPhoneField->checked ) {
            $status = $fields[self::FORM_BILLING_PHONE_FIELD_STATUS]->value;
        }
        WCIntegrationOptions::getInstance()->__set(self::BILLING_PHONE_FIELD_STATUS, $status);

        /**
         * external billing phone field
         */
        $useExternalBillingPhoneField = $fields[self::FORM_USE_EXTERNAL_BILLING_PHONE];

        $status = 'disabled';
        if ( $useExternalBillingPhoneField->checked ) {
            $status = $fields[self::FORM_EXTERNAL_BILLING_PHONE_FIELD_STATUS]->value;
        }

        WCIntegrationOptions::getInstance()->__set(self::EXTERNAL_BILLING_PHONE_FIELD_STATUS, $status);

        return true;
    }
    
} // end class.

# --- EOF
