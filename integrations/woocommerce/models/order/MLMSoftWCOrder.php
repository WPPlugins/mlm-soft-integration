<?php
/**
 * File: MLMSoftWCOrder.php
 */

namespace MLMSoft\integrations\woocommerce\models\order;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Automattic\WooCommerce\Enums\ProductType;
use MLMSoft\core\MLMSoftOptions;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\core\models\user\MLMSoftReferral;
use MLMSoft\core\models\user\MLMSoftRemoteUser;
use MLMSoft\integrations\woocommerce\models\product\MLMSoftWCProduct;
use MLMSoft\integrations\woocommerce\models\product\MLMSoftWCProductVariation;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\models\order\MLMSoftWCOrderItemProduct;
use WC_Order;
use WC_Product;
use WP_User;

if (!class_exists(WC_Order::class)) {
    return;
}

class MLMSoftWCOrder extends WC_Order
{
    public const REFERRAL_ACCOUNT_ID_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'referral_account_id';
    public const VOLUMES_SENT_FLAG_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'volumes_sent';
    public const PAID_IN_BONUSES_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'paid_in_bonuses';
    public const BONUS_WALLET_ID = MLMSoftPlugin::PLUGIN_PREFIX . 'bonus_wallet_id';

    /**
     * Prefix for order notes
     * @since 3.9.7
     */
    public const ORDER_NOTE_PREFIX = '[MSI]';

    public const PRODUCT_PROPERTIES_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'product_properties_filter';
    public const ADD_PRODUCT_VOLUMES_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'add_product_volumes_filter';
    public const INVOICE_DATA_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'invoice_data';
    public const VOLUMES_DOCUMENT_PAYLOAD_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'volumes_payload';

    public const VOLUMES_SENT_ACTION = MLMSoftPlugin::PLUGIN_PREFIX . 'volumes_sent';

    /**
     * @param MLMSoftRemoteUser $referral
     */
    public function setReferral($referral)
    {
        /**
         * @since 3.37.0 @see MLM-4178 Order meta goes through the CRUD layer, so it lands in
         *               whichever store WooCommerce treats as authoritative — `wp_postmeta` in
         *               compatibility mode, `wp_wc_orders_meta` once HPOS is switched on. The
         *               guard replaces what `update_post_meta(0, ...)` used to do for free:
         *               refuse silently instead of writing a row nothing can ever read back.
         */
        if ( ! $this->get_id() ) {
            return;
        }

        $this->update_meta_data(self::REFERRAL_ACCOUNT_ID_META_KEY, $referral->getAccountField('id'));
        $this->save();
    }

    /**
     * @return mixed
     */
    public function getReferralId()
    {
        /**
         * @since 3.37.0 @see MLM-4178
         *
         * `get_meta()` returns '' for a missing key, exactly as `get_post_meta(..., true)` did.
         */
        return $this->get_meta(self::REFERRAL_ACCOUNT_ID_META_KEY);
    }

    /**
     * @return false|int|string
     */
    public function getOwnedAccountId()
    {
        $localUser = $this->getLocalUser();
        if ($localUser) {
            return $localUser->getAccountId();
        }
        return false;
    }

    /**
     * @return false|MLMSoftReferral
     */
    public function getReferral()
    {
        $id = $this->getReferralId();
        if ($id) {
            return MLMSoftReferral::loadByAccountId($id);
        }
        return false;
    }

    /**
     * @param string $documentName
     * @throws \HttpException
     */
    public function sendInvoice($documentName)
    {
        $payload = $this->createInvoiceData();
        $payload = apply_filters_ref_array(self::INVOICE_DATA_FILTER, [$payload, $this]);
        if (!$payload) {
            return;
        }
        $mlmsoftPlugin = MLMSoftPlugin::getInstance();
        /** @disregard */
        $mlmsoftPlugin->api3->createDocument($documentName, $payload);
    }

