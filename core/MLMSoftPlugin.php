<?php declare(strict_types=1); 
/**
 * File: MLMSoftPlugin.php
 */
namespace MLMSoft\core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\admin\MLMSoftAdminPanel;
use MLMSoft\admin\MLMSoftAdminExtraPanel;
use MLMSoft\core\api\api3\MLMSoftApi3;
use MLMSoft\core\base\MLMSoftIntegrationBase;
use MLMSoft\core\models\user\MLMSoftReferral;
use MLMSoft\core\migrations\HposOrderMetaMigrator;
use MLMSoft\core\migrations\MLMSoftUpgrader;
use MLMSoft\core\modules\MLMSoftAuthModule;
use MLMSoft\core\modules\MLMSoftHeadersModule;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\pages\admin\user\MLMSoftAccountInfoBlock;
use MLMSoft\traits\SingletonTrait;
use MLMSoft\admin\reports\MLMSoftMultipleCouponOrders;

class MLMSoftPlugin
{
    use SingletonTrait;

    const PLUGIN_BASE_NAME = 'mlm-soft-integration/mlm-soft-integration.php';
    const PLUGIN_PREFIX = 'mlmsoft_v3_';
    const PLUGIN_SESSION_KEY = 'mlmsoft';

    /**
     * @since 3.19.6
     */
    const PLUGIN_NOTE_PREFIX = '[MSI]';

    /**
     * Const TRANSLATION_DOMAIN changed from 'mlmsoft_v3_plugin' to 'mlmsoft-integration'.
     *
     * @since 3.8.4
     */
    const TRANSLATION_DOMAIN = 'mlmsoft-integration';
    const REFERRAL_COOKIE_NAME = 'referral';

    const FILTER_INTEGRATIONS = self::PLUGIN_PREFIX . '_integrations';

    /**
     * @var MLMSoftOptions
     */
    public $options;

    /**
     * @var MLMSoftApi3
     */
    public $api3;
     
    /**
     * @var string
     * 
     * @since 3.22.0
     */
    private static $logsDir;

    /**
     * @var MLMSoftAdminPanel
     */
    private $admin;

    /**
     * @var MLMSoftAdminExtraPanel
     *
     * @since 3.9.0
     */
    private $adminExtraPanel;

    private static $session;

    public function __construct()
    {
        $this->options = new MLMSoftOptions();
        $this->admin = new MLMSoftAdminPanel($this->options);
        
        /**
         * @since 3.9.0
         */
        $this->adminExtraPanel = new MLMSoftAdminExtraPanel();
        
        /**
         * Load the report only on its own admin page. The page is registered without a parent menu,
         * so it has to be registered on every request to it, otherwise WP denies access.
         * The slug is compared as a literal to avoid autoloading the report class via its PAGE_SLUG constant.
         *
         * @since 3.48.4
         */
        if ( is_admin() && self::PLUGIN_PREFIX.'report_multiple_coupon_orders' === sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) {
            new MLMSoftMultipleCouponOrders();
        }

        $this->api3 = new MLMSoftApi3($this->options);

        /**
         * @since 3.8.4
         * @since 3.48.3 Moved before registerIntegrations(): integrations translate strings in their constructors,
         *               and since WP 6.7 the first __() call caches the language dir for the domain,
         *               so the textdomain path has to be set before any translation.
         */
        load_plugin_textdomain(
            self::TRANSLATION_DOMAIN,
            false,
            dirname( plugin_basename( MLMSOFT_V3_PLUGIN_FILE) ) . '/languages'
        );

        $this->registerHooks();
        $this->registerIntegrations();
        $this->registerBlocks();
    }

