<?php declare(strict_types=1); 
/**
 * File: EWalletCouponFrontend.php
 */
namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\coupons;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use HttpException;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\components\admin\AdminComponentLoader;
use MLMSoft\core\models\user\MLMSoftRemoteUser;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\traits\SingletonTrait;
use WC_Coupon;
use WP_User;
use MLMSoft\core\MLMSoftOptions;

class EWalletCouponFrontend
{
    use SingletonTrait;

    public const E_WALLET_COUPON_DATA_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'e-wallet-coupon';
    public const E_WALLET_COUPON_DATA_PANEL_TARGET = MLMSoftPlugin::PLUGIN_PREFIX . 'e-wallet-info';

    /** @var AdminComponentLoader */
    private $adminComponentLoader;

    /**
     * @since 3.9.3
     * @var string
     */
    private $couponPostType = 'shop_coupon';
    
    /**
     * @since 3.9.3
     * @var string
     */
    private $manageCouponRole = 'administrator';

    /**
     * @since 3.9.3
     * @var array
     */
    private $currentUserRoles;

    public function __construct()
    {
        add_filter('woocommerce_coupon_data_tabs', [$this, 'addDataTab']);
        add_action('woocommerce_coupon_data_panels', [$this, 'addCouponDataPanel'], 1, 2);

        /**
         * @since 3.9.3
         *
         * @see wp-admin\includes\class-wp-posts-list-table.php
         */
        add_action('post_row_actions', [$this, 'manageCouponActions'], 10, 2);
        
        /**
         * @since 3.9.4
         */
        add_action('admin_print_footer_scripts', [$this, 'printFooterScripts']); 

        $this->adminComponentLoader = new AdminComponentLoader();
    }

    /**
     * @since 3.9.4
     */
    public function printFooterScripts()
    {
        global $post, $pagenow;

        if ( ! in_array($pagenow, ['post.php']) ) {
            return;
        }
 
        if ($post->post_type !== $this->couponPostType) {
            return;
        }
 
        if ( ! EWalletCoupon::isEWalletCoupon($post->post_name) ) {
            /**
             * Coupon is not connected to the e-wallet.
             */
            return;
        }

        $coupon = new WC_Coupon($post->post_name);

        if ( $this->hasUserManageCouponRole() && $coupon->get_usage_count() < $coupon->get_usage_limit() ) {
            return;
        }

        /**
         * @since 3.9.5
         */
        $removeElems = [
            '#major-publishing-actions', 
            '.edit-post-status', 
            '.edit-visibility', 
            '.edit-timestamp', 
            '#free_shipping', 
            '#minor-publishing>div:first-child'
        ];
        if ( ! $this->hasUserManageCouponRole() ) {
            $removeElems[] = '#usage_restriction_coupon_data';
            $removeElems[] = '#usage_limit_coupon_data';
        }
        $removeElems = '"'.implode('","', $removeElems).'"'; 
		?>
<script type='text/javascript'>
    /* <![CDATA[ */
    if ('function' === typeof jQuery) {
        let removeElems = [<?php echo $removeElems; ?>];
        removeElems.map((elem)=>{jQuery(elem).remove()});
        let disableElems = ['#title','#discount_type','#coupon_amount','#expiry_date'];
        disableElems.map((elem)=>{jQuery(elem).attr('disabled',true).css({'color':'#000'})});
    }
    /* ]]> */
</script><?php    
    
    }

    /**
     * @since 3.9.3
     */
    public function hasUserManageCouponRole(): bool
    {
        if ( is_null($this->currentUserRoles) ) {
            $user = wp_get_current_user();
            $this->currentUserRoles = (array) $user->roles;
        }

        if ( in_array($this->manageCouponRole, $this->currentUserRoles) ) {
            return true;
        }
        
        return false;
    }