    /**
     * @since 3.27.0 Added $forceCreateDocument parameter.
     * 
     * For testing purposes, set the `$forceCreateDocument` parameter to `false`
     * to retrieve the $response array instead of sending the document to NRM.
     * 
     * @param string $documentName
     * @param bool   $forceCreateDocument
     * 
     * @throws \HttpException
     * @return void|array
     */
    public function sendVolumes($documentName, bool $forceCreateDocument = true)
    {
        $accountId = $this->getOwnedAccountId();
        if (!$accountId) {
            $accountId = $this->getReferralId();
        }

        if ( $forceCreateDocument ) {
            if ($this->isVolumesSent()) {
                return;
            }
        }

        if (!$accountId) {
            /**
             * @since 3.9.7
             */
            $this->add_order_note(self::ORDER_NOTE_PREFIX . ' ' . MLMSoftPlugin::translate('MLMSoft accountId is not found in WP user'));
            return;
        }

        /**
         * @since 3.14.0
         * @since 3.32.0 Delegated to `getVolumeTotals()` (single source of truth,
         *               shared with the order edit screen totals). Reads only the
         *               order items snapshot, never the current product card.
         */
        $properties = $this->getVolumeTotals();

        $mlmsoftPlugin = MLMSoftPlugin::getInstance();

        /**
         * Added $domainSignature property to $documentPayload.
         * @since 3.5.5
         */
        $domainSignature = $this->getDomainSignature();
        
        $documentPayload = [
            'accountId'       => $accountId,
            'props'           => $properties,
            'orderId'         => $this->get_id(),
            'domainSignature' => $domainSignature,
        ];

        $documentPayload = apply_filters_ref_array(self::VOLUMES_DOCUMENT_PAYLOAD_FILTER, [$documentPayload, $this]);

        /**
         * @since 3.27.0
         */
        if ( ! $forceCreateDocument ) {
            $response = [
                'documentName'    => $documentName,
                'documentPayload' => $documentPayload
            ];

            return $response;
        }

        /** @disregard */
        $mlmsoftPlugin->api3->createDocument($documentName, $documentPayload);

        /**
         * @since 3.5.4
         * @since 3.37.0 @see MLM-4178 Written through the CRUD layer. Before this the flag went
         *               to `wp_postmeta` even on an HPOS-only site, where WooCommerce neither
         *               shows nor reads it — on top-lak.shop that had put 42 617 rows out of reach.
         */
        if ( $this->get_id() ) {
            $this->update_meta_data(self::VOLUMES_SENT_FLAG_META_KEY, true);
            $this->save();
        }

        do_action(self::VOLUMES_SENT_ACTION, $this, $properties);
    }

    /**
     * @return false|MLMSoftLocalUser
     */
    public function getLocalUser()
    {
        $userId = $this->get_user_id();
        if ($userId) {
            return new MLMSoftLocalUser($userId);
        }
        return false;
    }

    /**
     * @return false|MLMSoftRemoteUser
     */
    public function getRemoteUser()
    {
        $userId = $this->get_user_id();
        if ($userId) {
            return MLMSoftRemoteUser::loadByWpUser(new WP_User($userId));
        }
        return false;
    }

    /**
     * @return array|mixed
     */
    public function getVolumes()
    {
        $properties = [];

        $orderItems = $this->get_items();

        $productVolumeFields = WCIntegrationOptions::getInstance()->volumeProductFields;

        /**
         * @var integer $item_id
         * @var \WC_Order_Item_Product $item
         */
        foreach ($orderItems as $item_id => $item) {
            /** @var WC_Product $product */
            $product = $item->get_product();

            $addProductVolumes = apply_filters(self::ADD_PRODUCT_VOLUMES_FILTER, $item);
            if (!$addProductVolumes) {
                continue;
            }

            foreach ($productVolumeFields as $field) {
                $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $field['volumeProperty'];
                $volumeProperty = $field['volumeProperty'];
                $value = $product->get_meta($alias);
                switch ($field['type']) {
                    case WCIntegration::PRODUCT_VOLUME_TYPE_STATUS:
                        /**
                         * `0` / `'0'` are valid `status` values (e.g. enum `ProductType = 0`
                         * or boolean-like `IsCommissionable = 0`) and must not be treated
                         * as "not set". Only a real absence of the value is skipped.
                         *
                         * @since 3.32.0
                         */
                        if ($value === null || $value === '') {
                            break;
                        }
                        if (isset($properties[$volumeProperty])) {
                            if ($properties[$volumeProperty] < $value) {
                                $properties[$volumeProperty] = $value;
                            }
                        } else {
                            $properties[$volumeProperty] = $value;
                        }
                        break;
                    case WCIntegration::PRODUCT_VOLUME_TYPE_VOLUME:
                        if (empty($value)) {
                            $value = 0;
                        }
                        if (isset($properties[$volumeProperty])) {
                            $properties[$volumeProperty] += $value * $item->get_quantity();
                        } else {
                            $properties[$volumeProperty] = $value * $item->get_quantity();
                        }
                        break;
                }
            }

            $properties = apply_filters_ref_array(self::PRODUCT_PROPERTIES_FILTER, [$properties, $product]);
        }

        return $properties;
    }

