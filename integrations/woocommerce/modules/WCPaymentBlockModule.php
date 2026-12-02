<?php
/**
 * File: WCPaymentBlockModule.php
 *
 * Class WCPaymentBlockModule
 *
 * @since 3.9.0
 */
 
namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\paymentGateways\eWalletBlock\MLMSoftEWalletBlockGateway;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\coupons\EWalletCouponMonitor;
use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;

/**
 * @since 3.52.0
 */
use MLMSoft\admin\MLMSoftAdminExtraPanel;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway;

class WCPaymentBlockModule
{
    /**
     * Handle of the inline script of the "Limited compatibility" hint.
     *
     * @since 3.52.0
     */
    public const BLOCK_SUPPORT_HINT_HANDLE = 'mlmsoft-wc-block-support-hint';

    /**
     * Constructor.
     *
     * @since 3.52.0 Without block support: the hint in the "Limited compatibility" popover of WooCommerce → Settings → Payments.
     */
    public function __construct()
    {
        if ( ! WCIntegrationOptions::getInstance()->wooCheckoutBlockSupportEnabled ) {
            if ( is_admin() ) {
                add_action('admin_enqueue_scripts', [$this, 'enqueueBlockSupportHint']);
            }
            return;
        }

        /**
         * @since 3.15.6
         */
        $this->registerPaymentGateways();
    }

    /**
     *
     */
    public function registerPaymentGateways()
    {
        /**
         * Hook the registration function to the 'woocommerce_blocks_payment_method_type_registration' action.
         * 
         * @see woocommerce\src\Blocks\Integrations\IntegrationRegistry.php
         */
        add_action(
            'woocommerce_blocks_payment_method_type_registration', [$this, 'paymentMethodRegistration']
        );
    }

    /**
     * @param IntegrationRegistry $payment_method_registry
     */
    public function paymentMethodRegistration($payment_method_registry)
    {
        $payment_method_registry->register(
            new MLMSoftEWalletBlockGateway
        );

        /**
         * @since 3.33.0
         */
        EWalletCouponMonitor::getInstance();
    }

    /**
     * WooCommerce → Settings → Payments (tab=checkout) marks E-Wallet "Limited compatibility" while the block support is
     * off: the gateway has no Checkout block integration (PaymentsController::get_gateway_ids_incompatible_with_checkout_block()).
     * The popover of that badge is rendered by WooCommerce React (settings-payments-main.js) with a fixed text and no hook,
     * so a small script adds a paragraph with the link to the MSI page where the support is enabled.
     *
     * The script relies on the WooCommerce markup: the list item `#{gateway id}`, the badge icon
     * `.woocommerce-status-badge__icon-container[aria-expanded="true"]`, the popover
     * `.woocommerce-status-badge-popover .components-popover__content-container` with the "Learn more" link to
     * `#incompatible-extensions`. If the markup changes, the paragraph is just not shown.
     *
     * @since 3.52.0
     *
     * @param string $hookSuffix
     *
     * @return void
     */
    public function enqueueBlockSupportHint($hookSuffix): void
    {
        if ( 'woocommerce_page_wc-settings' !== $hookSuffix ) {
            return;
        }
        
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if ( 'checkout' !== $tab || isset($_GET['section']) ) {
            return;
        }

        /**
         * The MSI settings pages need manage_options (MLMSoftAdminPanel); without it the link would lead nowhere.
         */
        if ( ! current_user_can('manage_options') ) {
            return;
        }

        $url = add_query_arg(
            ['page' => MLMSoftPlugin::PLUGIN_PREFIX . 'options_page' . MLMSoftAdminExtraPanel::PAGE_SUFFIX],
            admin_url('admin.php')
        ) . '#checkout';

        /**
         * The "↗" suffix is decorative, hidden from screen readers.
         */
        $link = sprintf(
            '<a href="%s">%s <span aria-hidden="true">&#8599;</span></a>',
            esc_url($url),
            esc_html('Extra options')
        );
        $html = str_replace('{{link}}', $link, esc_html('You can enable block editor support on the {{link}} page.'));

        $config = [
            'gatewayId' => MLMSoftEWalletGateway::GATEWAY_ID,
            'className' => 'mlmsoft-block-support-hint',
            'html'      => $html,
        ];

        $script = <<<'JS'
(function (cfg) {
    function MSIEWalletBlocksAddHint() {
        var item = document.getElementById(cfg.gatewayId);
        if (!item || !item.querySelector('.woocommerce-status-badge__icon-container[aria-expanded="true"]')) {
            return;
        }
        document.querySelectorAll('.woocommerce-status-badge-popover .components-popover__content-container').forEach(function (box) {
            if (box.querySelector('.' + cfg.className) || !box.querySelector('a[href*="incompatible-extensions"]')) {
                return;
            }
            var p = document.createElement('p');
            p.className = cfg.className;
            p.innerHTML = cfg.html;
            box.appendChild(p);
        });
    }
    function MSIEWalletBlocksStart() {
        new MutationObserver(MSIEWalletBlocksAddHint).observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['aria-expanded']
        });
    }
    if (document.body) {
        MSIEWalletBlocksStart();
    } else {
        document.addEventListener('DOMContentLoaded', MSIEWalletBlocksStart);
    }
})
JS;
        $script .= '(' . wp_json_encode($config) . ');';

        wp_register_script(self::BLOCK_SUPPORT_HINT_HANDLE, false, [], MLMSOFT_INTEGRATION_VERSION, true);
        wp_enqueue_script(self::BLOCK_SUPPORT_HINT_HANDLE);
        wp_add_inline_script(self::BLOCK_SUPPORT_HINT_HANDLE, $script);
    }
}

# --- EOF