    /**
     * @since 3.9.3
     */
    public function manageCouponActions($actions, $post)
    {
        if ( $this->couponPostType !== $post->post_type ) {
            return $actions;
        }
        
        if ( ! EWalletCoupon::isEWalletCoupon($post->post_name) ) {
            /**
             * Coupon is not connected to the e-wallet.
             */
            return $actions;
        }            

        if ( ! $this->hasUserManageCouponRole() ) {

            unset($actions['trash']);

            /**
             * Don't delete permanently coupon from trash.
             * 
             * @since 3.19.4
             */
            unset($actions['delete']); 
            return $actions;
        } 

        $coupon = new EWalletCoupon($post->post_name);

        /**
         * If the coupon was created with an amount equal to 0, then you need to give the option to delete it.
         * 
         * @since 3.10.0
         */
        if ( floatval( $coupon->get_amount() ) == 0 ) {
            return $actions;
        }
        
        if ( $coupon->get_usage_count() >= $coupon->get_usage_limit() ) {
            unset($actions['trash']);
            return $actions;
        }
        
        return $actions;
    }

    /**
     * @param array $data
     */
    public function addDataTab($data)
    {
        /**
         * @since 3.9.3
         */
        if ( ! $this->hasUserManageCouponRole() ) {
            unset($data['usage_restriction']);
            unset($data['usage_limit']);
        }
                
        $data[self::E_WALLET_COUPON_DATA_KEY] = [
            'label' => MLMSoftPlugin::translate('EWallet info'),
            'target' => self::E_WALLET_COUPON_DATA_PANEL_TARGET,
            'class' => '',
        ];
        
        return $data;
    }

    /**
     * @param $couponId
     * @param WC_Coupon $coupon
     * @throws HttpException
     */
    public function addCouponDataPanel($couponId, $coupon)
    {
        echo '<div id="' . self::E_WALLET_COUPON_DATA_PANEL_TARGET . '" class="panel woocommerce_options_panel">';
        if (!EWalletCoupon::isEWalletCoupon($coupon->get_code())) {
            echo '<div style="margin: 10px">' . MLMSoftPlugin::translate('Coupon is not connected to the e-wallet') . '</div>';
        } else {
            $coupon = new EWalletCoupon($coupon->get_code());
            
            if ( ! $coupon->getAccountId() ) {
                echo '<div style="margin: 10px">' . MLMSoftPlugin::translate('Account ID not found in the coupon (old version)') . '</div>';
            } else {
                
                /**
                 * @since 3.9.3
                 * @since 3.49.1 Added check for `order_id` meta.
                 */
                if ( 
                    $this->hasUserManageCouponRole() 
                    && 
                    $coupon->get_usage_count() < $coupon->get_usage_limit()
                    && 
                    empty($coupon->getOrderId())
                ) {
                    $this->showInfo($coupon);
                } else {
                    $this->generateCouponInfo($coupon);
                }
            }
        }
        echo '</div>';
    }

    /**
     * Short coupon info: a card with a definition list.
     *
     * @since 3.49.1
     *
     * @param EWalletCoupon $coupon
     */
    public function generateCouponInfo($coupon)
    {
        $data = $this->getCouponInfoData($coupon);
        $empty = '<span class="msi-coupon-info__empty">—</span>';

        $rows = [
            [
                'key'   => 'wallet',
                'icon'  => 'dashicons-money-alt',
                'label' => MLMSoftPlugin::translate('EWallet'),
                'value' => empty($data['wallet'])
                    ? $empty
                    : esc_html($data['wallet']['title']) . ' <span class="msi-coupon-info__tag">' . esc_html($data['wallet']['currency_id']) . '</span>',
            ],
            [
                'key'   => 'account',
                'icon'  => 'dashicons-groups',
                'label' => MLMSoftPlugin::translate('Account'),
                'value' => $this->renderCouponInfoAccount($data, $empty),
            ],
            [
                'key'   => 'wp-user',
                'icon'  => 'dashicons-admin-users',
                'label' => MLMSoftPlugin::translate('WP user'),
                'value' => $this->renderCouponInfoWPUser($data, $empty),
            ],
            [
                'key'   => 'order',
                'icon'  => 'dashicons-cart',
                'label' => __('Order', 'woocommerce'),
                'value' => $this->renderCouponInfoOrder($data, $empty),
            ],
            [
                'key'   => 'payment',
                'icon'  => 'dashicons-yes-alt',
                'label' => __('Payment', 'woocommerce'),
                'value' => $data['orderId'] > 0
                    ? '<span class="msi-coupon-info__paid">' . esc_html(MLMSoftPlugin::translate('Paid')) . '</span> '
                        . '<strong>' . esc_html(trim($this->formatCouponInfoAmount($data['payAmount']) . ' ' . $data['currencyId'])) . '</strong>'
                    : $empty,
            ],
        ];

        $this->printCouponInfoStyles();
        $this->printCouponInfoCard($data, $rows);
    }

