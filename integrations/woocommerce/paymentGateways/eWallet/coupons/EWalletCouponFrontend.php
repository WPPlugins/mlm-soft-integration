<?php

namespace MLMSoft\integrations\woocommerce\paymentGateways\eWallet\coupons;

use Exception;
use HttpException;
use MLMSoft\components\admin\AdminComponentLoader;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftRemoteUser;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\models\EWalletCoupon;
use MLMSoft\traits\SingletonTrait;
use WC_Coupon;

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
            /**
             * @todo
             */
            unset($actions['trash']); 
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
                 */
                if ( $this->hasUserManageCouponRole() && $coupon->get_usage_count() < $coupon->get_usage_limit() ) {
                    $this->showInfo($coupon);
                } else {
                    $this->showShortInfo($coupon);
                }
            }
        }
        echo '</div>';
    }

    /**
     * @since 3.9.3
     *
     * @param EWalletCoupon $coupon
     */
    public function showShortInfo($coupon)
    {
        $mlmSoftPlugin = MLMSoftPlugin::getInstance();
        $accountId = $coupon->getAccountId();
        
        try {
            $remoteUser = MLMSoftRemoteUser::loadByAccountId($accountId);
        } catch (Exception $exception) {
            $remoteUser = false;
        }
        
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

        $payAmount = $coupon->getPayAmount();
        
        $walletContent = '';
        $currencyId = '';
        if ( empty($couponWallet) ) {
            $walletContent = ' - ';
        } else {
            $walletContent = $couponWallet['title'].'('.$couponWallet['currency_id'].')';
            $currencyId = ' '.$couponWallet['currency_id'];
        }        
        
        $accountContent = '';
        if ( $remoteUser ) {
            $account        = $remoteUser->getAccount();
            $accountContent = $account['title'].' ('.$account['idValue']['presentable'].')';
        } else {
            $accountContent = 'Remote account not found.';
        }
        
        $content  = '';
        $content .= '<div class="" style="margin: 1rem 0 20px 1rem;font-size: 1rem;display:grid;gap:.5rem;">';
        $content .=     '<div class="" style="display:grid;width: 99%;border-bottom: 1px #000 solid;">';
        $content .=         '<div class="">Wallet:</div>';
        $content .=         '<div class="" style="font-weight:700;">'.$walletContent.'</div>';
        $content .=     '</div>';
        $content .=     '<div class="" style="display:grid;width: 99%;border-bottom: 1px #000 solid;">';
        $content .=         '<div class="">Account:</div>';
        $content .=         '<div class="" style="font-weight:700;">'.$accountContent.'</div>';
        $content .=     '</div>';
        $content .=     '<div class="" style="display:grid;width: 99%;border-bottom: 1px #000 solid;">';
        $content .=         '<div class="">Payment:</div>';
        $content .=         '<div class="" style="font-weight:700;">Paid ('.$payAmount.$currencyId.')</div>';
        $content .=     '</div>';            
        $content .= '</div>';
        
        echo $content;        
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
                'payAmount' => $coupon->getPayAmount()
            ],
            'redirectLink' => $link,
            'account' => $remoteUser->getAccount()
        ]);
        $this->adminComponentLoader->showComponent('coupon-e-wallet-info');
    }
}