    /**
     * @return bool
     */
    public function isVolumesSent()
    {
        /**
         * @since 3.37.0 @see MLM-4178
         *
         * Deliberately looser than the `=== '1'` this replaces. The stored value is still '1',
         * but within the request that just wrote it `get_meta()` hands back the PHP `true` held
         * in memory, which no string comparison would accept — and answering "not sent" there
         * would send the volumes to NRM a second time.
         */
        return ! empty($this->get_meta(self::VOLUMES_SENT_FLAG_META_KEY));
    }

    /**
     * @return array
     */
    public function getInvoiceData()
    {
        /**
         * @since 3.14.0
         */
        $orderItemsHasVolumeProductFields = false;
        if ( $this->hasVolumeProductFields() ) {
            $orderItemsHasVolumeProductFields = true;
        }

        $orderItems = $this->get_items();
        $invoiceItems = [];
        foreach ($orderItems as $orderItem) {
            $orderItemData = $orderItem->get_data();

            /**
             * Usage product variations.
             * 
             * @since 3.15.10
             */
            if ( (int) $orderItemData['variation_id'] > 0 ) {
                /** @var MLMSoftWCProductVariation $product */
                $product = new MLMSoftWCProductVariation( wc_get_product_object(ProductType::VARIATION, $orderItemData['variation_id']) );
            } else {
                /** @var MLMSoftWCProduct $product */
                $product = new MLMSoftWCProduct(wc_get_product($orderItemData['product_id']));
            }
            
            $quantity = $orderItem->get_quantity();
            $price = $product->get_price(null);
            $currency = $this->get_currency(null);
            $invoiceItem = [
                'g:id' => $product->get_sku(),
                'title' => $orderItem->get_name(null),
                'd:price' => $price,
                'g:price' => $price . ' ' . $currency,
                'currency' => $currency,
                'count' => $quantity,
                'discount' => 0
            ];

            /**
             * @since 3.14.0
             */
            if ( $orderItemsHasVolumeProductFields ) {
                $volumes = $this->getItemVolumes($orderItem);
            } else {
                $volumes = $product->getVolumes();
            }
            foreach ($volumes as $property => $value) {
                $invoiceItem['g:' . strtolower($property)] = $value;
            }
            $invoiceItems[] = $invoiceItem;
        }

        /**
         * Added the walletId in the $couponItems.
         * @since 3.6.3
         */
        $coupons = $this->get_coupons();
        $couponItems = [];
        /** @var \WC_Order_Item_Coupon $coupon */
        foreach ($coupons as $coupon) {
            $wcCoupon = new \WC_Coupon($coupon->get_code());
            $couponItems[] = [
                'code' => $wcCoupon->get_code(),
                'discount' => $wcCoupon->get_amount(null),
                'type' => $wcCoupon->get_discount_type(),
                'walletId' => $wcCoupon->get_meta('wallet_id')
            ];
        }

        /**
         * @since 3.17.2 Added `shipping_cost` prop.
         * If you use taxes, then $this->get_shipping_total() + $this->get_shipping_tax()
         */
        $invoiceData = [
            'id'     => $this->get_id(),
            'status' => WCIntegration::WC_STATUS_TO_MLMSOFT_INVOICE_STATUS[$this->get_status(null)],
            'amount' => $this->get_total(null),
            'subtotalAmount' => $this->get_subtotal(),
            'a'              => $this->get_discount_total(null),
            'shipping_cost'  => $this->get_shipping_total(null),
            'comment'        => '',
            'data' => [
                'sum'   => $this->get_total(null) . ' ' . $this->get_currency(null),
                'items' => $invoiceItems
            ],
            'coupons' => $couponItems
        ];
        
        /**
         * Allow filtering of invoice data.
         *
         * @since 3.19.8
         * 
         * @param array          $invoiceData Invoice data.
         * @param MLMSoftWCOrder $this        This order.
         */
        $invoiceData = apply_filters_ref_array('mlmsoft_integration_get_invoice_data', [$invoiceData, $this]);
        return $invoiceData;
    }

    /**
     * 
     */
    private function createInvoiceData()
    {
        $localUser = $this->getLocalUser();
        if ($localUser) {
            $accountId = $localUser->getAccountId();
        } else {
            $accountId = $this->getReferralId();
        }

        if (!$accountId) {
            return null;
        }

        return [
            'accountId' => $accountId,
            'props' => [],
            'invoice' => $this->getInvoiceData()
        ];
    }

