<?php declare(strict_types=1); 
/**
 * File: MLMSoftWooCheckoutSupportForm.php
 *
 * Class MLMSoftWooCheckoutSupportForm
 *
 * @since 3.15.5
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\integrations\woocommerce\WCIntegrationOptions;

class MLMSoftWooCheckoutSupportForm
{
    /**
     * @var string
     */
    const WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED = 'woo_checkout_block_support_enabled';

    /**
     * @var string
     */
    const WOO_CHECKOUT_PRESERVE_SHIPPING_METHOD = 'woo_checkout_preserve_shipping_method';    

    /**
     * @var string
     * 
     * @since 3.44.0
     */
    const WOO_CHECKOUT_PREVENT_REPEATED_SUBMISSION_OF_PAID_CART = 'woo_checkout_prevent_repeated_submission_of_paid_cart';  

    /**
     * Constructor.
     */
    public function __construct(){}
 
    /**
     *
     */
    public function getParams(): array
    {
        $opts = WCIntegrationOptions::getInstance();

        /**
         * @since 3.15.6
         */
        $wcSettingsAdvancedPageUrl = add_query_arg(
            [
                'page' => 'wc-settings',
                'tab'  => 'advanced'
            ],
            admin_url('admin.php')
        );

        /**
         * @since 3.15.6
         */
        $blockSupportEnableOptionHelperText  = 'For the payment module (MLM Soft E-Wallet) to work correctly on the block checkout page, '; 
        $blockSupportEnableOptionHelperText .= 'you need to set the value of the already created checkout block page in the `Checkout page` option.';
        $blockSupportEnableOptionHelperText .= 'See ';
        $blockSupportEnableOptionHelperLink  = 'Woocommerce Advanced settings page, Page setup section';
        $blockSupportEnableOptionHelperUrl   = $wcSettingsAdvancedPageUrl;

        /**
         * @since 3.44.0
         */
        $preventRepeatedSubmissionHelperText  = 'Repeated submission can occur when the checkout page takes a long time to send a request to the server. To prevent this, enable this option.';
        
        return [
            'wooCheckoutBlockSupportEnabled'      => $opts->wooCheckoutBlockSupportEnabled ?? false,
            'wooCheckoutPreserveShippingMethod'   => $opts->wooCheckoutPreserveShippingMethod ?? false,
            'blockSupportEnableOptionHelperText'  => $blockSupportEnableOptionHelperText,
            'blockSupportEnableOptionHelperLink'  => $blockSupportEnableOptionHelperLink,
            'blockSupportEnableOptionHelperUrl'   => $blockSupportEnableOptionHelperUrl,
            /**
             * @since 3.44.0
             */
            'wooCheckoutPreventRepeatedSubmissionOfPaidCart' => $opts->wooCheckoutPreventRepeatedSubmissionOfPaidCart ?? false,
            'preventRepeatedSubmissionHelperText'            => $preventRepeatedSubmissionHelperText
        ];
    }

    /**
     * @param array $request
     */    
    public function saveFields($request): bool
    {
        /**
         * @since 3.49.4 Fix for missing `formFields`.
         */
        $fields = json_decode($request['formFields'] ?? '');

        if ( ! is_array($fields) ) {
            return false;
        }
        
        $enabledFormFields = [
            self::WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED    => '',
            self::WOO_CHECKOUT_PRESERVE_SHIPPING_METHOD => '',
            self::WOO_CHECKOUT_PREVENT_REPEATED_SUBMISSION_OF_PAID_CART => ''
        ];
        
        foreach( $enabledFormFields as $enabledFormField => $value ) {
            
            foreach( $fields as $field ) {
                
                if ( $field->name === $enabledFormField ) {
                    $value = is_string($field->value) ? trim($field->value) : $field->value;
                    if ( $field->type == 'checkbox' ) {
                        $value = $field->checked;
                    }
                    $enabledFormFields[$enabledFormField] = sanitize_text_field($value);
                }
            }
        }

        if ( isset($enabledFormFields[self::WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED]) ) {                        
            $enabled = false;
            if ( 1 == $enabledFormFields[self::WOO_CHECKOUT_BLOCK_SUPPORT_ENABLED] ) {
                $enabled = true;
            }
            WCIntegrationOptions::getInstance()->__set('wooCheckoutBlockSupportEnabled', $enabled);   
        }

        if ( isset($enabledFormFields[self::WOO_CHECKOUT_PRESERVE_SHIPPING_METHOD]) ) {                        
            $enabled = false;
            if ( 1 == $enabledFormFields[self::WOO_CHECKOUT_PRESERVE_SHIPPING_METHOD] ) {
                $enabled = true;
            }
            WCIntegrationOptions::getInstance()->__set('wooCheckoutPreserveShippingMethod', $enabled);   
        }

        /**
         * @since 3.44.0
         */
        if ( isset($enabledFormFields[self::WOO_CHECKOUT_PREVENT_REPEATED_SUBMISSION_OF_PAID_CART]) ) {                        
            $enabled = false;
            if ( 1 == $enabledFormFields[self::WOO_CHECKOUT_PREVENT_REPEATED_SUBMISSION_OF_PAID_CART] ) {
                $enabled = true;
            }
            WCIntegrationOptions::getInstance()->__set('wooCheckoutPreventRepeatedSubmissionOfPaidCart', $enabled);   
        }

        return true;    
    }
}

# --- EOF
