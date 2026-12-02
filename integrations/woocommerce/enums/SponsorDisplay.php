<?php
/**
 * File: SponsorDisplay.php
 *
 * Class SponsorDisplay
 *
 * The "Sponsor: …" line under the sponsor field on the registration form: disabled / Full name / ID + Full name.
 *
 * @since 3.48.0
 */

namespace MLMSoft\integrations\woocommerce\enums;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 *
 */
final class SponsorDisplay {

    /**
     * @var string
     */
    const DISABLED = 'disabled';

    /**
     * @var string
     */
    const FULL_NAME = 'full_name';

    /**
     * @var string
     */
    const ID_FULL_NAME = 'id_full_name';

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return [self::DISABLED, self::FULL_NAME, self::ID_FULL_NAME];
    }
}

# --- EOF