    /**
     * Collects the data displayed by `generateCouponInfo()`.
     *
     * @since 3.49.1
     *
     * @param EWalletCoupon $coupon
     */
    protected function getCouponInfoData($coupon): array
    {
        $data = [
            'orderId'     => (int) $coupon->getOrderId(),
            'accountId'   => '',
            'account'     => null,
            'accountLink' => '',
            'wallet'      => [],
            'currencyId'  => '',
            'payAmount'   => '',
            'orderUrl'    => '',
            'orderStatus' => '',
            'orderStatusLabel' => '',
            /**
             * How the coupon relates to the order from `mlmsoft_v3_order_id`:
             * `attached` — the order carries the coupon;
             * `detached` — the order exists, but no longer carries the coupon (orphaned, @see NWP-183);
             * `missing`  — the order is not found.
             */
            'orderLink'   => '',
            /**
             * Orphaned e-wallet coupons of the same order, filled for an `attached` coupon only.
             * Each item: `code`, `url`, `trashed`.
             */
            'orphans'     => [],
        ];

        if ( $data['orderId'] <= 0 ) {
            return $data;
        }

        $accountId = (string) $coupon->getAccountId();
        $data['accountId'] = $accountId;
        $data['payAmount'] = $coupon->getPayAmount();

        try {
            $remoteUser = MLMSoftRemoteUser::loadByAccountId($accountId);
        } catch (Exception $exception) {
            $remoteUser = false;
        }

        if ( $remoteUser ) {
            $data['account']     = $remoteUser->getAccount();
            $data['accountLink'] = $this->getProjectAccountLink($data['account']);
        }

        try {
            $wallets = MLMSoftPlugin::getInstance()->api3->get("account/$accountId/wallet");
        } catch (Exception $exception) {
            $wallets = [];
        }

        $walletId = $coupon->getWalletId();
        foreach ($wallets as $wallet) {
            if ($wallet['id'] == $walletId) {
                $data['wallet']     = $wallet;
                $data['currencyId'] = $wallet['currency_id'];
                break;
            }
        }

        $order = wc_get_order($data['orderId']);
        if ( $order ) {
            /**
             * @see MLM-4178 HPOS-compatible order link.
             */
            $data['orderUrl'] = add_query_arg(
                [
                    'page'   => 'wc-orders',
                    'action' => 'edit',
                    'id'     => $data['orderId']
                ],
                admin_url('admin.php')
            );

            $orderStatus   = $order->get_status(null);
            $orderStatuses = wc_get_order_statuses();
            $data['orderStatus'] = $orderStatus;

            if ( isset($orderStatuses[$orderStatus]) ) {
                $data['orderStatusLabel'] = $orderStatuses[$orderStatus];
            } else if ( isset($orderStatuses['wc-'.$orderStatus]) ) {
                $data['orderStatusLabel'] = $orderStatuses['wc-'.$orderStatus];
            }

            /**
             * Coupons orphaned before 3.49.0 keep the order id, while the resumed order carries
             * another coupon. Compared case-insensitively, as `releaseDetachedCoupons()` does.
             *
             * @see \MLMSoft\integrations\woocommerce\paymentGateways\eWallet\modules\EWalletOrderModule::releaseDetachedCoupons()
             */
            $orderCodes = array_map('wc_strtolower', $order->get_coupon_codes());
            $data['orderLink'] = in_array(wc_strtolower($coupon->get_code()), $orderCodes, true) ? 'attached' : 'detached';

            if ( 'attached' === $data['orderLink'] ) {
                $data['orphans'] = $this->getOrderOrphanedCoupons($data['orderId'], $orderCodes);
            }
        } else {
            $data['orderLink'] = 'missing';
        }

        return $data;
    }

