<?php declare(strict_types=1); 
/**
 * File: MLMSoftAdminApi.php
 */
namespace MLMSoft\admin;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftOptions;
use MLMSoft\core\base\WPOptionsBase;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\traits\SignedAjaxApiTrait;
use MLMSoft\traits\SingletonTrait;

class MLMSoftAdminApi
{
    use SignedAjaxApiTrait;
    use SingletonTrait;

    public const ADMIN_API_ENDPOINT = MLMSoftPlugin::PLUGIN_PREFIX . 'admin_ajax';

    /** @var array */
    private static $editableOptions = [];

    /** @var WPOptionsBase[] */
    private static $optionClasses = [];

    public function __construct()
    {
        /**
         * @since 3.52.2 The MSI admin pages only: manage_options (MLMSoftAdminPanel), only `wp_ajax_`.
         */
        $this->addHandler('get-options', [$this, 'getOptions'], 'manage_options');
        $this->addHandler('update-options', [$this, 'updateOptions'], 'manage_options');
        $this->addHandler('get-admin-users', [$this, 'getAdminUsers'], 'manage_options');
        $this->addHandler('get-domain-signature', [$this, 'getDomainSignature'], 'manage_options');

        $this->initAdminOnly(self::ADMIN_API_ENDPOINT);
    }

    /**
     * @param WPOptionsBase $class
     */
    public static function registerEditableOptions($class)
    {
        $options = $class->getEditableOptions();
        self::$optionClasses[] = $class;
        foreach ($options as $key => $option) {
            self::$editableOptions[$key] = $option;
        }
    }

    /**
     * @return array
     */
    public function getOptions()
    {
        return self::$editableOptions;
    }

    /**
     * @param array $data
     * @return array|null
     */
    public function updateOptions($data)
    {
        foreach (self::$optionClasses as $class) {
            $class->updateAllOptions($data);
        }
        
        /**
         * Reset tokens after saving options from the $trackingOptions array.
         * 
         * @since 3.48.2
         */
        $msiOptions = new MLMSoftOptions();
        $prefix = $msiOptions->getOptionPrefix();
        /**
         * For options name @see MLMSoftOptions.php
         */
        $trackingOptions = [
            $prefix.'api3_login'    => true,
            $prefix.'api3_password' => true,
            $prefix.'project_url'   => true,
            $prefix.'online_office' => true,
        ];

        $opts = array_intersect_key($data, $trackingOptions);

        if ( ! empty($opts) ) {
            MLMSoftOptions::getInstance()->__set('_api3AccessToken', '');
            MLMSoftOptions::getInstance()->__set('_api3RefreshToken', '');
            return [
                'updatedTrackingOptions' => true,
                'message'                => 'Tokens were reset.'
            ];
        }

        return null;
    }

    /**
     * Domain signature that is sent with NRM documents, @see MLMSoftOptions::getDomainSignature().
     *
     * @since 3.50.0 MLM-4786
     *
     * @return array{value: string}
     */
    public function getDomainSignature()
    {
        return ['value' => MLMSoftOptions::getDomainSignature()];
    }

    /**
     * @return array
     */
    public function getAdminUsers()
    {
        return get_users([
            'roles' => ['administrator'],
            'fields' => ['ID', 'user_nicename']
        ]);
    }
}