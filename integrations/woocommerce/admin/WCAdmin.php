<?php
/**
 * File: WCAdmin.php
 */

namespace MLMSoft\integrations\woocommerce\admin;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\MLMSoftOptions;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\models\order\MLMSoftWCOrder;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogger;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\logger\MLMSoftCouponLogEntry;

class WCAdmin
{
    /**
     * @var WCIntegrationOptions
     */
    private $options;

    /**
     * WCAdmin constructor.
     * @param WCIntegrationOptions $options
     */
    public function __construct($options)
    {
        $this->options = $options;
        WCAdminApi::getInstance();

        add_action('woocommerce_product_options_general_product_data', [$this, 'showProductVolumeFields'], 10, 0);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductVolumeMeta'], 10, 1);

        /**
         * Show a "Total {field name}" row for every configured `volume` type
         * product field in the order items metabox on the order editing page.
         * @see woocommerce\includes\admin\meta-boxes\views\html-order-items.php
         * 
         * @since 3.14.0
         * @since 3.32.0 Renders one row per configured volume field (using the alias
         *               and name from `volume_product_fields`) instead of a single
         *               row hardcoded to the `PV` alias.
         */
        add_action('woocommerce_admin_order_totals_after_total', [$this, 'showOrderVolumeTotals']);

        /**
         * Modifying columns on the page https://site/wp-admin/edit.php?post_type=shop_coupon
         *
         * @since 3.19.2
         * 
         * @see wp-admin\includes\class-wp-posts-list-table.php
         */
        add_action( 
            "manage_shop_coupon_posts_custom_column",
            [$this, 'manageUsageColumn'],
            100, 2
        );

        /**
         * Modifying columns on the page https://site/wp-admin/edit.php?post_type=shop_coupon
         *
         * @since 3.20.3
         * 
         * @see wp-admin\includes\class-wp-posts-list-table.php
         */
        add_action( 
            "manage_shop_coupon_posts_custom_column",
            [$this, 'manageDescriptionColumn'],
            100, 2
        );

        /**
         * Modifying columns on the page https://site/wp-admin/edit.php?post_type=shop_coupon
         *
         * @since 3.24.0
         * 
         * @see wp-admin\includes\class-wp-posts-list-table.php
         */
        add_action( 
            "manage_shop_coupon_posts_custom_column",
            [$this, 'manageDescriptionColumnCouponLog'],
            100, 2
        );        
    }

    /**
     * @since 3.24.0
     */
    /** @disregard Parameter $column_name, $coupon_id has no type information available.*/
    public function manageDescriptionColumnCouponLog($column_name, $coupon_id)
    {
        if ( ! current_user_can('administrator') ) {
            return;
        }

        if ( 'description' !== $column_name ) {
            return;
        }

        $couponCode = wc_get_coupon_code_by_id($coupon_id);

        if ( empty($couponCode) ) {
            /**
             * If coupon code is empty then try to finding it in trash.
             */
            $status = get_post_field('post_status', $coupon_id);
            if ( 'trash' == $status ) {
                $couponCode = get_post_field('post_title', $coupon_id);
            }
        }

        if ( empty($couponCode) ) {
            return;       
        }

        if ( ! EWalletCoupon::isEWalletCoupon($couponCode) ) {
            return;
        }

        static $logger;
        if ( is_null($logger) ) {
            $logger = new MLMSoftCouponLogger();    
        }    
        $logEntries = $logger->getCouponLogs($couponCode);
            
        if ( empty($logEntries) ) {
            return;
        }

        $log = [];
        $log[] = '<hr />';
        $log[] = '<div class="accordion">';
        $log[] =    '<details name="accordion-'.$couponCode.'">';
        $log[] =        '<summary style="margin-bottom: .5rem; cursor:pointer;">Coupon log ('.count($logEntries).')</summary>';
        $log[] =        '<div class="content entries-table" style="display: grid;grid-template-columns: max-content max-content auto;gap: .5rem 1rem;">';
        foreach( $logEntries as $key=>$logEntry ) {
            if ( $key == 0 ) {
                $log[] =    '<div class="entry-col">User account ID</div>';
                $log[] =    '<div class="entry-col" style="white-space:nowrap;font-weight:600;">'.$this->getProjectAccountLink($logEntry).'</div>';
                $log[] =    '<div class="entry-col"></div>';
            }
            $log[] =        '<div class="entry-col">'.$logEntry->get_action_id().'</div>';
            $log[] =        '<div class="entry-col" style="white-space:nowrap;font-weight:600;" title="'.$logEntry->get_message().'">'.$logEntry->get_excerpt().'</div>';
            $log[] =        '<div class="entry-col" style="white-space:nowrap;font-weight:600;">'.$logEntry->get_date_local().'</div>';
        } 
        $log[] =        '</div>';
        $log[] =    '</details>';
        $log[] = '</div><!-- .accordion -->';
        echo implode('', $log);                
    }