    public function registerIntegrations()
    {
        $integrations = [
            WCIntegration::class,
        ];

        $integrations = apply_filters(self::FILTER_INTEGRATIONS, $integrations);
        foreach ($integrations as $integration) {
            /** @var MLMSoftIntegrationBase $integrationInstance */
            $integrationInstance = new $integration();
            $integrationInstance->setPlugin($this);
            $nonExistentDependencies = [];
            foreach ($integrationInstance->dependencies as $dependency) {
                if (!class_exists($dependency)) {
                    $nonExistentDependencies[] = $dependency;
                }
            }
            if ($integrationInstance->isEnabled()) {
                $disabledIntegrations = [];
                if (count($integrationInstance->dependentIntegrations) > 0) {
                    foreach ($integrationInstance->dependentIntegrations as $dependentIntegration) {
                        /** @var MLMSoftIntegrationBase $dependentIntegrationInstance */
                        $dependentIntegrationInstance = new $dependentIntegration();
                        $dependentIntegrationInstance->setPlugin($this);
                        if (!$dependentIntegrationInstance->isEnabled()) {
                            $disabledIntegrations[] = $dependentIntegration;
                        }
                    }
                }
                $initAllowed = true;
                if (count($nonExistentDependencies) > 0) {
                    foreach ($nonExistentDependencies as $dependency) {
                        // echo "There is no $dependency dependence, which is required by $integration";
                    }
                    $initAllowed = false;
                }
                if (count($disabledIntegrations) > 0) {
                    foreach ($disabledIntegrations as $disabledIntegration) {
                        // echo "The $disabledIntegration that is required for $integration is disabled";
                    }
                    $initAllowed = false;
                }
                if ($initAllowed) {
                    $integrationInstance->init();
                }
            }
        }
    }

    private function registerBlocks()
    {
        $pages = [
            MLMSoftAccountInfoBlock::class
        ];
        foreach ($pages as $page) {
            new $page();
        }
    }

    private function registerHooks()
    {
        /**
         * @since 3.37.0 @see MLM-4178 One-off move of this plugin's order meta into the HPOS
         *               tables. Self-gating: on a site without HPOS it issues no write at all.
         */
        HposOrderMetaMigrator::init();

        /**
         * @since 3.51.0 @see MLM-4610 Database upgrade steps: the usermeta index for the lookup by
         *               account ID and the removal of the old API cache rows from usermeta.
         */
        MLMSoftUpgrader::init();

        add_action('init', [$this, 'checkReferral'], 1);
        add_action('init', [$this, 'checkStandardLogin'], 1);
        add_action('init', [$this, 'modulesInit'], 1);
    }

    public function modulesInit()
    {
        new MLMSoftAuthModule();
        new MLMSoftHeadersModule();
    }

    public function checkReferral()
    {
        /**
         * @since 3.19.11
         */
        if ( (defined('DOING_AJAX') && DOING_AJAX) || (defined('DOING_CRON') && DOING_CRON) ) {
            return;
        }        

        /**
         * @since 3.19.11
         */        
        if ( defined('REST_REQUEST') && REST_REQUEST ) {
            return;     
        }

        /**
         * For needle @see `rest_get_url_prefix` function in wp-includes\rest-api.php
         * 
         * @since 3.19.11
         */
        if ( ! empty($_SERVER['REQUEST_URI']) && false !== strpos($_SERVER['REQUEST_URI'], 'wp-json/') ) {
            return;
        }

        /**
         * @since 3.19.11
         */           
        if ( is_admin() ) {
            return;
        }

        if (!empty($_GET['referral'])) {
            $this->setReferral($_GET['referral'], isset($_GET['h_info']));
        }
        if (!empty($_COOKIE[self::REFERRAL_COOKIE_NAME])) {
            $user = MLMSoftReferral::loadFromSession();
            if (!$user) {
                if (str_starts_with($_COOKIE[self::REFERRAL_COOKIE_NAME], 'h_')) {
                    $this->setReferral(substr($_COOKIE[self::REFERRAL_COOKIE_NAME], 2), true);
                } else {
                    $this->setReferral($_COOKIE[self::REFERRAL_COOKIE_NAME]);
                }
            }
        }
    }

    public function checkStandardLogin()
    {
        if (!empty($_GET['standard_login'])) {
            setcookie('standard_login', '1');
        }
    }