    /**
     * @since 3.5.5
     * @since 3.50.0 MLM-4786 Delegated to `MLMSoftOptions::getDomainSignature()`: the full host
     *               of home_url() (was: the last two levels only). The `domain_signature` option
     *               and the `MLMSOFT_OPTION_DOMAIN_SIGNATURE` constant are no longer used.
     *
     * @return string
     */
    private function getDomainSignature()
    {
        return MLMSoftOptions::getDomainSignature();
    }

    /**
     * @since 3.14.0
     * 
     * @return array|mixed
     */
    public function getOrderVolumes()
    {
        $properties = [];

        $orderItems = $this->get_items();

        $productVolumeFields = WCIntegrationOptions::getInstance()->volumeProductFields;

        /**
         * @var integer $item_id
         * @var \WC_Order_Item_Product $item
         */
        foreach ($orderItems as $item_id => $item) {
            /** @var WC_Product $product */
            $orderItemProduct = new MLMSoftWCOrderItemProduct( $item->get_id() );

            $addProductVolumes = apply_filters(self::ADD_PRODUCT_VOLUMES_FILTER, $item);
            if (!$addProductVolumes) {
                continue;
            }

            foreach ($productVolumeFields as $field) {
                // $alias = WCIntegration::PRODUCT_VOLUME_PROPERTY_META_PREFIX . $field['volumeProperty'];
                $alias = $field['volumeProperty'];
                
                $volumeProperty = $field['volumeProperty'];
                $value = $orderItemProduct->getMeta($alias);
                switch ($field['type']) {
                    case WCIntegration::PRODUCT_VOLUME_TYPE_STATUS:
                        /**
                         * `0` / `'0'` are valid `status` values (e.g. enum `ProductType = 0`
                         * or boolean-like `IsCommissionable = 0`) and must not be treated
                         * as "not set". Only a real absence of the value is skipped.
                         *
                         * @since 3.32.0
                         */
                        if ($value === null || $value === '') {
                            break;
                        }
                        if (isset($properties[$volumeProperty])) {
                            if ($properties[$volumeProperty] < $value) {
                                $properties[$volumeProperty] = $value;
                            }
                        } else {
                            $properties[$volumeProperty] = $value;
                        }
                        break;
                    case WCIntegration::PRODUCT_VOLUME_TYPE_VOLUME:
                        if (empty($value)) {
                            $value = 0;
                        }
                        if (isset($properties[$volumeProperty])) {
                            $properties[$volumeProperty] += $value * $item->get_quantity();
                        } else {
                            $properties[$volumeProperty] = $value * $item->get_quantity();
                        }
                        break;
                }
            }

            /**
             * Using `$orderItemProduct` instead of `$product`.
             */
            $properties = apply_filters_ref_array(self::PRODUCT_PROPERTIES_FILTER, [$properties, $orderItemProduct]);
        }

        return $properties;
    }

    /**
     * @since 3.14.0
     * 
     * @return array|mixed
     */
    public function getItemVolumes($orderItem = null)
    {
        if ( is_null($orderItem) ) {
            return [];
        }
        $orderItemProduct = new MLMSoftWCOrderItemProduct( $orderItem->get_id() );
        return $orderItemProduct->getMetaData();
    }

