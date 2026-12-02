<?php declare(strict_types=1);
/**
 * File: MLMSoftMultipleCouponOrders.php
 *
 * Class MLMSoftMultipleCouponOrders
 *
 * Admin page: {{site_url}}/wp-admin/admin.php?page=mlmsoft_v3_report_multiple_coupon_orders
 * Lists orders from the last N months that have more than one coupon attached.
 * 
 * @since 3.48.4
 */

namespace MLMSoft\admin\reports;

defined('ABSPATH') || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;
use MLMSoft\core\MLMSoftPlugin;
use WC_Order;

if ( ! class_exists('MLMSoftMultipleCouponOrders') ) :

    class MLMSoftMultipleCouponOrders
    {
        const PAGE_SLUG     = MLMSoftPlugin::PLUGIN_PREFIX.'report_multiple_coupon_orders';
        const CAPABILITY    = 'administrator';
        const PER_PAGE      = 50;
        const MONTHS        = 1;
        const MAX_MONTHS    = 36;
        const CACHE_PREFIX  = 'msi_report_multiple_coupon_orders_ids_';
        const REFRESH_NONCE = 'msi-report-multiple-coupon-orders-refresh';

        /**
         * Constructor.
         */
        public function __construct()
        {
            /**
             * 
             */
            add_action('admin_menu', [$this, 'on__admin_menu'], 99);

            /**
             * 
             */
            add_filter('admin_title', [$this, 'filter__admin_title'], 10, 2);
        }

        /**
         * 
         */
        public function on__admin_menu()
        {
            add_submenu_page(
                null,
                'Orders with multiple coupons',
                'Multi-coupon orders',
                self::CAPABILITY,
                self::PAGE_SLUG,
                [$this, 'render_page']
            );
        }

        /**
         * @param string $admin_title
         * @param string $title
         */
        public function filter__admin_title($admin_title, $title)
        {
            $wpScreen = get_current_screen();

            if ( isset( $wpScreen->base ) && $wpScreen->base === 'admin_page_'.self::PAGE_SLUG ) {
                $admin_title = 'MLM Soft Integration report';
            }
            return $admin_title;
        }

        /**
         * SQL returning distinct (order_id, code) pairs of coupons attached to orders:
         * - coupon items of the order itself;
         * - coupons linked to the order via `mlmsoft_v3_order_id` meta (e-wallet coupons). Such a coupon
         *   may be cancelled/replaced and no longer be present in the order items.
         * Both parts are limited by date to keep the query fast: orders by creation date (first %s),
         * coupons by their creation date (second %s; coupon is created right before the order checkout).
         *
         * @param string $orders_table Orders table name: wc_orders (HPOS) or posts (legacy storage).
         * @param string $id_col       Order ID column with the `o.` alias, e.g. `o.id` or `o.ID`.
         * @param string $date_col     Order creation date (GMT) column with the `o.` alias.
         *
         * @return string SQL with two unprepared %s placeholders.
         */
        private function coupons_sql($orders_table, $id_col, $date_col)
        {
            global $wpdb;

            return "
                SELECT i.order_id, i.order_item_name AS code
                FROM {$orders_table} o
                INNER JOIN {$wpdb->prefix}woocommerce_order_items i ON i.order_id = {$id_col} AND i.order_item_type = 'coupon'
                WHERE {$date_col} >= %s
                UNION
                SELECT CAST(pm.meta_value AS UNSIGNED), p.post_title
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'mlmsoft_v3_order_id'
                WHERE p.post_type = 'shop_coupon' AND p.post_date_gmt >= %s
            ";
        }

        /**
         * Coupons linked to the given orders via `mlmsoft_v3_order_id` meta.
         * Returns [ order_id => [ [ 'id', 'code', 'status', 'amount', 'usage_count' ], ... ] ].
         *
         * @param int[] $order_ids Order IDs (the current page of the report).
         *
         * @return array
         */
        private function linked_coupons(array $order_ids)
        {
            global $wpdb;

            if ( empty($order_ids) ) {
                return [];
            }

            // String placeholders: comparing longtext meta_value with numbers would skip the index.
            $placeholders = implode(',', array_fill(0, count($order_ids), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_status, CAST(pm.meta_value AS UNSIGNED) AS order_id
                FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'shop_coupon'
                WHERE pm.meta_key = 'mlmsoft_v3_order_id' AND pm.meta_value IN ({$placeholders})
                ORDER BY p.ID",
                ...$order_ids
            ));

            $result = [];
            foreach ( $rows as $row ) {
                $result[ (int) $row->order_id ][] = [
                    'id'          => (int) $row->ID,
                    'code'        => $row->post_title,
                    'status'      => $row->post_status,
                    'amount'      => (float) get_post_meta((int) $row->ID, 'coupon_amount', true),
                    'usage_count' => (int) get_post_meta((int) $row->ID, 'usage_count', true),
                ];
            }

            return $result;
        }

        /**
         * Returns [ 'ids' => int[], 'time' => int ] — IDs of orders (newest first) created within
         * the last N months that have more than one coupon attached (see coupons_sql()).
         * The query is heavy (postmeta scan), so the result is cached for an hour (per months value).
         * On a DB error the result is not cached: 'error' contains the error message.
         *
         * @param int  $months  Report period: number of months back from now.
         * @param bool $refresh Ignore the cached result and run the query again.
         *
         * @return array
         */
        private function get_ids($months, $refresh = false)
        {
            global $wpdb;

            $cache_key = self::CACHE_PREFIX . $months;

            $cached = get_transient($cache_key);
            if ( ! $refresh && is_array($cached) ) {
                return $cached;
            }

            $ids = $this->query($months);
            if ( $wpdb->last_error ) {
                return [
                    'ids'   => [],
                    'time'  => time(),
                    'error' => $wpdb->last_error,
                ];
            }

            $result = [
                'ids'  => $ids,
                'time' => time(),
            ];
            set_transient($cache_key, $result, HOUR_IN_SECONDS);

            return $result;
        }

        /**
         * IDs of orders (newest first) with more than one coupon attached, without caching.
         * Works with both HPOS and legacy posts storage.
         *
         * @param int $months Report period: number of months back from now.
         *
         * @return int[]
         */
        private function query($months)
        {
            global $wpdb;

            $date_from = gmdate('Y-m-d H:i:s', strtotime('-' . $months . ' months'));

            $hpos = class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled();
            if ( $hpos ) {
                $orders_table = OrderUtil::get_table_for_orders();
                $id_col       = 'o.id';
                $date_col     = 'o.date_created_gmt';
                $where        = "o.type = 'shop_order'";
            } else {
                $orders_table = $wpdb->posts;
                $id_col       = 'o.ID';
                $date_col     = 'o.post_date_gmt';
                $where        = "o.post_type = 'shop_order'";
            }

            $status_col = $hpos ? 'o.status' : 'o.post_status';
            $where     .= " AND {$status_col} NOT IN ('trash', 'auto-draft', 'wc-checkout-draft', 'draft')";

            $coupons = $this->coupons_sql($orders_table, $id_col, $date_col);
            // Coupon may be created a bit earlier than the order it is used for.
            $coupons_from = gmdate('Y-m-d H:i:s', strtotime($date_from . ' UTC -1 day'));
            $date_args    = [$date_from, $coupons_from, $date_from];

            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT {$id_col}
                FROM {$orders_table} o
                INNER JOIN (
                    SELECT order_id
                    FROM ({$coupons}) oc
                    GROUP BY order_id
                    HAVING COUNT(*) > 1
                ) c ON c.order_id = {$id_col}
                WHERE {$where} AND {$date_col} >= %s
                ORDER BY {$date_col} DESC",
                ...$date_args
            ));

            return array_map('intval', $ids);
        }

        /**
         * Order coupon items first, then linked coupons that are not present in the order.
         * Returns [ code => [ 'id', 'code', 'linked', 'in_order' ] ].
         *
         * @param WC_Order $order  Order to collect coupons for.
         * @param array    $linked Coupons linked to this order, an item of linked_coupons() result.
         *
         * @return array
         */
        private function order_coupons(WC_Order $order, array $linked)
        {
            $order_codes = [];
            $coupons     = [];
            foreach ( $order->get_items('coupon') as $item ) {
                /** @disregard */
                $code = wc_strtolower($item->get_code());
                // Coupon ID is taken from the item's `coupon_info` meta ([id, code, type, amount]):
                // wc_get_coupon_id_by_code() searches by post_title without an index and is very slow here.
                $info = json_decode((string) $item->get_meta('coupon_info'), true);

                $id   = is_array($info) ? (int) ($info[0] ?? 0) : 0;

                $order_codes[]    = $code;
                $coupons[ $code ] = [
                    'id'       => $id,
                    'code'     => $code,
                    // false when the coupon has been deleted permanently.
                    'status'   => $id ? get_post_status($id) : false,
                    'linked'   => null,
                    'in_order' => true,
                ];
            }
            foreach ( $linked as $coupon ) {
                $code = wc_strtolower($coupon['code']);
                $coupons[ $code ] = [
                    'id'       => $coupon['id'],
                    'code'     => $code,
                    'status'   => $coupon['status'],
                    'linked'   => $coupon,
                    'in_order' => in_array($code, $order_codes, true),
                ];
            }

            return $coupons;
        }

        /**
         * Admin URL of the coupon: the edit screen, or the coupons Trash list searched by the code
         * for a trashed coupon (a trashed post can't be opened for editing).
         *
         * @param array $coupon An item of order_coupons() result.
         *
         * @return string Empty string when the coupon record doesn't exist.
         */
        private function coupon_url(array $coupon)
        {
            if ( ! $coupon['id'] || ! $coupon['status'] ) {
                return '';
            }

            if ( 'trash' === $coupon['status'] ) {
                return add_query_arg(
                    [
                        's'           => rawurlencode($coupon['code']),
                        'post_status' => 'trash',
                        'post_type'   => 'shop_coupon',
                    ],
                    admin_url('edit.php')
                );
            }

            return (string) get_edit_post_link($coupon['id']);
        }

        /**
         * 
         */
        public function render_page()
        {
            if ( ! current_user_can(self::CAPABILITY) ) {
                wp_die(esc_html__('Sorry, you are not allowed to access this page.'));
            }

            $months   = min(self::MAX_MONTHS, max(1, (int) ($_GET['months'] ?? self::MONTHS)));
            $order_id = absint($_GET['order_id'] ?? 0);

            if ( $order_id ) {
                // Single order mode: show the order regardless of its coupons count and date.
                $cached = null;
                $ids    = wc_get_order($order_id) instanceof WC_Order ? [$order_id] : [];
                $total  = count($ids);
                $page   = 1;
                $pages  = 0;
            } else {
                $refresh = isset($_GET['refresh']) && wp_verify_nonce((string) ($_GET['_wpnonce'] ?? ''), self::REFRESH_NONCE);
                $cached  = $this->get_ids($months, $refresh);
                $total   = count($cached['ids']);
                $page    = max(1, (int) ($_GET['paged'] ?? 1));
                $pages   = (int) ceil($total / self::PER_PAGE);
                $ids     = array_slice($cached['ids'], ($page - 1) * self::PER_PAGE, self::PER_PAGE);
            }
            $linked = $this->linked_coupons($ids);

            $refresh_url = wp_nonce_url(
                admin_url('admin.php?page=' . self::PAGE_SLUG . '&months=' . $months . '&refresh=1'),
                self::REFRESH_NONCE
            );
            ?>
            <div class="wrap">
                <h1 class="wp-heading-inline">MLM Soft Integration: orders with multiple coupons</h1>
                <a href="<?php echo esc_url($refresh_url); ?>" class="page-title-action">Refresh</a>
                <hr class="wp-header-end">

                <div class="msi-report-orders-filters">
                    <form method="get" class="msi-report-orders-filter">
                        <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>">
                        <input type="hidden" name="months" value="<?php echo (int) $months; ?>">
                        <label for="msi-report-orders-order-id">Order ID:</label>
                        <input type="number" id="msi-report-orders-order-id" name="order_id" class="regular-text msi-report-orders-order-id"
                            min="1" value="<?php echo $order_id ? (int) $order_id : ''; ?>" required>
                        <?php submit_button('Show', 'secondary', '', false); ?>
                    </form>

                    <form method="get" class="msi-report-orders-filter">
                        <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>">
                        <label for="msi-report-orders-months">Months:</label>
                        <input type="number" id="msi-report-orders-months" name="months" class="small-text"
                            min="1" max="<?php echo (int) self::MAX_MONTHS; ?>" value="<?php echo (int) $months; ?>">
                        <?php submit_button('Show', 'secondary', '', false); ?>
                    </form>
                </div>

                <?php if ( $order_id ) : ?>
                    <p>
                        Order #<?php echo (int) $order_id; ?>
                        (coupons in the order and e-wallet coupons linked to it, including cancelled ones).
                        <?php if ( empty($ids) ) : ?><strong>Order not found.</strong><?php endif; ?>
                    </p>
                <?php else : ?>
                    <p>
                        Orders created in the last <?php echo (int) $months; ?> months
                        that have more than one coupon attached
                        (coupons in the order and e-wallet coupons linked to it, including cancelled ones).
                        Found: <strong><?php echo (int) $total; ?></strong>.
                        Updated: <?php echo esc_html(wp_date('Y-m-d H:i', $cached['time'])); ?>
                    </p>
                <?php endif; ?>

                <?php if ( ! empty($cached['error']) ) : ?>
                    <div class="notice notice-error inline"><p>Database error: <?php echo esc_html($cached['error']); ?></p></div>
                <?php endif; ?>

                <style>
                    /* Pale green: keeps dark text, blue links and red labels readable. */
                    .msi-report-orders-table > tbody > tr:hover > td { background-color: #e6f4ea; }
                    .msi-report-orders-table .msi-coupon-id { color: #50575e; }
                    .msi-report-orders-filters { display: flex; flex-wrap: wrap; gap: 8px 24px; margin: 12px 0 0; }
                    .msi-report-orders-filters .msi-report-orders-order-id { width: 8em; }
                    /* @since 3.49.1 Order status badges, as in the WooCommerce orders list (woocommerce/assets/css/admin.css is not loaded on this page). */
                    .msi-report-orders-status .order-status { display: inline-flex; line-height: 2.5em; color: #454545; background: #e5e5e5; border-radius: 4px; border-bottom: 1px solid rgba(0,0,0,.05); margin: -.25em 0; cursor: inherit; white-space: nowrap; max-width: 100%; }
                    .msi-report-orders-status .order-status > span { margin: 0 1em; overflow: hidden; text-overflow: ellipsis; }
                    .msi-report-orders-status .order-status.status-completed { background: #c8d7e1; color: #003d66; }
                    .msi-report-orders-status .order-status.status-on-hold { background: #f8dda7; color: #573b00; }
                    .msi-report-orders-status .order-status.status-failed { background: #eba3a3; color: #570000; }
                    .msi-report-orders-status .order-status.status-processing { background: #c6e1c6; color: #2c4700; }
                    .msi-report-orders-status .order-status.status-trash { background: #eba3a3; color: #550202; }
                </style>

                <table class="widefat striped msi-report-orders-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Customer</th>
                            <th>Coupons</th>
                            <th>Discount</th>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ( empty($ids) ) : // @since 3.49.1 Cell class `msi-report-orders-empty`. ?>
                        <tr><td colspan="7" class="msi-report-orders-empty">No orders found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ( $ids as $order_id ) :
                        $order = wc_get_order($order_id);
                        if ( ! $order ) {
                            continue;
                        }
                        $customer = trim($order->get_formatted_billing_full_name());
                        $email    = $order->get_billing_email();
                        $date     = $order->get_date_created();
                        /** @disregard */
                        $coupons  = $this->order_coupons($order, $linked[ $order_id ] ?? []);

                        /**
                         * @since 3.49.1 Cell classes `msi-report-orders-{order|date|status|customer|coupons|discount|total}`,
                         *                   the order status is shown as a WooCommerce `order-status` badge.
                         */
                        ?>
                        <tr>
                            <td class="msi-report-orders-order">
                                <a href="<?php echo esc_url($order->get_edit_order_url()); ?>" target="_blank">
                                    #<?php echo esc_html($order->get_order_number()); ?>
                                </a>
                            </td>
                            <td class="msi-report-orders-date"><?php echo $date ? esc_html($date->date_i18n('Y-m-d H:i')) : ''; ?></td>
                            <td class="msi-report-orders-status">
                                <mark class="order-status status-<?php echo esc_attr($order->get_status()); ?>"><span><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></span></mark>
                            </td>
                            <td class="msi-report-orders-customer">
                                <?php echo esc_html($customer); ?>
                                <?php if ( $email ) : ?><br><small><?php echo esc_html($email); ?></small><?php endif; ?>
                            </td>
                            <td class="msi-report-orders-coupons">
                                <?php foreach ( $coupons as $coupon ) :
                                    $coupon_url = $this->coupon_url($coupon);
                                    ?>
                                    <div>
                                        <?php if ( $coupon['id'] ) : ?>
                                            <span class="msi-coupon-id">#<?php echo (int) $coupon['id']; ?></span>
                                        <?php endif; ?>
                                        <?php if ( $coupon_url ) : ?>
                                            <a href="<?php echo esc_url($coupon_url); ?>" target="_blank"><?php echo esc_html($coupon['code']); ?></a>
                                        <?php else : ?>
                                            <?php echo esc_html($coupon['code']); ?>
                                        <?php endif; ?>
                                        <?php if ( $coupon['linked'] ) : ?>
                                            <small>
                                                (<?php echo wp_kses_post(wc_price($coupon['linked']['amount'], ['currency' => $order->get_currency()])); ?>,
                                                used: <?php echo (int) $coupon['linked']['usage_count']; ?>)
                                            </small>
                                        <?php endif; ?>
                                        <?php if ( 'trash' === $coupon['status'] ) : ?>
                                            <strong style="color:#b32d2e;">in Trash;</strong>
                                        <?php endif; ?>
                                        <?php if ( ! $coupon['in_order'] ) : ?>
                                            <strong style="color:#b32d2e;">not in order</strong>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </td>
                            <td class="msi-report-orders-discount"><?php echo wp_kses_post(wc_price($order->get_total_discount(), ['currency' => $order->get_currency()])); ?></td>
                            <td class="msi-report-orders-total"><?php echo wp_kses_post($order->get_formatted_order_total()); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <?php if ( $pages > 1 ) : ?>
                    <div class="tablenav bottom">
                        <div class="tablenav-pages">
                            <?php
                            echo wp_kses_post(paginate_links([
                                'base'    => add_query_arg('paged', '%#%'),
                                'format'  => '',
                                'current' => $page,
                                'total'   => $pages,
                            ]));
                            ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <?php
        }
    }   // end class.

endif;

# --- EOF---
