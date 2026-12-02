<?php
/**
 * File: CouponDiscountType.php
 *
 * Class CouponDiscountType
 *
 * @since 3.15.8
 * 
 * @see woocommerce\includes\wc-coupon-functions.php for Woo coupon types.
 */

namespace MLMSoft\integrations\woocommerce\enums;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enum class for the coupon discount types.
 */
final class CouponDiscountType {
    
	/**
	 * Fixed cart discount.
	 *
	 * @var string
	 */
	const FIXED_CART = 'fixed_cart';

	/**
	 * Fixed shipping discount.
	 *
	 * @var string
	 */
	const SHIPPING_DISCOUNT = 'shipping_discount';
}

# --- EOF