    /**
     * Aggregates all configured volume product fields (`volume_product_fields`)
     * for the whole order in one call.
     *
     * This is the single source of truth for volume aggregation, used both for
     * the NRM payload (@see self::sendVolumes()) and for the order edit screen
     * totals (@see \MLMSoft\integrations\woocommerce\admin\WCAdmin::showOrderPVTotal()),
     * so both places always report the same numbers regardless of which alias
     * (`PV`, `CV`, or any other configured property) is actually used on a project.
     *
     * Reads ONLY the snapshot stored on order items (`_msi_*`,
     * @see MLMSoftWCOrderItemProduct) — never the current product card values.
     * Product card values change over time, so using them for an existing order
     * would make WooCommerce reports and NRM data diverge.
     *
     * The `hasVolumeProductFields()` check is done INSIDE this method (not left
     * to the caller) so it is safe to call from anywhere: if the order items have
     * no snapshot, this always returns an empty array `[]`, never a map of zeros
     * that could be mistaken for real (zero) volumes. Orders without a snapshot
     * must be migrated (fill in the `_msi_*` order item meta) before their
     * volumes can be reported or sent — callers that need to tell "no snapshot"
     * apart from "snapshot with zero totals" for diagnostics/UX purposes (e.g. to
     * show a different message) should still call
     * {@see self::hasVolumeProductFields()} explicitly, as `sendVolumes()` does.
     *
     * @since 3.32.0
     *
     * @return array Map: volumeProperty (alias) => aggregated value. Empty array
     *               if the order items have no volume fields snapshot.
     */
    public function getVolumeTotals(): array
    {
        /**
         * @since 3.32.0 Starting with this version, an empty array is returned if the order's `order_items` does not contain the snapshot with the `_msi_` prefix.
         *               Previously, volumes were calculated from the current product card values.
         */
        $totals = $this->hasVolumeProductFields() ? $this->getOrderVolumes() : [];

        /**
         * Filters the aggregated volume totals for an order.
         *
         * @since 3.32.0
         *
         * @param array          $totals Map of volumeProperty (alias) => aggregated value.
         * @param MLMSoftWCOrder $this   This order.
         */
        return apply_filters('mlmsoft_integration_order_volume_totals', $totals, $this);
    }

    /**
     * @since 3.14.0
     */
    public function getVolumeSum($alias = ''): float
    {
        $volumeSum = 0;
        if ( $this->hasVolumeProductFields() ) {
            foreach( $this->get_items('line_item') as $orderItem ) {
                $orderItemProduct = new MLMSoftWCOrderItemProduct( $orderItem->get_id() );
                $volumeSum += (float) $orderItemProduct->getMeta($alias) * $orderItemProduct->get_quantity();
            }
        } else {
            //
            foreach( $this->get_items('line_item') as $orderItem ) {
                $orderItemData = $orderItem->get_data();

                /**
                 * Usage product variations.
                 * 
                 * @since 3.15.10
                 */
                if ( (int) $orderItemData['variation_id'] > 0 ) {
                    /** @var MLMSoftWCProductVariation $product */
                    $product = new MLMSoftWCProductVariation( wc_get_product_object(ProductType::VARIATION, $orderItemData['variation_id']) );
                } else {
                    /** @var MLMSoftWCProduct $product */
                    $product = new MLMSoftWCProduct(wc_get_product($orderItemData['product_id']));
                }

                $volumeSum += (float) $product->getVolume($alias) * $orderItem->get_quantity();
            }            
        }

        /**
         * Allow to filter this volume sum.
         *
         * @since 3.14.0
         * 
         * @param float          $volumeSum Volume sum.
         * @param string         $alias     The alias of meta key.
         * @param MLMSoftWCOrder $this      This order.
         */
        $volumeSum = apply_filters('mlmsoft_integration_order_volume_sum', $volumeSum, $alias, $this);

        return $volumeSum;
    }

    /**
     * @since 3.14.0
     */
    public function getPVSum(): float
    {
        return $this->getVolumeSum('PV');
    }

    /**
     * @since 3.14.0
     */
    public function getPVTotal(): float
    {
        return $this->getVolumeSum('PV');
    }

    /**
     * Symmetrical `CV` counterpart of {@see self::getPVSum()}.
     *
     * `PV` and `CV` are just two of the possible aliases configured in
     * `volume_product_fields` — this method does not assume `CV` equals `PV`,
     * it reads the `CV` alias independently via `getVolumeSum()`.
     *
     * @since 3.32.0
     */
    public function getCVSum(): float
    {
        return $this->getVolumeSum('CV');
    }

    /**
     * Symmetrical `CV` counterpart of {@see self::getPVTotal()}.
     *
     * @since 3.32.0
     */
    public function getCVTotal(): float
    {
        return $this->getVolumeSum('CV');
    }

    /**
     * @since 3.14.0
     */
    public function hasVolumeProductFields(): bool
    {
        $response = false;
        foreach( $this->get_items('line_item') as $orderItem ) {
            $orderItemProduct = new MLMSoftWCOrderItemProduct( $orderItem->get_id() );
            if ( $orderItemProduct->getMetaData() === null ) {
                //
            } else {
                /**
                 * If at least one order's item product has a meta with the prefix `MLMSoftWCOrderItemProduct::META_PREFIX`, 
                 * then we assume that the volume product fields (volume_product_fields) were loaded into the order items at the time of creation.
                 */
                $response = true;
                break;
            }
            
        }
        return $response;
    }    
}

# --- EOF