    /**
     * @since 3.24.0
     */
    protected function getProjectAccountLink(MLMSoftCouponLogEntry $logEntry): string
    {
        static $projectUrl = null;
        if ( is_null($projectUrl) ) {
            $opts = MLMSoftOptions::getInstance();
            $projectUrl = $opts->projectUrl;
        }
        
        if ( empty($projectUrl) ) {
            return $logEntry->get_account_id();
        }

        return '<a href="'.$projectUrl.'/account/wallet?id='.$logEntry->get_account_id().'" target="_blank">'.$logEntry->get_account_id().'</a>';
    }

    /**
     * @since 3.20.3
     */
    /** @disregard Parameter $column_name, $coupon_id has no type information available.*/
    public function manageDescriptionColumn($column_name, $coupon_id)
    {
        if ( ! current_user_can('administrator') ) {
            return;
        }

        if ( 'description' !== $column_name ) {
            return;
        }

        $couponCode = wc_get_coupon_code_by_id($coupon_id);

        if ( empty($couponCode) ) {
            /**
             * If coupon code is empty then try to finding it in trash.
             */
            $status = get_post_field('post_status', $coupon_id);
            if ( 'trash' == $status ) {
                $couponCode = get_post_field('post_title', $coupon_id);
            }
        }

        if ( empty($couponCode) ) {
            return;       
        }

        if ( ! EWalletCoupon::isEWalletCoupon($couponCode) ) {
            return;
        }

        $backtrace = get_post_meta(
            $coupon_id,
            EWalletCoupon::BACKTRACE_COUPON_CANCEL_PAY_BONUSES_KEY,
            true
        );  
        
        if ( empty($backtrace) ) {
            return;
        }

        $log = [];
        $log[] = '<hr />';        
        $log[] = '<div class="accordion-'.$couponCode.'">';
        $log[] =    '<details name="accordion">';
        $log[] =        '<summary style="margin-bottom: .5rem; cursor:pointer;">Backtrace log</summary>';
        $log[] =        '<div class="content log-table" style="">';
        foreach( $backtrace as $key=>$line ) {
            if ( empty($line) ) {
                continue;
            }
            $log[] =        '<div class="log-col" style="white-space:nowrap;font-weight:600;">'.$line.'</div>';
        }
        $log[] =        '</div>';
        $log[] =    '</details>';
        $log[] = '</div><!-- .accordion -->';

        echo implode('', $log);
    }

    /**
     * @since 3.19.2
     */
    /** @disregard Parameter $column_name, $coupon_id has no type information available.*/
    public function manageUsageColumn($column_name, $coupon_id)
    {
        if ( 'usage' !== $column_name ) {
            return;
        }
        
        $trashedCoupon = false;

        $couponCode = wc_get_coupon_code_by_id($coupon_id);

        if ( empty($couponCode) ) {
            /**
             * If coupon code is empty then try to finding it in trash.
             */
            $status = get_post_field('post_status', $coupon_id);
            if ( 'trash' == $status ) {
                $trashedCoupon = true;
                $couponCode = get_post_field('post_title', $coupon_id);
            }
        }

        if ( empty($couponCode) ) {
            return;       
        }

        if ( ! EWalletCoupon::isEWalletCoupon($couponCode) ) {
            return;
        }

        if ( $trashedCoupon ) {
            $orderId = get_post_meta($coupon_id, EWalletCoupon::ORDER_ID_META_KEY, true);  
        } else {
            $coupon = new EWalletCoupon($couponCode);
            $orderId = $coupon->getOrderId();
        }

        if ( ! empty($orderId) && (int) $orderId > 0 ) {
            echo '<br />' . $this->getOrderLink($orderId);
        }
    }

