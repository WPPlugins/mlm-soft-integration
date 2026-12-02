<?php declare(strict_types=1); 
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
 *  - Added `Checkout` options tab.
 *  - Woocommerce block support tab is deprecated.
 * 2025-12-04 v.1.5.0
 *  - Added new params for MLMSoftWooCheckoutSupportForm.
 * 2026-01-10 v.1.6.0
 *  - Added `Translations` options tab.
 *  - Added MLMSoftPaymentModuleL10nForm.
 *  - Added `WPML Multilingual CMS` plugin to thirdPartyModules prop.
 * 2026-01-12 v.1.7.0
 *  - Assets code refactoring.
 * 2026-01-19 v.1.8.0
 *  - Assets code refactoring. 
 * 2026-02-04 v.1.9.0
 *  - Usage `zod` module.
 * 2026-03-12 v.1.10.0 @since 3.19.6
 *  - Added support Api error handling.
 * 2026-03-13 v.1.11.0 @since 3.19.7-RC1
 *  - Updated ErrorHandlingForm.tsx
 * 2026-03-15 v.1.12.0 @since 3.19.7
 *  - Assets code refactoring. 
 * 2026-04-12 v.14 @since 3.19.8
 *  - Added Get Queue Status button (API inspect tab).
 *  - Renamed selection items in the payment module drop-down list (Translations tab).
 *  - The `axios` module has been removed from the source code.
 * 2026-05-15 v.15 @since 3.20.0
 *  - Added ApiCachingForm.tsx
 *  - Added apiCachingSlice.ts
 * 2026-05-26 v.16 @since 3.21.0
 *  - Udpdate vite v.8, typescript v.6
 *  - Added AdminSettingsForm.tsx, adminSettingsSlice.ts, adminSettingsSlice.ts
 * 2026-05-29 v.17 @since 3.22.0
 *  - Added `logs_folder_description` option. [AdminSettingsForm.tsx]
 * 2026-07-13 v.18 @since 3.30.0
 *  - Added  RegisterFieldsForm.tsx, registerFieldsSlice.ts
 * 2026-10-07 v.19 @since 3.44.0
 *  - Added `woo_checkout_prevent_repeated_submission_of_paid_cart` option to WooCheckoutSupportForm.
 * 2026-10-11 v.20 @since 3.45.0
 *  - Added the country-flag phone field enhancement (select a country with a flag).
 */

namespace MLMSoft\admin;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// use stdClass;
use MLMSoft\admin\MLMSoftAdminPanel;
use MLMSoft\admin\models\MLMSoftApiTestsForm;
use MLMSoft\admin\models\MLMSoftApiCachingForm;
use MLMSoft\admin\models\MLMSoftOnlineOfficeForm;
use MLMSoft\admin\models\MLMSoftAdminSettingsForm;
use MLMSoft\admin\models\MLMSoftWooCheckoutSupportForm;
use MLMSoft\admin\models\MLMSoftFormFieldsForm;
use MLMSoft\admin\models\MLMSoftErrorHandlingForm;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\admin\models\MLMSoftRegisterFieldsForm;

/**
 * @since 3.16.0
 */