    /**
     * Returns the e-wallet coupons whose `mlmsoft_v3_order_id` is the order, but which the order
     * does not carry. Same lookup as `EWalletOrderModule::releaseDetachedCoupons()`.
     *
     * @since 3.49.1
     *
     * @param string[] $orderCodes Lowercased coupon codes of the order.
     */
    protected function getOrderOrphanedCoupons(int $orderId, array $orderCodes): array
    {
        global $wpdb;
        $pre = $wpdb->prefix;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_status FROM {$pre}postmeta AS pm
                    JOIN {$pre}posts AS p ON p.ID = pm.post_id
                    WHERE pm.meta_key = %s
                    AND pm.meta_value = %s
                    AND p.post_type = 'shop_coupon'
                    AND p.post_status IN ('publish', 'trash')
                    AND p.post_title LIKE %s
                    ORDER BY p.ID
                ",
                EWalletCoupon::ORDER_ID_META_KEY,
                (string) $orderId,
                $wpdb->esc_like(EWalletCoupon::WALLET_CODE_PREFIX).'%'
            )
        );

        $orphans = [];
        foreach ( (array) $rows as $row ) {
            if ( in_array(wc_strtolower($row->post_title), $orderCodes, true) ) {
                continue;
            }
            $trashed = 'trash' === $row->post_status;

            /**
             * A trashed coupon cannot be opened for editing, so link to the trash filtered by its code.
             */
            if ( $trashed ) {
                $url = add_query_arg(
                    [
                        's'           => rawurlencode($row->post_title),
                        'post_status' => 'trash',
                        'post_type'   => $this->couponPostType
                    ],
                    admin_url('edit.php')
                );
            } else {
                $url = add_query_arg(
                    [
                        'post'   => (int) $row->ID,
                        'action' => 'edit'
                    ],
                    admin_url('post.php')
                );
            }

            $orphans[] = [
                'code'    => $row->post_title,
                'url'     => $url,
                'trashed' => $trashed,
            ];
        }

        return $orphans;
    }

    /**
     * @since 3.49.1
     */
    protected function renderCouponInfoAccount(array $data, string $empty): string
    {
        if ( $data['orderId'] <= 0 ) {
            return $empty;
        }

        if ( empty($data['account']) ) {
            return '<span class="msi-coupon-info__muted">' . esc_html(MLMSoftPlugin::translate('Remote account not found.')) . '</span>';
        }

        $account = $data['account'];
        $html = esc_html($account['title']) . ' ';

        if ( empty($data['accountLink']) ) {
            $html .= '<span class="msi-coupon-info__tag">—</span>';
        } else {
            $html .= '<a class="msi-coupon-info__tag" href="' . esc_url($data['accountLink']) . '" target="_blank" rel="noopener">'
                   . esc_html($account['idValue']['presentable'])
                   . ' <span class="dashicons dashicons-external" style="font-size:12px;width:12px;height:12px;vertical-align:middle" aria-hidden="true"></span></a>';
        }

        return $html;
    }

    /**
     * Same layout as the account: name and a tag link with the user ID.
     *
     * @since 3.49.1
     */
    protected function renderCouponInfoWPUser(array $data, string $empty): string
    {
        $userId = $this->getWPUserId($data['accountId']);
        if ( is_null($userId) ) {
            return $empty;
        }

        $user = new WP_User($userId);
        $link = add_query_arg(
            [
                'user_id' => $userId
            ],
            admin_url('user-edit.php')
        );

        return esc_html($user->display_name) . ' '
             . '<a class="msi-coupon-info__tag" href="' . esc_url($link) . '" target="_blank" rel="noopener">'
             . esc_html((string) $userId)
             . ' <span class="dashicons dashicons-external" style="font-size:12px;width:12px;height:12px;vertical-align:middle" aria-hidden="true"></span></a>';
    }

    /**
     * @since 3.49.1
     */
    protected function renderCouponInfoOrder(array $data, string $empty): string
    {
        if ( $data['orderId'] <= 0 ) {
            return $empty;
        }

        if ( 'missing' === $data['orderLink'] ) {
            return '<strong class="msi-coupon-info__muted">#' . $data['orderId'] . '</strong> '
                 . '<span class="msi-coupon-info__warn">' . esc_html(MLMSoftPlugin::translate('Order not found')) . '</span>';
        }

        $html = '<a href="' . esc_url($data['orderUrl']) . '" target="_blank" rel="noopener"><strong>#' . $data['orderId'] . '</strong></a>';

        if ( '' !== $data['orderStatusLabel'] ) {
            /**
             * WooCommerce admin styles for `mark.order-status.status-*` badges.
             */
            $html .= '<mark class="order-status status-' . esc_attr($data['orderStatus']) . '"><span>' . esc_html($data['orderStatusLabel']) . '</span></mark>';
        }

        if ( 'detached' === $data['orderLink'] ) {
            $html .= ' <span class="msi-coupon-info__warn">' . esc_html(MLMSoftPlugin::translate('Not in the order')) . '</span>';
        }

        return $html;
    }

    /**
     * Groups the thousands of the amount with a non-breaking space, keeping its decimals as stored:
     * `1234567.5` → `1 234 567.5`.
     *
     * @since 3.49.1
     *
     * @param string|int|float $amount The pay amount from `EWalletCoupon::getPayAmount()`, a meta value
     *                                 (usually a numeric string); a non-numeric value is returned as is.
     */
    protected function formatCouponInfoAmount($amount): string
    {
        $amount = trim((string) $amount);
        if ( ! is_numeric($amount) ) {
            return $amount;
        }

        $dot = strpos($amount, '.');
        $decimals = false === $dot ? 0 : strlen($amount) - $dot - 1;

        return number_format((float) $amount, $decimals, '.', "\u{00A0}");
    }

    /**
     * @param EWalletCoupon $coupon
     * @throws HttpException
     */
    public function showInfo($coupon)
    {
        $mlmSoftPlugin = MLMSoftPlugin::getInstance();
        $accountId = $coupon->getAccountId();
        $remoteUser = MLMSoftRemoteUser::loadByAccountId($accountId);
        try {
            $wallets = $mlmSoftPlugin->api3->get("account/$accountId/wallet");
        } catch (Exception $exception) {
            $wallets = [];
        }
        $walletId = $coupon->getWalletId();
        $couponWallet = [];
        foreach ($wallets as $wallet) {
            if ($wallet['id'] == $walletId) {
                $couponWallet = $wallet;
                break;
            }
        }
        $link = admin_url() . 'edit.php?post_type=shop_coupon';
        $this->adminComponentLoader->addScriptParams('couponEWalletParams', [
            'coupon' => [
                'code' => $coupon->get_code(),
                'isPaid' => $coupon->isPaid(),
                'wallet' => $couponWallet,
                'payAmount' => $coupon->getPayAmount(),
                /**
                 * @since 3.31.0
                 * 
                 * @see MLM-4201
                 */
                'userId'          => $this->getWPUserId($accountId),
                'userProfileLink' => $this->getWPUserProfileLink($accountId),
            ],
            'redirectLink' => $link,
            'account' => $remoteUser->getAccount()
        ]);
        $this->adminComponentLoader->showComponent('coupon-e-wallet-info');
    }

    /**
     * @since 3.31.0
     */
    protected function getWPUserProfileLink(string $accountId = ''): string 
    {
        $userId = $this->getWPUserId($accountId);
        if ( is_null($userId) ) {
            return ' — ';
        }

        $user = new WP_User($userId);
        $link = add_query_arg(
            [
                'user_id' => $userId
            ],
            admin_url('user-edit.php')
        );

        return $user->display_name.'&nbsp;<a href="'.$link.'" target="_blank">'.'('.$userId.')'.'</a>';
    }

    /**
     * @since 3.31.0
     */
    protected function getWPUserId(string $accountId = ''): string|int|null
    {
        if ( '' == $accountId ) {
            return null;
        }

        global $wpdb;
        $pre = $wpdb->prefix;

        $wpUsers = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id FROM {$pre}usermeta WHERE meta_value = %s",
                $accountId    
            ),
            OBJECT_K
        );

        if ( $wpdb->num_rows == 0 ) {
            return null;
        } else if ( $wpdb->num_rows > 1 ) {
            return null;
        }

        return array_key_first($wpUsers);
    }

    /**
     * @since 3.49.1
     */
    protected function getProjectAccountLink(array $account = []): string
    {
        if ( empty($account) ) {
            return '';
        }
        
        $projectUrl = MLMSoftOptions::getInstance()->projectUrl;
        $link = '';

        if ( ! empty($account['id']) && ! empty($projectUrl) ) {
            $link = add_query_arg(
                [
                    'id' => $account['id'] 
                ],
                $projectUrl.'/account/info'
            );
        }

        return $link;
    }    

    /**
     * Styles of the `generateCouponInfo()` card.
     *
     * @since 3.49.1
     */
    protected function printCouponInfoStyles(): void
    {
        ?>
<style>
    .msi-coupon-info{margin:12px;border:1px solid #dcdcde;border-radius:6px;background:#fff;overflow:hidden;font-size:13px}
    .msi-coupon-info__list{margin:0;padding:0}
    .msi-coupon-info__row{display:grid;grid-template-columns:minmax(140px,30%) 1fr;align-items:center;gap:12px;margin:0;padding:10px 16px;border-bottom:1px solid #f0f0f1}
    .msi-coupon-info__row:last-child{border-bottom:0}
    .msi-coupon-info__row:nth-child(even){background:#f9f9f9}
    .msi-coupon-info__row dt{display:flex;align-items:center;gap:6px;color:#50575e;font-weight:500}
    .msi-coupon-info__row dt .dashicons{color:#8c8f94;font-size:18px;width:18px;height:18px}
    .msi-coupon-info__row dd{margin:0;color:#1d2327;word-break:break-word}
    .msi-coupon-info__row dd a{text-decoration:none}
    .msi-coupon-info__row dd mark.order-status{margin-left:6px;vertical-align:middle}
    .msi-coupon-info__empty{color:#a7aaad}
    .msi-coupon-info__muted{color:#646970}
    .msi-coupon-info__tag{display:inline-block;padding:0 6px;border-radius:3px;background:#f0f0f1;color:#50575e;font-size:11px;font-weight:600;line-height:18px}
    .msi-coupon-info__paid{display:inline-block;padding:0 8px;border-radius:10px;background:#edfaef;color:#00a32a;font-size:11px;font-weight:600;line-height:20px}
    .msi-coupon-info__notice{display:flex;align-items:center;gap:8px;padding:12px 16px;border-top:1px solid #f0f0f1;border-left:4px solid #d63638;background:#fcf0f1;color:#1d2327;font-weight:600}
    .msi-coupon-info__notice .dashicons{color:#d63638}
    .msi-coupon-info__warn{display:inline-block;margin-left:6px;padding:0 8px;border-radius:10px;background:#fcf9e8;color:#996800;font-size:11px;font-weight:600;line-height:20px;vertical-align:middle}
    .msi-coupon-info__notice--warning{align-items:flex-start;border-left-color:#dba617;background:#fcf9e8;font-weight:400}
    .msi-coupon-info__notice--warning .dashicons{color:#dba617}
    .msi-coupon-info__notice--warning p{margin:0 0 4px}
    .msi-coupon-info__notice--warning p:last-child{margin-bottom:0}
    .msi-coupon-info__orphans{display:flex;flex-wrap:wrap;gap:6px}
    .msi-coupon-info__orphans a{text-decoration:none}
    @media (max-width:782px){.msi-coupon-info__row{grid-template-columns:1fr;gap:4px}}
</style>
        <?php
    }

    /**
     * Rows of the `generateCouponInfo()` card.
     *
     * @since 3.49.1
     *
     * @param array $rows Each item: `key` (row class suffix), `icon` (dashicons class), `label`, `value` (escaped HTML).
     */
    protected function printCouponInfoTable(array $rows): void
    {
        ?>
    <dl class="msi-coupon-info__list">
        <?php foreach ($rows as $row) : ?>
        <div class="msi-coupon-info__row msi-coupon-info__<?php echo esc_attr($row['key']); ?>">
            <dt><span class="dashicons <?php echo esc_attr($row['icon']); ?>" aria-hidden="true"></span><?php echo esc_html($row['label']); ?></dt>
            <dd><?php echo $row['value']; ?></dd>
        </div>
        <?php endforeach; ?>
    </dl>
        <?php
    }

    /**
     * The `generateCouponInfo()` card: rows and notices.
     *
     * @since 3.49.1
     *
     * @param array $data @see self::getCouponInfoData()
     * @param array $rows @see self::printCouponInfoTable()
     */
    protected function printCouponInfoCard(array $data, array $rows): void
    {
        ?>
<div class="msi-coupon-info">
    <?php $this->printCouponInfoTable($rows); ?>
    <?php if ( in_array($data['orderLink'], ['detached', 'missing'], true) ) : ?>
    <div class="msi-coupon-info__notice msi-coupon-info__notice--warning" role="alert">
        <span class="dashicons dashicons-warning" aria-hidden="true"></span>
        <div>
            <p><strong><?php echo esc_html(MLMSoftPlugin::translate('This coupon is orphaned')); ?></strong></p>
            <p><?php
                echo esc_html(sprintf(
                    'detached' === $data['orderLink']
                        ? MLMSoftPlugin::translate('The coupon refers to order #%s, but the order does not contain it.').' '. MLMSoftPlugin::translate('Bonuses for this order may have been written off twice.')
                        : MLMSoftPlugin::translate('The coupon refers to order #%s, but the order is not found.'),
                    $data['orderId']
                ));
            ?></p>
            <p><?php echo esc_html(MLMSoftPlugin::translate('Check the wallet operations in NRM before returning the bonuses or contact support.')); ?></p>
        </div>
    </div>
    <?php endif; ?>
    <?php if ( ! empty($data['orphans']) ) : ?>
    <div class="msi-coupon-info__notice msi-coupon-info__notice--warning" role="alert">
        <span class="dashicons dashicons-warning" aria-hidden="true"></span>
        <div>
            <p><strong><?php echo esc_html(MLMSoftPlugin::translate('The order has orphaned coupons')); ?></strong></p>
            <p><?php
                echo esc_html(sprintf(
                    MLMSoftPlugin::translate('These coupons refer to order #%s, but the order does not contain them. Their bonuses may have been debited twice for one order.'),
                    $data['orderId']
                ));
            ?></p>
            <p class="msi-coupon-info__orphans">
                <?php foreach ( $data['orphans'] as $orphan ) : ?>
                <a class="msi-coupon-info__tag" href="<?php echo esc_url($orphan['url']); ?>" target="_blank" rel="noopener"><?php if ( $orphan['trashed'] ) : ?><span class="dashicons dashicons-trash" style="font-size:12px;width:12px;height:12px;vertical-align:middle" aria-hidden="true"></span> <?php endif; ?><?php echo esc_html($orphan['code']); ?> <span class="dashicons dashicons-external" style="font-size:12px;width:12px;height:12px;vertical-align:middle" aria-hidden="true"></span></a>
                <?php endforeach; ?>
            </p>
            <p><?php echo esc_html(MLMSoftPlugin::translate('Check the wallet operations in NRM before returning the bonuses or contact support.')); ?></p>
        </div>
    </div>
    <?php endif; ?>
    <?php if ( 'attached' === $data['orderLink'] ) : ?>
    <div class="msi-coupon-info__notice" role="note">
        <span class="dashicons dashicons-lock" aria-hidden="true"></span>
        <?php echo esc_html(MLMSoftPlugin::translate('Coupon cancellation is not possible for security reasons.')); ?>
    </div>
    <?php endif; ?>
</div>
        <?php
    }

}

# --- EOF
