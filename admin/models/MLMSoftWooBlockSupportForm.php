<?php declare(strict_types=1); 
/**
 * File: MLMSoftWooBlockSupportForm.php
 *
 * Class MLMSoftWooBlockSupportForm
 *
 * @since 3.9.0
 * @since 3.49.4 @deprecated
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftOptions;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;

class MLMSoftWooBlockSupportForm
{
    /**
     *
     * @var string
     */
    const WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED = 'woo_checkout_block_support_enabled';
    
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
        
        return [
            'wooCheckoutBlockSupportEnabled' => $opts->wooCheckoutBlockSupportEnabled ?? false,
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
        $fields = json_decode($request['formFields'] ?? '');

        if ( ! is_array($fields) ) {
            return false;
        }
        
        $enabledFormFields = [
            self::WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED => ''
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

        //**
        // if ( isset($enabledFormFields[self::ONLINE_OFFICE_AUTH_SECRET_KEY_ID]) ) {
        //     MLMSoftOptions::getInstance()->__set(
        //         'onlineOfficeAuthSecretKey', 
        //         $enabledFormFields[self::ONLINE_OFFICE_AUTH_SECRET_KEY_ID]
        //     );
        // }
        
        if ( isset($enabledFormFields[self::WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED]) ) {                        
            $enabled = false;
            if ( 1 == $enabledFormFields[self::WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED] ) {
                $enabled = true;
            }
            WCIntegrationOptions::getInstance()->__set('wooCheckoutBlockSupportEnabled', $enabled);   
        }

        return true;    
    }
}

# --- EOF