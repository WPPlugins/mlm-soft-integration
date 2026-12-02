<?php declare(strict_types=1); 
/**
 * File: MLMSoftOnlineOfficeForm.php
 *
 * Class MLMSoftOnlineOfficeForm
 *
 * @since 3.9.0
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftOptions;

class MLMSoftOnlineOfficeForm
{
    /**
     *
     * @var string
     */
    const USE_ONLINE_OFFICE_ID = 'use_online_office';
    
    /**
     *
     * @var string
     */
    const ONLINE_OFFICE_AUTH_SECRET_KEY_ID = 'online_office_auth_secret_key';

    /**
     *
     * @var string
     */    
    const ONLINE_OFFICE_MENU_TITLE_ID = 'online_office_menu_title';    
    
    /**
     * Constructor.
     */
    public function __construct(){}
 
    /**
     *
     */
    public function getParams(): array
    {
        $opts = MLMSoftOptions::getInstance();
        return [
            'useOnlineOffice'           => $opts->useOnlineOffice,
            'onlineOfficeMenuTitle'     => $opts->onlineOfficeMenuTitle,
            'onlineOfficeAuthSecretKey' => $opts->onlineOfficeAuthSecretKey,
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
            self::USE_ONLINE_OFFICE_ID => '',
            self::ONLINE_OFFICE_AUTH_SECRET_KEY_ID => '',
            self::ONLINE_OFFICE_MENU_TITLE_ID => '',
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
        
        if ( isset($enabledFormFields[self::ONLINE_OFFICE_AUTH_SECRET_KEY_ID]) ) {
            MLMSoftOptions::getInstance()->__set(
                'onlineOfficeAuthSecretKey', 
                $enabledFormFields[self::ONLINE_OFFICE_AUTH_SECRET_KEY_ID]
            );
        }

        if ( isset($enabledFormFields[self::ONLINE_OFFICE_MENU_TITLE_ID]) ) {
            MLMSoftOptions::getInstance()->__set(
                'onlineOfficeMenuTitle', 
                $enabledFormFields[self::ONLINE_OFFICE_MENU_TITLE_ID]
            );
        }

        if ( isset($enabledFormFields[self::USE_ONLINE_OFFICE_ID]) ) {                        
            $useOnlineOffice = false;
            if ( 1 == $enabledFormFields[self::USE_ONLINE_OFFICE_ID] ) {
                $useOnlineOffice = true;
            }
            MLMSoftOptions::getInstance()->__set('useOnlineOffice', $useOnlineOffice);   
        }

        return true;    
    }
}

# --- EOF