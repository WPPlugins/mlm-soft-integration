<?php declare(strict_types=1); 
/**
 * File: MLMSoftApiCachingForm.php
 *
 * Class MLMSoftApiCachingForm
 *
 * @since 3.20.0
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use stdClass;
use MLMSoft\core\MLMSoftOptions;

class MLMSoftApiCachingForm
{
    /**
     * @var string
     */
    const LOCAL_USER_CACHE_ENABLED_ID = 'local_user_cache_enabled';

    /**
     * @var string
     */
    const LOCAL_USER_CACHE_EXPIRY_ID = 'local_user_cache_expiry';

    /**
     * @since 3.51.0 MLM-4610
     * @var string
     */
    const REMOTE_SYNC_INTERVAL_ID = 'remote_sync_interval';

    /**
     * Bounds of the remote sync interval, minutes.
     *
     * @since 3.51.0 MLM-4610
     */
    const REMOTE_SYNC_INTERVAL_MIN = 0;
    const REMOTE_SYNC_INTERVAL_MAX = 1440;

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
        $options->local_user_cache_enabled = $opts->localUserCacheEnabled ?? false;
        $localUserCacheExpiry = (int) $opts->localUserCacheExpiry;
        if ( empty($localUserCacheExpiry) ) {
            $localUserCacheExpiry = 120;
        }
        $options->local_user_cache_expiry     = $localUserCacheExpiry;
        $options->local_user_cache_minexpiry  = 30;
        $options->local_user_cache_maxexpiry  = 300;

        /**
         * @since 3.51.0 MLM-4610
         */
        $options->remote_sync_interval    = (int) $opts->remoteSyncInterval;
        $options->remote_sync_mininterval = self::REMOTE_SYNC_INTERVAL_MIN;
        $options->remote_sync_maxinterval = self::REMOTE_SYNC_INTERVAL_MAX;

        $description = require_once(dirname(__FILE__).'/templates/AboutCachingUserRequests.php');
        $options->local_user_cache_description = $description;

        return $options;
    }

    /**
     * 
     */
    public function saveFields(array $request): bool
    {
        /**
         * @since 3.49.4 Fix for missing `formFields`.
         */
        $fields = json_decode($request['formFields'] ?? '');
        
        if ( ! $fields instanceof stdClass ) {
            return false;
        }

        $fieldsArray = get_object_vars($fields);

        /**
         * @since 3.51.0 MLM-4610 Only the fields present in the request are saved (null = absent).
         */
        $enabledFormFields = [
            self::LOCAL_USER_CACHE_ENABLED_ID   => null,
            self::LOCAL_USER_CACHE_EXPIRY_ID  => null,
            self::REMOTE_SYNC_INTERVAL_ID     => null,
        ];
        
        foreach( $enabledFormFields as $enabledFormField => $_value ) {
            foreach( $fieldsArray as $name=>$value ) {
                if ( $name === $enabledFormField ) {
                    $enabledFormFields[$enabledFormField] = sanitize_text_field($value);
                }
            }
        }
  
        if ( isset($enabledFormFields[self::LOCAL_USER_CACHE_ENABLED_ID]) ) {
            $enabled = false;
            if ( 1 == $enabledFormFields[self::LOCAL_USER_CACHE_ENABLED_ID] ) {
                $enabled = true;
            }            
            MLMSoftOptions::getInstance()->__set('localUserCacheEnabled', $enabled);
        }

        if ( isset($enabledFormFields[self::LOCAL_USER_CACHE_EXPIRY_ID]) ) {
            MLMSoftOptions::getInstance()->__set(
                'localUserCacheExpiry', 
                $enabledFormFields[self::LOCAL_USER_CACHE_EXPIRY_ID]
            );
        }

        /**
         * @since 3.51.0 MLM-4610
         */
        if ( isset($enabledFormFields[self::REMOTE_SYNC_INTERVAL_ID]) && is_numeric($enabledFormFields[self::REMOTE_SYNC_INTERVAL_ID]) ) {
            $interval = (int) $enabledFormFields[self::REMOTE_SYNC_INTERVAL_ID];
            $interval = max(self::REMOTE_SYNC_INTERVAL_MIN, min(self::REMOTE_SYNC_INTERVAL_MAX, $interval));
            MLMSoftOptions::getInstance()->__set('remoteSyncInterval', $interval);
        }

        return true;        
    }

}   // end class.

# --- EOF
