<?php declare(strict_types=1); 
/**
 * File: WCOrderModule.php
 */
namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Automattic\WooCommerce\Enums\ProductType;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\core\models\user\MLMSoftReferral;
use MLMSoft\integrations\woocommerce\models\order\MLMSoftWCOrder;
use MLMSoft\integrations\woocommerce\models\user\MLMSoftRemoteWCUser;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\models\product\MLMSoftWCProduct;
use MLMSoft\integrations\woocommerce\models\product\MLMSoftWCProductVariation;
use MLMSoft\integrations\woocommerce\models\order\MLMSoftWCOrderItemProduct;

class WCOrderModule
{
    public const UPDATE_PROFILE_FROM_ORDER_DATA_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'update_profile_from_order_data';

    public const ORDER_SENT_FLAG = MLMSoftPlugin::PLUGIN_PREFIX . 'order_sent';

    /**
     * @var MLMSoftPlugin
     */
    private $mlmsoftPlugin;

    /**
     * @var WCIntegrationOptions
     */
    private $options;

    /**
     * WCAccountModule constructor.
     * @param MLMSoftPlugin $mlmsoftPlugin
     * @param WCIntegrationOptions $options
     */
    public function __construct($mlmsoftPlugin, $options)
    {
        $this->mlmsoftPlugin = $mlmsoftPlugin;
        $this->options = $options;

        /**
         * @see woocommerce\includes\class-wc-checkout.php
         * @since 3.14.0
         */
        add_action('woocommerce_checkout_update_order_meta', array($this, 'checkoutUpdateOrderMeta'));

        /**
         * Saves volume product fields for line items created outside of checkout
         * (e.g. Subscriptions For WooCommerce renewal orders, admin, REST).
         *
         * @see woocommerce\includes\data-stores\abstract-wc-order-item-type-data-store.php
         * @since 3.43.0
         */
        add_action('woocommerce_new_order_item', array($this, 'newOrderItem'), 10, 3);

        add_action('woocommerce_checkout_order_created', array($this, 'checkoutOrderCreated'), 10, 1);
        add_action('woocommerce_order_status_changed', array($this, 'orderStatusChanged'), 10, 4);

        /**
         * Subscribe to "volumes sent" event to add note to order
         *
         * @since 3.9.7
         */
        add_action(MLMSoftWCOrder::VOLUMES_SENT_ACTION, [$this, 'addVolumesSentNote'], 10, 1);

        /**
         * @see mlm-soft-integration\core\api\api3\MLMSoftApi3.php
         * 
         * @since 3.19.6
         */
        add_action('mlmsoft_integration_api_error_handler_document/create', [$this, 'apiErrorHandler'], 10, 1);
    }

    /**
     * Handler for the scheduled `document/create` action.
     * 
     * @since 3.19.6
     * 
     * @param array $props
     */
    public function apiErrorHandler($props)
    {
        extract($props);

        $orderId = 0;
        if ( isset($params['payload'], $params['payload']['orderId']) ) {
            $orderId = (int) $params['payload']['orderId'];
        }

        if ( $orderId > 0 ) {
            $order = wc_get_order($orderId);
            $order->add_order_note(MLMSoftPlugin::PLUGIN_NOTE_PREFIX.' Request `'.$action.'` by scheduler after the error '.$errorCode);
            unset($order);
            $this->orderStatusChanged(
                $orderId, 
                '', 
                str_replace('wc-', '', $this->options->sendVolumesOrderStatus), 
                null
            );
        }
    }

    /**
     * @param int $orderId
     */
    public function checkoutUpdateOrderMeta($orderId)
    {
        $order = new MLMSoftWCOrder($orderId);
        if (!$order->get_user_id()) {
            $referral = MLMSoftReferral::loadFromSession();
            if ($referral) {
                $order->setReferral($referral);
            }
        }

        /**
         * @since 3.14.0
         * @since 3.43.0 Delegated to saveOrderItemVolumes(). Usually a no-op here because
         *               `woocommerce_new_order_item` has already saved the snapshot.
         */
        foreach( $order->get_items('line_item') as $orderItem ) {
            $this->saveOrderItemVolumes($orderItem);
        }
    }

    /**
     * Handler for `woocommerce_new_order_item`: fires for every new order item,
     * regardless of how the order was created (checkout, subscription renewal, admin, REST).
     *
     * @param int            $itemId
     * @param \WC_Order_Item $item
     * @param int            $orderId
     * @since 3.43.0
     */
    public function newOrderItem($itemId, $item, $orderId)
    {
        if ( ! $item instanceof \WC_Order_Item_Product ) {
            return;
        }
        $order = wc_get_order($orderId);
        if ( ! $order || 'shop_order' !== $order->get_type() ) {
            /**
             * Skip refunds, subscriptions (wps_subscriptions) and other order types.
             */
            return;
        }
        $this->saveOrderItemVolumes($item);
    }

