<?php

namespace MLMSoft\admin;

use MLMSoft\core\MLMSoftPlugin;

class MLMSoftAdminPanel
{
    /**
     * @var MLMSoftAdminFrontend
     */
    private $frontend;

    public function __construct()
    {
        $this->frontend = MLMSoftAdminFrontend::getInstance();
        $this->registerHooks();
        $this->init();
    }

    private function init()
    {
        MLMSoftAdminApi::getInstance();
    }

    public function registerHooks()
    {
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('admin_menu', [$this, 'registerPages']);
    }

    public function registerPages()
    {
		/**
		 * Revising of the function with the addition of an action.
		 *
		 * @since 3.4.13
		 */
		 
		/**
        add_menu_page('MLM Soft', 'MLM Soft', 'manage_options', MLMSoftPlugin::PLUGIN_PREFIX . 'options_page', [$this, 'showAdminPage'], '', 5);
		// */

		$menu_slug = MLMSoftPlugin::PLUGIN_PREFIX . 'options_page';
		$capability = 'manage_options';
		
		$page_hook = add_menu_page(
			'MLM Soft', 
			'MLM Soft', 
			$capability, 
			$menu_slug,
			[$this, 'showAdminPage'], 
			'',
			5
		);
		
		$args = array(
			'menu_slug'  => $menu_slug,
			'page_hook'  => $page_hook,
			'capability' => $capability,
		);

		/**
		 * Fires after a top-level menu page is added.
		 *
		 * @since 3.4.13
		 *
		 * @param array $args Array of arguments.
		 */		
		do_action_ref_array('mlmsoft_admin_panel_register_pages', array( &$args ));
    }

    public function registerSettings()
    {
        add_settings_section(MLMSoftPlugin::PLUGIN_PREFIX . 'admin_panel', '', '', MLMSoftPlugin::PLUGIN_PREFIX . 'options_page');
    }

    public function showAdminPage()
    {
        $this->frontend->addScriptParams('adminParams', [
            'locale' => get_locale()
        ]);
        $this->frontend->enqueue();
        echo '<div id="app"></div>';
    }
}