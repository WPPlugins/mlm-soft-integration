<?php
/**
 * File: MLMSoftAdminExtraPanel.php
 *
 * Class MLMSoftAdminExtraPanel
 *
 * @since 3.9.0
 *
 * Changelog:
 *
 * 2025-03-12 Initial version
 * 2025-03-15 v.1.1.0
 *  - Added support for external modules to prevent conflicts.
 * 2025-11-14 v.1.2.0
 *  - Added Form Field panel
 *  - Refactoring API Inspect
 * 2025-11-24 v.1.3.0 
 *  - Added routing.
 * 2025-12-01 v.1.4.0 
 *  - Added Checkout options tab.
 *  - Woocommerce block support tab is deprecated.
 * 2025-12-04 v.1.5.0
 *  - Added new params for MLMSoftWooCheckoutSupportForm.
 */

namespace MLMSoft\admin;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\admin\MLMSoftAdminPanel;
use MLMSoft\admin\models\MLMSoftApiTestsForm;
use MLMSoft\admin\models\MLMSoftOnlineOfficeForm;
use MLMSoft\admin\models\MLMSoftWooCheckoutSupportForm;
use MLMSoft\admin\models\MLMSoftFormFieldsForm;
use MLMSoft\core\MLMSoftPlugin;

class MLMSoftAdminExtraPanel
{
    /**
     * Page slug suffix.
     */
    public const PAGE_SUFFIX = '_extra_options';
    
    /**
     * Nonce.
     */
    const NONCE_ACTION = 'mlmsoft-nonce';
    
    /**
     *
     */
    protected $version = '1.5.0';
    
    /**
     *
     */
    protected $forms;
    
    /**
     * @since 3.9.1
     */    
    protected $thirdPartyModules;
    
    /**
     *
     */
    public function __construct()
    {
        $this->setProps();
        $this->registerHooks();
    }

    /**
     *
     */
    public function setProps()
    {
        if ( is_null($this->forms) ) {
            
            $this->forms['onlineOfficeForm'] = [
                'class'  => 'MLMSoftOnlineOfficeForm',
                'params' => (new MLMSoftOnlineOfficeForm())->getParams()
            ];
            $this->forms['apiTestsForm'] = [
                'class'  => 'MLMSoftApiTestsForm',
                'params' => (new MLMSoftApiTestsForm())->getParams()
            ];
            /**
             * @since 3.15.5
             */            
            $this->forms['wooCheckoutSupportForm'] = [
                'class'  => 'MLMSoftWooCheckoutSupportForm',
                'params' => (new MLMSoftWooCheckoutSupportForm())->getParams()
            ];            
            /**
             * @since 3.15.0
             */
            $this->forms['formFieldsForm'] = [
                'class'  => 'MLMSoftFormFieldsForm',
                'params' => (new MLMSoftFormFieldsForm())->getParams()
            ];
        }
    }
    
    /**
     *
     */
    public function registerHooks()
    {
        /**
         *
         */
        add_action('mlmsoft_admin_panel_register_pages', [$this, 'registerAdminExtraPanelPages'], 4);
        
        /**
         *
         */
        add_action('admin_print_footer_scripts', [$this, 'printFooterScripts']); 

        /**
         * @since 3.9.1
         */
        add_action('admin_print_scripts', [$this, 'printScripts']); 

        /**
         *
         */        
        add_action('admin_print_styles', [$this, 'printStyles']);
        
        /**
         *
         */
        add_action(
            'wp_ajax_' . $this->getClassName() . '_process_ajax',
            [$this, 'processAjax']
        ); 
    }        

    /**
     *
     */
    public function registerAdminExtraPanelPages($args)
    {
        /**
         *
         */
        add_submenu_page(
            $args['menu_slug'], 
            'Extra options', 
            'Extra options',
            $args['capability'], 
            $args['menu_slug'].self::PAGE_SUFFIX,
            [$this, 'extraOptionsPageContent'],
        );        
    }

    /**
     *
     */
    public function extraOptionsPageContent()
    {
        $fileData = get_file_data(MLMSOFT_V3_PLUGIN_FILE, ['Version'=>'Version']);
        ?><div class="wrap">
            <h1 class="wp-heading-inline">MLM Soft Integration v.<?php echo $fileData['Version']; ?>. Extra options</h1>
            <hr class="wp-header-end">
            <div id="app-root">Loading...</div>
            <div class="field-wrapper nonce-field">
                <?php echo wp_nonce_field(self::NONCE_ACTION, '_wpnonce', true, false); ?>
            </div>
        </div><!-- .wrap --><?php
    }

