<?php
/**
 * File: CouponDiscountType.php
 *
 * Class RegisterFieldStatus
 *
 * @since 3.30.0
 */

namespace MLMSoft\integrations\woocommerce\enums;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 
 */
final class RegisterFieldStatus {
    
    /**
     * @var string
     */
    const DISABLED = 'disabled';

    /**
     * @var string
     */
    const ENABLED = 'enabled';

    /**
     * @var string
     */
    const REQUIRED = 'required';

    /**
     * The field is rendered by third-party code, MSI only processes it.
     * Allowed for `billing_phone` only.
     *
     * @since 3.48.2
     * @var string
     */
    const EXTERNAL = 'external';

    /**
     * Same as External, and the field is required.
     * Allowed for `billing_phone` only.
     *
     * @since 3.48.2
     * @var string
     */
    const EXTERNAL_REQUIRED = 'external_required';

    /**
     * @since 3.48.2
     */
    public static function isExternal(string $status): bool
    {
        return in_array($status, [self::EXTERNAL, self::EXTERNAL_REQUIRED], true);
    }
}

# --- EOF