use MLMSoft\admin\models\MLMSoftPaymentModuleL10nForm;
// use Exception;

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
     * Nonce name.
     * 
     * @since 3.23.0
     */
    const NONCE_NAME = '_msi_nonce';

    /**
     * @var string
     */
    protected $version;
    
    /**
     * @var array
     */
    protected $forms;
    
    /**
     * @var array
     * 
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
             * @since 3.30.0 @deprecated
             */
            $this->forms['formFieldsForm'] = [
                'class'  => 'MLMSoftFormFieldsForm',
                'params' => (new MLMSoftFormFieldsForm())->getParams()
            ];
            /**
             * @since 3.30.0
             */
            $this->forms['registerFieldsForm'] = [
                'class'  => 'MLMSoftRegisterFieldsForm',
                'params' => null
            ];            
            /**
             * @since 3.16.0
             */
            $this->forms['paymentModuleL10nForm'] = [
                'class'  => 'MLMSoftPaymentModuleL10nForm',
                'params' => (new MLMSoftPaymentModuleL10nForm())->getParams()
            ];
            /**
             * @since 3.19.6
             */
            $this->forms['errorHandlingForm'] = [
                'class'  => 'MLMSoftErrorHandlingForm',
                'params' => null
            ];
            /**
             * @since 3.20.0
             */
            $this->forms['apiCachingForm'] = [
                'class'  => 'MLMSoftApiCachingForm',
                'params' => null
            ];
            /**
             * @since 3.21.0
             */
            $this->forms['adminSettingsForm'] = [
                'class'  => 'MLMSoftAdminSettingsForm',
                'params' => null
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
         * @since 3.17.2 Added new action.
         * 
         * add_action('admin_print_footer_scripts', [$this, 'printFooterScripts']); 
         * In some cases it does not work.
         * 
         * @see wp-admin\admin-footer.php
         */
        $hook_suffix = 'mlm-soft_page_'.MLMSoftPlugin::PLUGIN_PREFIX.'options_page'.self::PAGE_SUFFIX;        
        add_action("admin_print_footer_scripts-{$hook_suffix}", [$this, 'printFooterScripts']); 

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
     * @since 3.46.1
     */
    protected function getVersion()
    {
        if ( null === $this->version ) {
            $file = plugin_dir_path(MLMSOFT_V3_PLUGIN_FILE).'admin/assets/extraOptions/version.php';
            $this->version = is_readable($file) ? (string) include $file : '0';
        }
        return $this->version;
    }

    /**
     *
     */
    public function registerAdminExtraPanelPages(array $args): void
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
                <?php
                /**
                 * @since 3.23.0 Add unique nonce name.
                 */
                ?>
                <?php echo wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME, true, false); ?>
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
            $internalScripts = [
                'svg-painter',
                'heartbeat',
                'media-editor', // @since 3.23.0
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

        /**
         * @since 3.16.0
         */
        if ( isset($modules['WPML_Multilingual_CMS']) && $modules['WPML_Multilingual_CMS'] ) {
            /**
             * WPML Multilingual CMS.
             * https://wpml.org/
             * 
             * @see sitepress-multilingual-cms\classes\menu\ams-ate-console\class-wpml-tm-ams-ate-console-section.php
             */
            if ( class_exists('WPML_TM_AMS_ATE_Console_Section') ) {
                wp_dequeue_script( \WPML_TM_AMS_ATE_Console_Section::ATE_DASHBOARD_ID );
                /**
                 * @see <script id="eate_dashboard-init-js-after"> in page code.
                 * @since 3.19.6
                 */
                wp_dequeue_script('eate_dashboard-init');
            }
        }

        /**
         * @since 3.25.0
         */
        if ( isset($modules['MeaSoft_Delivery_Plugin']) && $modules['MeaSoft_Delivery_Plugin'] ) {
            /**
             * MeaSoft Delivery Plugin[http://courierexe.ru/integration.htm]
             * 
             * @see measoft\KC2008_order_form_template.php
             */
            if ( class_exists('KC2008_order_form_template') ) {
                wp_dequeue_script('KC2008-measoft-map-script');
                wp_dequeue_script('KC2008-order-form-script');
            }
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

        /**
         * @since 3.46.1
         */
        // $version = $this->version;
        $version = $this->getVersion();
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
        
        /**
         * @since 3.21.0
         */
        $user = wp_get_current_user();
        $roles = (array) $user->roles;

        $data = [
            // 'version'         => $this->version,
            'version'         => $this->getVersion(), // @since 3.46.1
            'scope'           => 'admin',
            'forms'           => $forms,
            'l10n'            => $l10n,
            'wpNonceId'       => self::NONCE_NAME,       // @since 3.23.0
            'wpNonceSelector' => '#'.self::NONCE_NAME,   // @since 3.23.0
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
            'userRoles'                  => $roles,              // @since 3.21.0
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

        /**
         * @since 3.30.0 Usage `wp_register_script_module` instead of `wp_register_script`.
         */
        /** @disregard */
        wp_register_script_module(
            'mlmsoft-extra-panel',
            $src,
            [],
            $version,
            [
                'in_footer' => true, // Only relevant to block themes.
            ]
        );

        /**
         * @since 3.30.0 Usage `wp_register_script` as data shim.
         */
        wp_register_script( 'mlmsoft-extra-panel-data-shim', false ); 
        wp_enqueue_script( 'mlmsoft-extra-panel-data-shim' );
        wp_localize_script( 'mlmsoft-extra-panel-data-shim', 'MLMSIAdminExtraPanel', $data );

        /**
         * 
         */
        wp_enqueue_script_module('mlmsoft-extra-panel');
    }

    /**
     *
     */
    public function printStyles()
    {
        if ( ! $this->canStartScript() ) {
            return;
        }

        /**
         * @since 3.25.0
         */
        $modules = $this->getThirdPartyModules();
        if ( isset($modules['MeaSoft_Delivery_Plugin']) && $modules['MeaSoft_Delivery_Plugin'] ) {
            /**
             * MeaSoft Delivery Plugin[http://courierexe.ru/integration.htm]
             * 
             * @see measoft\KC2008_order_form_template.php
             */
            if ( class_exists('KC2008_order_form_template') ) {
                wp_dequeue_style('KC2008-order-form-style');
            }
        }

        $src = plugin_dir_url(MLMSOFT_V3_PLUGIN_FILE).'admin/assets/extraOptions/mlmsoft-extra-options.min.css';
        if ( defined('MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT') ) {
            /** @disregard */
            $src = home_url(MLMSOFT_EXTERNAL_EXTRA_OPTIONS_SCRIPT.'mlmsoft-extra-options.min.css');
        }       

        /**
         * @since 3.46.1
         */
        // $version = $this->version;
        $version = $this->getVersion();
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
     * @since 3.17.2 Fixed setting `thirdPartyModules` prop.
     */    
    public function getThirdPartyModules(): array
    {
        if ( is_null($this->thirdPartyModules) ) {

            $this->thirdPartyModules = [];

            /**
             * Google Analytics for WordPress by MonsterInsights[https://www.monsterinsights.com]
             */
            $this->thirdPartyModules['MONSTERINSIGHTS'] = defined('MONSTERINSIGHTS_VERSION') ? true : false;

            /**
             * WPML Multilingual CMS[https://wpml.org/]
             * @since 3.16.0
             */
            $this->thirdPartyModules['WPML_Multilingual_CMS'] = defined('ICL_SITEPRESS_VERSION') ? true : false;


            /**
             * MeaSoft Delivery Plugin[http://courierexe.ru/integration.htm]
             * 
             * @since 3.25.0
             */
            $this->thirdPartyModules['MeaSoft_Delivery_Plugin'] = defined('KC2008_PLUGIN_VERSION') ? true : false;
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
                /**
                 * @since 3.30.0
                 */
                case 'registerFields/fetchOptions':
                    $form = new MLMSoftRegisterFieldsForm();
                    $response['response']['success'] = true;  
                    $response['response']['options'] = $form->getOptions();
                    // $response['response']['l10n']    = $form->getL10n();
                    break;                    
                case 'adminSettings/fetchOptions':
                    /**
                     * @since 3.21.0
                     */
                    $form = new MLMSoftAdminSettingsForm();
                    $response['response']['success'] = true;  
                    $response['response']['options'] = $form->getOptions();                    
                    $response['response']['l10n']    = $form->getL10n();
                    break;
                case 'adminSettings/fetchSendEmail':
                    /**
                     * @since 3.21.0
                     */
                    if ( empty( $request['email'] ) ) {
                        $response['response']['success'] = false;                          
                    } else {
                        $form = new MLMSoftAdminSettingsForm();
                        $form->sendEmail($request['email']);
                        $response['response']['success'] = true;
                    }
                    break;
                case 'apiCaching/fetchOptions':
                    /**
                     * @since 3.20.0
                     */
                    $form = new MLMSoftApiCachingForm();
                    $response['response']['success'] = true;  
                    $response['response']['options'] = $form->getOptions();
                    break;
                case 'errorHandling/fetchOptions':
                    /**
                     * @since 3.19.6
                     */
                    $form = new MLMSoftErrorHandlingForm();
                    $response['response']['success'] = true;  
                    $response['response']['options'] = $form->getOptions();
                    break;
                case 'maintenanceMode/fetchOptions':
                    // @todo
                    // $trustedUsers = [];
                    // $emails = ['zz@mail.ru', 'dd@yandex.ru'];
                    // foreach( $emails as $email ) {
                    //     $item = new stdClass();
                    //     $item->id    = uniqid();
                    //     $item->email = $email;
                    //     $trustedUsers[] = $item;
                    // }
                    // $options = new stdClass();
                    // $options->maintenanceModeEnabled = true;
                    // $options->trustedUsers           = $trustedUsers;
                    // $response['response']['options'] = $options;
                    $response['response']['success'] = true;  
                    $response['response']['options'] = '';
                    break;
                case 'getPaymentModuleL10nItems':
                    /**
                     * @since 3.16.0
                     */
                    // if ( 1 ) {
                    //     // @debug action
                    //     throw new Exception('Some get error');
                    // }
                    $form = new MLMSoftPaymentModuleL10nForm();
                    $response['response']['items'] = $form->getItems($request);
                    // if ( 1 ) {
                    //     // @debug action
                    //     $response['response']['result'] = 'error';
                    //     $response['response']['message'] = 'Error fetching data.' ;
                    // }
                    break;
                case 'savePaymentModuleL10nItem':
                    /**
                     * @since 3.16.0
                     */
                    $form = new MLMSoftPaymentModuleL10nForm();
                    if ( ! $form->saveTranslationItem($request) ) {
                        $response['response']['result'] = 'error';
                        $response['response']['message'] = 'Error saving data.';
                    }
                    // if ( 1 ) {
                    //     // @debug action
                    //     throw new Exception('Some save error');
                    // }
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
                case 'getQueueStatus':
                    /**
                     * @since 3.19.8
                     */
                    $apiForm = new MLMSoftApiTestsForm();
                    $status = $apiForm->getQueueStatus();
                    if ( false === $status ) {
                        $response['response']['result'] = 'error';
                        $response['response']['message'] = 'Incorrect request';
                    } else {
                        $response['response']['queueStatus'] = $status;
                    }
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
                    break;
                default:
                    /**
                     * @since 3.19.8
                     */
                    $response['response']['result'] = 'error';
                    $response['response']['message'] = 'Incorrect action';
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