    /**
     * @since 3.9.1
     */
    public function canStartScript(): bool
    {
        global $pagenow;
        
        if ( 'admin.php' !== $pagenow ) {
            return false;
        }
        
        if ( ! isset($_GET['page']) || $_GET['page'] !== MLMSoftPlugin::PLUGIN_PREFIX.'options_page'.self::PAGE_SUFFIX ) {
            return false;
        }
        
        return true;
    }

    /**
     * @since 3.9.1
     */
    public function printScripts()
    {
        if ( ! $this->canStartScript() ) {
            return;
        }
        
        /**
         * Deregister & dequeue internal scripts.
         */
        if ( 1 ) { 
            // @todo
            $internalScripts = [
                'svg-painter',
                'heartbeat',
            ];
            foreach( $internalScripts as $internalScript ) {
                wp_dequeue_script($internalScript);
                wp_deregister_script($internalScript);
            }
        }
        
        $modules = $this->getThirdPartyModules();
        
        if ( isset($modules['MONSTERINSIGHTS']) && $modules['MONSTERINSIGHTS'] ) {
            /**
             * Google Analytics for WordPress by MonsterInsights.
             * https://www.monsterinsights.com/
             */
            wp_dequeue_script('monsterinsights-admin-metabox-sitenotes-script');
            wp_dequeue_script('monsterinsights-admin-common-script');
            wp_dequeue_script('monsterinsights-vue-frontend');
        }
    }
    
    /**
     *
     */
    public function printFooterScripts()
    {
        if ( ! $this->canStartScript() ) {
            return;
        }
     
        $src = plugin_dir_url(MLMSOFT_V3_PLUGIN_FILE).'admin/assets/extraOptions/mlmsoft-extra-options.min.js';
        if ( defined('MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT') ) {
            /** @disregard */
            $src = home_url(MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT.'mlmsoft-extra-options.min.js');
        }

        $version = $this->version;
        if ( defined('MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT') ) {
            $version .= '-'.time();
        }

        $l10n = [
            'Payment from bonus account' => 'Payment from bonus account',
            'Error loading payment info' => 'Error loading payment info',
            'Save' => __('Save'),
        ];
        
        $forms = [];
        foreach( $this->forms as $formKey=>$data ) {
            $forms[$formKey] = $data['params'];
        }

        /**
         * @since 3.15.2
         */
        $extraOptionsPath = add_query_arg(
            [
                'page' => MLMSoftPlugin::PLUGIN_PREFIX.'options_page'.self::PAGE_SUFFIX
            ],
            admin_url('admin.php')
        );
        $extraOptionsPath = str_replace(home_url('/'), '', $extraOptionsPath);
         
        $data = [
            'version'         => $this->version,
            'scope'           => 'admin',
            'forms'           => $forms,
            'l10n'            => $l10n,
            'wpNonceId'       => '_wpnonce',
            'wpNonceSelector' => '#_wpnonce',
            'appStoreKey'     => 'mlmsoft/store/extraoptions',
            'processAjax'     => $this->getClassName().'_process_ajax',
            'ajaxurl'         => admin_url('admin-ajax.php'),
            'userRegisterUrl' => wc_get_page_permalink('myaccount').'?action=register',
            'externalScript'  => defined('MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT') ? true : false,
            'thirdPartyModules'          => $this->getThirdPartyModules(),
            'saveFormOptionClass'        => 'form__option',
            'locales'                    => ['en_US', 'ru_RU'],  // @since 3.15.2
            'defaultLocale'              => 'en_US',             // @since 3.15.2
            'extraOptionsPath'           => $extraOptionsPath,   // @since 3.15.2
            'checkoutCssPageExternalUrl' => add_query_arg(
                [
                    'page' => MLMSoftPlugin::PLUGIN_PREFIX.'options_page'.MLMSoftAdminPanel::CHECKOUT_CSS_PAGE_SUFFIX
                ], 
                'admin.php'
            )
        ];

        /**
         *
         */
        $data = apply_filters('mlmsoft_integration_admin_extra_panel_script_data', $data);
        
        wp_register_script(
            'mlmsoft-extra-panel',
            $src,
            [],
            $version,
            true
        );
        wp_enqueue_script('mlmsoft-extra-panel');
        wp_localize_script(
            'mlmsoft-extra-panel', 
            'MLMSIAdminExtraPanel', 
            $data
        );
    }

