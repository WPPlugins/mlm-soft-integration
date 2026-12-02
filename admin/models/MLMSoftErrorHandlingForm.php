<?php declare(strict_types=1); 
/**
 * File: MLMSoftErrorHandlingForm.php
 *
 * Class MLMSoftErrorHandlingForm
 *
 * @since 3.19.6
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftOptions;
use stdClass;

class MLMSoftErrorHandlingForm
{
    /**
     * @var string
     */
    const ERROR_HANDLING_ENABLED_ID = 'error_handling_enabled';
    
    /**
     * @var string
     */
    const ERROR_HANDLING_SEQUENCE_ID = 'sequence';

    /**
     * @var string
     */
    const ERROR_HANDLING_INTERVAL_ID = 'interval';

    /**
     * Constructor.
     */
    public function __construct(){}
 
    /**
     *
     */
    public function getOptions(): stdClass
    {
        $opts = MLMSoftOptions::getInstance();
        
        /**
         * 
         */
        $options = new stdClass();
        $options->error_handling_enabled = $opts->errorHandlingEnabled ?? true;
        
        /**
         * @since 3.19.7
        */
        $errorHandlingProps = $opts->errorHandlingProps ?? '';
        if ( empty($errorHandlingProps) || ! is_array($errorHandlingProps) ) {
            $errorHandlingProps = ['interval'=>5, 'sequence'=>10];
        }
        $options->sequence = $errorHandlingProps['sequence'];
        $options->interval = $errorHandlingProps['interval'];
                
        $options->apiRequests = [];
        $dirname = dirname(__FILE__).'/';
        $description  = require_once($dirname.'templates/AboutDocumentCreateRequest.php');
        $documentCreate = new stdClass();
        $documentCreate->alias       = 'documentCreate';  
        $documentCreate->action      = 'document/create';
        $documentCreate->description = $description;
        $options->apiRequests[] = $documentCreate;

        return $options;
    }

    /**
     * @since 3.19.7
     * 
     * @param array $request
     */    
    public function saveFields($request): bool
    {
        /**
         * @since 3.49.4 Fix for missing `formFields`.
         */
        $fields = json_decode($request['formFields'] ?? '');

        if ( ! $fields instanceof stdClass ) {
            return false;
        }

        $fieldsArray = get_object_vars($fields);

        $enabledFormFields = [
            self::ERROR_HANDLING_ENABLED_ID   => '',
            self::ERROR_HANDLING_SEQUENCE_ID  => '',
            self::ERROR_HANDLING_INTERVAL_ID  => '',
        ];
        
        foreach( $enabledFormFields as $enabledFormField => $_value ) {
            foreach( $fieldsArray as $name=>$value ) {
                if ( $name === $enabledFormField ) {
                    $enabledFormFields[$enabledFormField] = sanitize_text_field($value);
                }
            }
        }

        if ( isset($enabledFormFields[self::ERROR_HANDLING_ENABLED_ID]) ) {
            MLMSoftOptions::getInstance()->__set(
                'errorHandlingEnabled', 
                $enabledFormFields[self::ERROR_HANDLING_ENABLED_ID]
            );
        }

        if ( isset($enabledFormFields[self::ERROR_HANDLING_SEQUENCE_ID]) && isset($enabledFormFields[self::ERROR_HANDLING_INTERVAL_ID]) ) {
            MLMSoftOptions::getInstance()->__set(
                'errorHandlingProps', 
                [
                    'sequence' => $enabledFormFields[self::ERROR_HANDLING_SEQUENCE_ID],
                    'interval' => $enabledFormFields[self::ERROR_HANDLING_INTERVAL_ID]
                ]
            );
        }

        return true;    
    }
}

# --- EOF