    /**
     * Saves the `_msi_*` volume snapshot once per order item.
     *
     * @since 3.43.0
     */
    private function saveOrderItemVolumes(\WC_Order_Item_Product $orderItem): void
    {
        /**
         * Read into a variable first: WPOptionsBase has __get() but no __isset(),
         * so empty() on the magic property is always true.
         */
        $volumeProductFieldsOption = $this->options->volumeProductFields;
        if ( empty($volumeProductFieldsOption) || ! $orderItem->get_product_id() ) {
            return;
        }

        $orderItemProduct = new MLMSoftWCOrderItemProduct($orderItem->get_id());
        if ( $orderItemProduct->getMetaData() !== null ) {
            /**
             * Snapshot already saved: prevents duplication.
             */
            return;
        }

        $variationId = (int) $orderItem->get_variation_id();
        if ( $variationId > 0 ) {
            $product = new MLMSoftWCProductVariation( wc_get_product_object(ProductType::VARIATION, $variationId) );
        } else {
            $product = new MLMSoftWCProduct( $orderItem->get_product_id() );
        }
        $volumeProductFields = $product->getVolumes();
        unset($product);
        $orderItemProduct->setVolumeProductFields($volumeProductFields);
    }

    /**
     * @param \WC_Order $order
     * @throws \Exception
     */
    public function checkoutOrderCreated($order)
    {
        $orderSent = $order->get_meta(self::ORDER_SENT_FLAG, true);
        if ($orderSent) {
            return;
        }

        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        $updateProfile = apply_filters(self::UPDATE_PROFILE_FROM_ORDER_DATA_FILTER, false);
        if ($syncUsers && $updateProfile) {
            $orderData = $order->get_data();
            $billingData = $orderData['billing'];
            $billingData['account_first_name'] = $billingData['first_name'];
            $billingData['account_last_name'] = $billingData['last_name'];
            $billingData['account_email'] = $billingData['email'];

            $localUser = new MLMSoftLocalUser($order->get_customer_id());
            $user = MLMSoftRemoteWCUser::loadByWpUser($localUser);
            if ($user) {
                $user->updateWCProfile($localUser, $billingData);
            }
        }

        if ($this->options->useDocuments) {
            $wcOrder = new MLMSoftWCOrder($order->get_id());
            $accountId = $wcOrder->getOwnedAccountId();
            if (!$accountId) {
                $accountId = $wcOrder->getReferralId();
                if (!$accountId) {
                    return;
                }
            }
            if ($this->options->createOrderDocument) {
                $wcOrder->sendInvoice($this->options->createOrderDocument);
                $order->add_meta_data(self::ORDER_SENT_FLAG, true);
            }
        }
    }

    public function orderStatusChanged($orderId, $statusFrom, $statusTo, $order)
    {
        $orderStatus = $this->options->sendVolumesOrderStatus;

        if ($this->options->useDocuments) {
            $wcOrder = new MLMSoftWCOrder($orderId);
        } else {
            /**
             * @obsolete 
             * @since 3.8.0
             */
            // $wcOrder = new MLMSoftV2WCOrder($orderId);
            return;
        }

        if ('wc-' . $statusTo == $orderStatus) {
            $volumeChangeDocument = $this->options->volumeChangeDocument;
            $wcOrder->sendVolumes($volumeChangeDocument);
            $remoteUser = $wcOrder->getRemoteUser();
            $localUser = $wcOrder->getLocalUser();
            if (!$remoteUser || !$localUser) {
                return;
            }
            $localUser->updateUserRole($remoteUser);
        }
        if ($this->options->useDocuments) {
            $orderUpdatedDocument = $this->options->updateOrderDocument;
            if ($orderUpdatedDocument) {
                $wcOrder->sendInvoice($orderUpdatedDocument);
            }
        }
    }

    /**
     * Adds service note to order after successful data upload to MLMSoft NRM.
     * 
     * @since 3.9.7
     */
    public function addVolumesSentNote($order)
    {
        // Comment: display notification in "Order Notes"
        $order->add_order_note(MLMSoftWCOrder::ORDER_NOTE_PREFIX . ' ' . MLMSoftPlugin::translate('Order loaded to NRM'));
    }
}

# --- EOF
