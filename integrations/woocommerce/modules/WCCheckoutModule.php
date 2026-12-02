<?php declare(strict_types=1); 
/**
 * File: WCCheckoutModule.php
 */

namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftReferral;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\enums\SponsorProfileField;

/**
 * @since 3.16.0
 */
use MLMSoft\admin\models\MLMSoftPaymentModuleL10nForm;

class WCCheckoutModule
{
    public const CHECKOUT_FIELDS_FILTER = MLMSoftPlugin::PLUGIN_PREFIX . 'checkout_fields';

    /**
     * How long a paid checkout order of the same cart counts as "just paid", in seconds.
     *
     * @since 3.47.0
     */
    public const REPEATED_CHECKOUT_WINDOW = 30 * MINUTE_IN_SECONDS;    

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_filter('woocommerce_checkout_get_value', array($this, 'checkoutGetValue'), 10, 2);
        add_filter('woocommerce_checkout_fields', array($this, 'addSponsorIdField'), 10, 2);

        /**
         * @since 3.16.0
         */
        add_filter('mlmsoft_integration_payment_module_l10n', [$this, 'paymentModuleL10n'], 10, 3);

        /**
         * Prevents a duplicate order when the checkout form is submitted again
         * after the previous submission has already been paid.
         *
         * @see woocommerce\includes\class-wc-checkout.php WC_Checkout::process_checkout()
         * @since 3.44.0
         */
        add_action('woocommerce_before_checkout_process', [$this, 'preventRepeatedCheckout']);
    }

    /**
     * Repeated submission of an already paid cart.
     *
     * The payment of the first submission can complete on the server while the client
     * never receives the response (e.g. proxy timeout, mobile connection drop). The cart
     * is still in the session, so WooCommerce would create a new order, because
     * `WC_Checkout::create_order()` resumes `order_awaiting_payment` only in `pending`/`failed` status.
     *
     * If `order_awaiting_payment` is already paid and has the same cart hash, the cart is
     * emptied and the customer is redirected to the "order received" page of that order.
     *
     * @since 3.44.0
     */
    public function preventRepeatedCheckout(): void
    {
        $preventRepeatedSubmission = WCIntegrationOptions::getInstance()->wooCheckoutPreventRepeatedSubmissionOfPaidCart;

        if ( ! $preventRepeatedSubmission ) {
            return;
        }

        if ( ! WC()->session || WC()->cart->is_empty() ) {
            return;
        }

        /**
         * @since 3.47.0
         */
        $order = $this->findRepeatedPaidOrder();
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        WC()->cart->empty_cart();
        WC()->session->set('order_awaiting_payment', null);

        // @translation
        $order->add_order_note(
            MLMSoftPlugin::PLUGIN_NOTE_PREFIX . ' Repeated checkout submission of the paid cart was blocked, the customer was redirected to the order received page.'
        );

        $redirect = $order->get_checkout_order_received_url();

        if ( ! wp_doing_ajax() ) {
            wp_safe_redirect($redirect);
            exit;
        }

        wp_send_json([
            'result'   => 'success',
            'redirect' => $redirect,
        ]);
    }

    /**
     * Finds the already paid order the current checkout submission repeats.
     *
     * `order_awaiting_payment` alone is not enough: `WC_Order::payment_complete()` resets it
     * to `false` in the same request the payment succeeds in, and the Stripe deferred intent
     * flow does not empty the cart (it is emptied on the "order received" page only).
     * So after a synchronous card payment whose response never reached the client the session
     * holds the full cart and no order. Only a payment completed outside of the session
     * (e.g. by a webhook) leaves `order_awaiting_payment` pointing to the paid order.
     *
     * Hence the fallback: the latest paid checkout order of the current customer, created within
     * {@see self::REPEATED_CHECKOUT_WINDOW}, with the same cart hash.
     * Guests are not looked up: matching by billing email would redirect anyone who types
     * that email to the "order received" page of somebody else's order.
     *
     * @since 3.47.0
     */
    protected function findRepeatedPaidOrder(): ?WC_Order
    {
        $customerId = get_current_user_id();
        $cartHash   = WC()->cart->get_cart_hash();

        $order = wc_get_order( absint( WC()->session->get('order_awaiting_payment') ) );
        if ( $this->isRepeatedPaidOrder($order, $customerId, $cartHash) ) {
            return $order;
        }

        if ( ! $customerId ) {
            return null;
        }

        /**
         * Filters the period (in seconds) during which a paid order of the same cart blocks a new checkout.
         * Return 0 to disable the lookup.
         *
         * @since 3.47.0
         */
        $window = (int) apply_filters(
            'mlmsoft_integration_repeated_checkout_window',
            self::REPEATED_CHECKOUT_WINDOW
        );
        if ( $window <= 0 ) {
            return null;
        }

        $orders = wc_get_orders([
            'type'         => 'shop_order',
            'customer_id'  => $customerId,
            'status'       => wc_get_is_paid_statuses(),
            'date_created' => '>' . ( time() - $window ),
            'orderby'      => 'date',
            'order'        => 'DESC',
            'limit'        => 10,
        ]);

        foreach ( $orders as $order ) {
            if ( 'checkout' === $order->get_created_via() && $this->isRepeatedPaidOrder($order, $customerId, $cartHash) ) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Whether the order is a paid order of the given customer placed for the same cart.
     *
     * @param WC_Order|false|null $order Result of {@see wc_get_order()}.
     *
     * @since 3.47.0
     */
    protected function isRepeatedPaidOrder($order, int $customerId, string $cartHash): bool
    {
        return $order instanceof WC_Order
            && $order->is_paid()
            && (int) $order->get_customer_id() === $customerId
            && $order->has_cart_hash($cartHash);
    }

    /**
     * @since 3.16.0
     * @since 3.30.0 Params are now typed.
     */
    public function paymentModuleL10n(array $l10n, $locale, bool $blockEditor)
    {
        $savedItems = WCIntegrationOptions::getInstance()->paymentModuleTranslations;
        if ( empty($savedItems) ) {
            return $l10n;
        }

        $paymentModule = $blockEditor ? MLMSoftPaymentModuleL10nForm::BLOCK_MODULE : MLMSoftPaymentModuleL10nForm::STANDARD_MODULE;

        $savedModuleItems = $savedItems[$paymentModule] ?? false;

        if ( ! $savedModuleItems ) {
            return $l10n;
        }

        foreach( $l10n as $key=>$l10nStr ) {
            foreach( $savedModuleItems as $savedModuleItem ) {
                if ( $l10nStr == $savedModuleItem->msgStr ) {
                    $l10n[$key] = $savedModuleItem->translation;
                    break;
                }
            }
        }
        
        return $l10n;
    }

    /**
     * 
     */
    public function checkoutGetValue($null, string $input)
    {
        if ($input == WCIntegration::SPONSOR_ID_FIELD_NAME) {
            $referral = MLMSoftReferral::loadFromSession();
			
            if ($referral) {
                return $referral->getAccountField('id', null);
            }
        }

        return null;
    }

    /**
     * 
     */
    public function addSponsorIdField(array $fields)
    {
        /**
         * @since 3.30.0 deprecated.
         */
        // $resultField = self::getSponsorIdField();
        // if (empty($resultField)) {
        //     return $fields;
        // }
        // $fields['account'][$resultField['field_name']] = $resultField;
        // return $fields;

        /**
         * @since 3.30.0
         */
        if ( ! WCIntegrationOptions::getInstance()->registerFieldsSupportEnabled ) {
            return $fields;
        }

        static $module = null;
        if ( is_null($module) ) {
            $module = new WooRegisterFieldsModule();
        }        
        $accountFields = $module->getAccountFields();

        $resultField = null;
        if ( ! empty( $accountFields[WCIntegration::SPONSOR_ID_FIELD_NAME] ) ) {
            $resultField = $accountFields[WCIntegration::SPONSOR_ID_FIELD_NAME];
            unset( $resultField['custom_attributes']['readonly'] );

            /**
             * @since 3.30.0
             * 
             * Add a new field to the account section of $fields array.
             */
            $fields['account'][$accountFields[WCIntegration::SPONSOR_ID_FIELD_NAME]['field_name']] = $resultField;
            if ( empty( $fields['account'][$accountFields[WCIntegration::SPONSOR_ID_FIELD_NAME]['field_name']]['class'] ) ) {
                $fields['account'][$accountFields[WCIntegration::SPONSOR_ID_FIELD_NAME]['field_name']]['class'] = [];
            }
            $fields['account'][$accountFields[WCIntegration::SPONSOR_ID_FIELD_NAME]['field_name']]['class'] = array_merge(
                $fields['account'][$accountFields[WCIntegration::SPONSOR_ID_FIELD_NAME]['field_name']]['class'],
                ['form-row-wide']
            );
        }

        /**
         * 
         */
        $resultField = apply_filters(self::CHECKOUT_FIELDS_FILTER, $resultField);

        if ( empty($resultField) || empty($resultField['field_name'] ) ) {
            return $fields;
        }

        /**
         * @since 3.30.0 @todo Add the ability to use $sponsor_id as a value for the WCIntegration::SPONSOR_ID_FIELD_NAME field.
         */
        // $sponsor_id = $this->checkoutGetValue(null, WCIntegration::SPONSOR_ID_FIELD_NAME);

        return $fields;
    }

    /**
     * @since 3.30.0 Using `SponsorProfileField` class.
     */
    public static function getSponsorIdField()
    {
        /**
         * Check `registration_sponsor_field_status` option.
         * @since 3.6.2
         */        
        $sponsorFieldStatus = WCIntegrationOptions::getInstance()->registrationSponsorFieldStatus;
        
        if ( empty($sponsorFieldStatus) || 'disabled' === $sponsorFieldStatus ) 
        {
            return null;
        }
        
        $checkSponsorField = WCIntegrationOptions::getInstance()->registrationSponsorField;
        
        $resultField = [];
        switch ($checkSponsorField) {
            // case 'id':
            case SponsorProfileField::ID :
                $resultField = [
                    'type' => 'number',
                    'label' => MLMSoftPlugin::translate('Sponsor ID'),
                    'required' => false,
                    'placeholder' => MLMSoftPlugin::translate('Sponsor ID'),
                    'field_name' => WCIntegration::SPONSOR_ID_FIELD_NAME
                ];
                break;
            // case 'ref_code':
            case SponsorProfileField::REFERRAL_CODE :
                $resultField = [
                    'type' => 'text',
                    'label' => MLMSoftPlugin::translate('Invite code'),
                    'required' => false,
                    'placeholder' => MLMSoftPlugin::translate('Invite code'),
                    'field_name' => WCIntegration::SPONSOR_REF_CODE_FIELD_NAME
                ];
                break;
        }
		
        /**
         * @since 3.6.2
         */
        if ( 'required' === $sponsorFieldStatus ) 
        {
            $resultField['required'] = true;
        }

        /**
         * @since 3.6.4
         */
        $sponsor_id = (new self)->checkoutGetValue(null, WCIntegration::SPONSOR_ID_FIELD_NAME);

        if ( ! is_null($sponsor_id) && (int) $sponsor_id > 0 ) 
        {
            
            /**
             * Check `registration_sponsor_field_attribute` option.
             *
             * Option has 2 values:
             *	- None: empty string (by default)
             *	- Readonly if cookie `referral` is set: readonly
             */        
            $sponsorFieldAttribute = WCIntegrationOptions::getInstance()->registrationSponsorFieldAttribute;

            if ( ! empty($sponsorFieldAttribute) )
            {
                $sponsorFieldAttribute = strtolower($sponsorFieldAttribute);
            }

            if ( in_array($sponsorFieldAttribute, ['readonly']) ) 
            {
                $resultField['custom_attributes'] = [$sponsorFieldAttribute=>$sponsorFieldAttribute];
            }
            
        }
		
        $resultField = apply_filters(self::CHECKOUT_FIELDS_FILTER, $resultField);

        if (empty($resultField)) {
            return null;
        }

        return $resultField;
    }
}

# --- EOF