    public function setReferral($code, $hidden = false)
    {
        $inviteCode = sanitize_text_field($code);
        $referral = MLMSoftReferral::loadByInviteCode($inviteCode);
        if ($referral) {
            $referral->saveToSession($hidden);
            $hostParts = explode('.', $_SERVER['HTTP_HOST']);
            $hostParts = array_reverse($hostParts);
            $cookieHost = $hostParts[1] . '.' . $hostParts[0];
            $cookieValue = $hidden ? 'h_' . $inviteCode : $inviteCode;
            setcookie(self::REFERRAL_COOKIE_NAME, $cookieValue, time() + 730 * 24 * 60 * 60, '/', $cookieHost);
            $_COOKIE[self::REFERRAL_COOKIE_NAME] = $cookieValue;
        }
    }

    public function getSessionValue($key)
    {
        if (headers_sent()) {
            $data = $this->getCacheSession();
            return $data[$key] ?? false;
        }
        $this->startSession();
        $value = $_SESSION[self::PLUGIN_SESSION_KEY][$key] ?? false;
        $this->stopSession();
        return $value;
    }

    public function setSessionValue($key, $value)
    {
        $this->startSession();
        $_SESSION[self::PLUGIN_SESSION_KEY][$key] = $value;
        $this->stopSession();
    }

    public function setSessionValues($array)
    {
        $this->startSession();
        foreach ($array as $key => $value) {
            $_SESSION[self::PLUGIN_SESSION_KEY][$key] = $value;
        }
        $this->stopSession();
    }

    /**
     * Translates a message in the plugin's text domain, with an optional context (`msgctxt` in the .po / .mo), and fills
     * `{{key}}` placeholders.
     *
     * @since 3.50.2
     * 
     * @param string      $message
     * @param array       $params  Replaces `{{key}}` placeholders.
     * @param string|null $context Context of the message in the .po / .mo (`msgctxt`); null or '' — no context (__()).
     *
     * @return string
     */
    public static function translate($message, $params = [], $context = null)
    {
        $message = (string) $message;
        $context = $context === null ? null : (string) $context;

        $filtered_message = apply_filters('mlmsoft_integration_translate', null, $message, $params);

        if ( ! is_null($filtered_message) ) {
            return $filtered_message;
        }

        $filtered_message = apply_filters('mlmsoft_integration_translatex', null, $message, $params, $context);

        if ( ! is_null($filtered_message) ) {
            return $filtered_message;
        }

        $translatedMessage = ($context === null || $context === '')
            ? __($message, self::TRANSLATION_DOMAIN)
            : _x($message, $context, self::TRANSLATION_DOMAIN);

        if (is_array($params)) {
            foreach ($params as $key => $value) {
                $translatedMessage = str_replace('{{' . $key . '}}', (string) $value, $translatedMessage);
            }
        }
        return $translatedMessage;
    }

    /**
     * Translates a message with a context in the plugin's text domain (`_x()`).
     *
     * @since 3.50.2
     * 
     * @param string $message
     * @param string $context Context of the message in the .po / .mo (`msgctxt`).
     * @param array  $params  Replaces `{{key}}` placeholders, as translate() does.
     *
     * @return string
     */
    public static function translateX($message, $context, $params = []): string
    {
        return self::translate($message, $params, $context);
    }

    /**
     * @since 3.22.0
     */
    public static function getLogsDir(): string | null
    {
        if ( is_null(self::$logsDir) ) {
            self::$logsDir = wp_upload_dir()['basedir'].'/mlmsoft-integration-logs';
        }

        $created = true;
        if ( ! is_dir(self::$logsDir) ) {
            $created = wp_mkdir_p(self::$logsDir);
        }

        if ( $created ) {
            return self::$logsDir;
        }

        return null;
    }

    private function startSession()
    {
        if (!session_id()) {
            session_start();
        }
        if (!isset($_SESSION[self::PLUGIN_SESSION_KEY])) {
            $_SESSION[self::PLUGIN_SESSION_KEY] = [];
        }
    }

    private function stopSession()
    {
        $this->setCacheSession($_SESSION[self::PLUGIN_SESSION_KEY]);
        session_write_close();
    }

    private function getCacheSession()
    {
        $data = wp_cache_get('session', self::PLUGIN_SESSION_KEY);
        if (!$data) {
            return [];
        }
        return $data;
    }

    private function setCacheSession($data)
    {
        wp_cache_set('session', $data, self::PLUGIN_SESSION_KEY);
    }
}


# --- EOF