    /**
     *
     */
    public function printStyles()
    {
        if ( ! $this->canStartScript() ) {
            return;
        }
        
        $src = plugin_dir_url(MLMSOFT_V3_PLUGIN_FILE).'admin/assets/extraOptions/mlmsoft-extra-options.min.css';
        if ( defined('MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT') ) {
            /** @disregard */
            $src = home_url(MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT.'mlmsoft-extra-options.min.css');
        }       

        $version = $this->version;
        if ( defined('MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT') ) {
            $version .= '-'.time();
        }

        wp_enqueue_style( 
            'mlmsoft-extra-options',
            $src,
            [],
            $version, 
            'all'
        );
    }

    /**
     * @since 3.9.1
     */    
    public function getThirdPartyModules(): array
    {
        if ( is_null($this->thirdPartyModules) ) {
            $this->thirdPartyModules = [];
            $this->thirdPartyModules = [
                // Google Analytics for WordPress by MonsterInsights[https://www.monsterinsights.com]
                'MONSTERINSIGHTS' => defined('MONSTERINSIGHTS_VERSION') ? true : false,
            ];            
        }
        
        /**
         *
         */
        $this->thirdPartyModules = apply_filters('mlmsoft_integration_admin_extra_panel_third_party_modules', $this->thirdPartyModules);
        
        return $this->thirdPartyModules;
    }

    /**
     *
     */    
    public function getClassName(): string
    {
        return substr(strrchr(self::class, "\\"), 1);
    }
    
    /**
     *
     */
    public function processAjax()
    {
        $request = $_POST['request'];
        $response = array();	
        $response['response'] = ['result'=>'ok'];

        if ( is_string($request) ) {
            parse_str($request, $request);
        }

        if ( ! empty($request['nonce']) && false !== wp_verify_nonce($request['nonce'], self::NONCE_ACTION) ) {
                
            switch ( $request['action'] ) {
                case 'getTranslationItems__WIP':
                    // $items = get_option('mlmsoft_v3_translations');
                    // $response['response']['translationItems'] = $items;
                    break;
                case 'saveTranslationItem__WIP':
                    // $item = $request['item'];
                    // $items = get_option('mlmsoft_v3_translations');
                    
                    // error_log( print_r( json_decode($item), true ) );

                    // if ( empty($items) ) {
                        // $items = [];
                    // }
                    // $items[] = $item;
                    
                    // update_option('mlmsoft_v3_translations', $items, false);
                    
                    // $items1 = get_option('mlmsoft_v3_translations');
                    // error_log( print_r( '  $items1   LOG :: ', true ) );
                    // error_log( print_r( $items1, true ) );
                    
                    break;
                case 'ping':
                    $apiForm = new MLMSoftApiTestsForm();
                    $response['response']['connectionCheck'] = $apiForm->connectionCheck();
                    $response['response']['healthCheck'] = $apiForm->healthCheck();
                    break;
                case 'getAccountProperty':
                    $apiForm = new MLMSoftApiTestsForm();
                    $response['response']['accountProperty'] = $apiForm->getAccountProperty();
                    break;
                case 'saveFormFields':
                    $formName = '';
                    if ( isset($request['formName']) ) {
                        $formName = $request['formName'];
                    }

                    if ( ! empty($formName) && isset($this->forms[$formName]['class']) ) {
                        $class = 'MLMSoft\\admin\\models\\'.$this->forms[$formName]['class'];
                        $_response = (new $class())->saveFields($request);
                        if ( ! $_response ) {
                            $response['response']['result'] = 'error';
                        }
                    }
                    break;
                case '__test':
                default:
            }
            
        } else {
            $response['response']['result'] = 'error';
            $response['response']['message'] = 'Nonce is invalid';
        }
        
        if ( ! empty($response['response']) && $response['response']['result'] === 'error' ) {
            wp_send_json_error($response);
        }
        wp_send_json_success($response);	        
    }    
}

# --- EOF