    /**
     * @since 3.19.2
     */
    protected function getOrderLink( string | int $orderId ): string
    {
        /**
         * Ex: https://site/wp-admin/admin.php?page=wc-orders&action=edit&id=2370
         */
        $url = add_query_arg(
            [
                'page' => 'wc-orders',
                'action' => 'edit',
                'id' => $orderId
            ],
            admin_url('admin.php')
        );
    
        $link = '<a href="'.$url.'" target="_blank">' . __('Order', 'woocommerce') . ' #' . $orderId.'</a>';
        
        return $link;
    }

    /**
     * Renders a "Total {field name}" row for every product field of type
     * `volume` configured in `volume_product_fields` (CV, RV, PV, or any other
     * project-specific alias), using the values aggregated by
     * {@see MLMSoftWCOrder::getVolumeTotals()} — the same method used to build
     * the payload sent to NRM, so the admin screen and NRM always agree.
     *
     * Fields of type `status` (e.g. `ProductType`, `IsCommissionable`) are not
     * "totals" in the volume sense (they are aggregated as a max, not a sum)
     * and are intentionally not rendered here.
     *
     * @param int $orderId
     * 
     * @since 3.14.0
     * @since 3.32.0 Renders one row per configured volume field instead of a
     *               single row hardcoded to the `PV` alias.
     */
    public function showOrderVolumeTotals($orderId)
    { 
        $order = new MLMSoftWCOrder($orderId);
        if ( ! $order->hasVolumeProductFields() ) {
            return;
        }

        $volumeTotals = $order->getVolumeTotals();
        $productVolumeFields = $this->options->volumeProductFields;

        foreach ( $productVolumeFields as $field ) {
            if ( WCIntegration::PRODUCT_VOLUME_TYPE_VOLUME !== $field['type'] ) {
                continue;
            }

            $alias = $field['volumeProperty'];
            $label = ! empty( $field['name'] ) ? $field['name'] : $alias;
            $total = $volumeTotals[ $alias ] ?? 0;
            /**
             * @since 3.32.0 Changed classes for label and total.
             */
            ?>
            <tr>
                <td class="label label-highlight label-volume-total label-volume-total-<?php echo esc_attr( sanitize_html_class( $alias ) ); ?>">
                    <?php echo esc_html( sprintf( MLMSoftPlugin::translate( 'Total %s' ), __( $label, 'mlmsoft-integration' ) ) ); ?>:
                </td>
                <td width="1%"></td>
                <td class="total volume-total amount volume-total-<?php echo esc_attr( sanitize_html_class( $alias ) ); ?>">
                    <?php echo esc_html( $total ); ?>
                </td>
            </tr>
            <?php
        }
    }

    /**
     * 
     */
    public function showProductVolumeFields()
    {
        $productVolumeFields = $this->options->volumeProductFields;

        foreach ($productVolumeFields as $field) {
            $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $field['volumeProperty'];
            echo '<div class="options_group ' . $alias . '" style="background-color: #e3f2ff;">';
            $args = array(
                'id' => $alias,
                'label' => __($field['name'], 'mlmsoft-integration'),
                'placeholder' => __($field['name'], 'mlmsoft-integration'),
                'type' => 'number',
                'desc' => __($field['name'], 'mlmsoft-integration'),
                'desc_tip' => true,
                'custom_attributes' => array(
                    'step' => '0.1',
                    'min' => '0'
                )
            );
            woocommerce_wp_text_input($args);
            echo '</div>';
        }
    }

    /**
     * 
     */
    /** @disregard Parameter $post_id has no type information available.*/
    public function saveProductVolumeMeta($post_id)
    {
        $productVolumeFields = $this->options->volumeProductFields;

        $product = wc_get_product($post_id);
        foreach ($productVolumeFields as $field) {
            $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $field['volumeProperty'];
            $productVolumeValue = isset($_POST[$alias]) ? $_POST[$alias] : '';
            $product->update_meta_data($alias, sanitize_text_field($productVolumeValue));
        }
        $product->save();
    }
}

# --- EOF
