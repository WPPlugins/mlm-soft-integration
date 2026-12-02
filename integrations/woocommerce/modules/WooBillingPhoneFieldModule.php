<?php
declare(strict_types=1); 
/**
 * File: WooBillingPhoneFieldModule.php
 *
 * Class WooBillingPhoneFieldModule
 *
 * @since 3.45.0
 */

namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WooBillingPhoneFieldModule
{
    /**
     * Pinned intl-tel-input version — the assets under `assets/intl-tel-input/`
     * were built from this exact release. Bump deliberately (re-download +
     * re-inline the flag sprite) rather than floating on a "latest" tag.
     */
    public const ITI_VERSION = '29.2.3';

    /**
     * Options of the `billing_phone` register field; null until the first getOptions().
     *
     * @var array|null
     * @since 3.45.0
     * @since 3.50.1 Loaded lazily by getOptions(), not in the constructor.
     */
    protected $options;

    /**
     * Constructor.
     *
     * @since 3.50.1 Does not read the field options any more: the module is created in WCIntegration::init(),
     *   which can run before `init` (MSI started early by another plugin), and building them translates the field labels
     *   (WooRegisterFieldsModule::getRegisterFields()) — WordPress 6.7+ logs "_load_textdomain_just_in_time was called
     *   incorrectly" for `mlmsoft-integration`. The options are read on first use (getOptions()), from `wp_enqueue_scripts`.
     */
    public function __construct()
    {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueueAssets' ] );
    }

    /**
     * Options of the `billing_phone` register field (WooRegisterFieldsModule::getOptionField()), read once on first use.
     * Not before `init`: the callers run on `wp_enqueue_scripts` and later.
     *
     * @since 3.50.1
     *
     * @return array Empty when the field has no options.
     */
    protected function getOptions(): array
    {
        if ( is_null($this->options) ) {
            $this->options = (new WooRegisterFieldsModule())->getOptionField('billing_phone') ?? [];
        }
        return $this->options;
    }

    /**
     * Only load on pages that actually carry a phone field: checkout
     * (`is_checkout()` is true regardless of whether the Checkout page uses
     * the classic shortcode or the WooCommerce Blocks checkout — both are
     * enhanced, see assets/js/phone-field.js), the my-account "Addresses"
     * billing form, and the base my-account page (register/login form) for
     * logged-out visitors. Excludes the rest of `is_account_page()`
     * (orders, downloads, view-order, payment-methods, the dashboard, ...),
     * none of which render this field.
     *
     * The admin on/off switch (MLMSoftPhoneFieldCountriesPanel) is checked
     * first and short-circuits everything else below it.
     */
    private function shouldEnqueue(): bool
    {
        /**
         * @since 3.48.0
         * @since 3.48.2 A field with the External status is rendered by third-party code,
         *   the scripts are loaded for it too.
         * @since 3.50.1 Options through getOptions() (lazy).
         */
        $options = $this->getOptions();
        if ( empty( $options['_required'] ) && empty( $options['enabled'] ) && empty( $options['external'] ) ) {
            return false;
        }

        if ( ! isset($options['country_flag'], $options['country_flag']['enabled']) ) {
            return false;
        }

        if ( ! (bool) $options['country_flag']['enabled'] ) {
            return false;
        }

        /**
         * Escape hatch for developers/hosts to override programmatically
         * without touching the admin UI — independent of the admin option
         * above, e.g. `add_filter('mlmsoft_integration_phone_field_enhancement_enabled', '__return_false');`
         */
        if ( ! apply_filters( 'mlmsoft_integration_phone_field_enhancement_enabled', true ) ) {
            return false;
        }

        $shouldEnqueue = function_exists( 'is_checkout' ) && is_checkout();

        $shouldEnqueue = $shouldEnqueue || (
            function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'edit-address' )
        );

        $shouldEnqueue = $shouldEnqueue || (
            function_exists( 'is_account_page' ) && is_account_page() && ! is_user_logged_in()
        );

        /**
         * Lets a theme/custom form (e.g. a non-WooCommerce affiliate/business
         * sign-up page) opt in even where none of the above matches.
         *
         * @param bool $shouldEnqueue
         */
        return (bool) apply_filters( 'mlmsoft_integration_phone_field_enhancement_should_enqueue', $shouldEnqueue );
    }

    /**
     * Base URL for the self-hosted intl-tel-input assets under this plugin.
     */
    private function getAssetsBaseUrl(): string
    {
        return plugin_dir_url( MLMSOFT_V3_PLUGIN_FILE ) . 'integrations/woocommerce/assets/';
    }

    /**
     *
     */
    public function enqueueAssets()
    {
        if ( ! $this->shouldEnqueue() ) {
            return;
        }

        $base = $this->getAssetsBaseUrl();

        wp_enqueue_style(
            'mlmsoft-intl-tel-input',
            $base . 'intl-tel-input/css/intlTelInput.self-hosted.css',
            [],
            self::ITI_VERSION
        );

        /**
         * The library's own CSS wraps the input in `<div class="iti">` with
         * `display:inline-block` and no explicit width, so it doesn't stretch
         * to fill its container the way the theme's own full-width fields do
         * (visibly narrower than sibling fields like Street address/City).
         * Force it to behave like a normal block-level form field instead.
         * (The dial-code prefix's font size is matched to the input's own
         * computed size at runtime in JS instead of a hardcoded value here —
         * see `matchDialCodeFontSize()` in assets/js/phone-field.js.)
         */
        wp_add_inline_style(
            'mlmsoft-intl-tel-input',
            '.iti{display:block;width:100%;} .iti input.iti__tel-input{width:100%;}'
        );

        /**
         * `intlTelInputWithUtils.min.js` bundles the formatting/validation
         * layer (libphonenumber) directly, unlike the plain build — no
         * separate async `loadUtils` step, and no window where
         * strictMode/isValidNumber/getNumber are unavailable because a
         * second script hasn't finished loading yet.
         */
        wp_enqueue_script(
            'mlmsoft-intl-tel-input',
            $base . 'intl-tel-input/js/intlTelInputWithUtils.min.js',
            [],
            self::ITI_VERSION,
            true
        );

        /**
         * A real, versioned static file instead of `wp_add_inline_script` —
         * lets browsers cache it independently of the page HTML, and gives
         * it a normal `$deps` dependency edge on the library script above
         * (WordPress then guarantees load order regardless of markup
         * position, rather than relying on this script simply being
         * printed right after it). Dynamic, per-request PHP data
         * (selectors, allowed codes, server-detected country) is passed via
         * `wp_localize_script()` instead of string-interpolating it into
         * the file itself.
         */
        wp_enqueue_script(
            'mlmsoft-billing-phone-field',
            // plugin_dir_url( MLMSOFT_V3_PLUGIN_FILE ) . 'assets/js/phone-field.js',
            $base . 'mlmsoft-billing-phone-field.js', // @since 3.45.0 @todo minification
            [ 'mlmsoft-intl-tel-input' ],
            MLMSOFT_INTEGRATION_VERSION,
            true
        );

        wp_localize_script( 'mlmsoft-billing-phone-field', 'MSIBillingPhoneField', [
            'selectors'          => $this->getSelectors(),
            'allowedCodes'       => $this->getAllowedCountryCodes(),
            'detectedCountry'    => self::getServerDetectedCountry(), // @since 3.48.2 static
            'registerFieldScope' => $this->getRegisterFieldScope(), // @since 3.48.2
        ] );
    }

    /**
     * Which phone inputs of a registration form are enhanced, by the status of the Phone register field:
     * `msi` — the MSI register field only (Enabled, Enabled & Required), `external` — the fields rendered
     * by third-party code only (External, External & Required). Other forms (checkout, edit-address) are
     * not affected, see assets/mlmsoft-billing-phone-field.js.
     *
     * @since 3.48.2
     * @since 3.50.1 Options through getOptions() (lazy).
     */
    private function getRegisterFieldScope(): string
    {
        $options = $this->getOptions();
        return empty( $options['external'] ) ? 'msi' : 'external';
    }

    /**
     * CSS selectors for the phone inputs to enhance.
     *
     * Defaults cover WooCommerce's own classic `billing_phone` (checkout,
     * my-account edit-address, and the register-fields phone field, which
     * all share this field name — see WCIntegration::BILLING_PHONE_FIELD_NAME)
     * plus the WooCommerce Blocks checkout's own phone field, which has no
     * `name` attribute at all and is rendered under one of three different
     * ids depending on which address section supplies it.

     * @since 3.45.0
     */
    private function getSelectors(): array
    {
        return (array) apply_filters(
            'mlmsoft_integration_phone_field_selectors',
            [
                '#billing_phone',
                'input[name="billing_phone"]',
                '#phone',
                '#billing-phone',
                '#shipping-phone',
                '#shipping_phone',
            ]
        );
    }

    /**
     * Sanitize a comma/whitespace-separated string of ISO2 country codes
     * down to well-formed, lowercased, deduplicated codes.
     *
     * Shared with MLMSoftPhoneFieldCountriesPanel and
     * WooRegisterFieldsModule::getPhoneFieldAllowedCountryCodes() so none
     * of them drift — they all call this same method rather than keeping
     * their own copy of the regex.
     */
    public static function sanitizeCountryCodes( string $raw ): array
    {
        $parts = preg_split( '/[\s,]+/', strtolower( trim( $raw ) ), -1, PREG_SPLIT_NO_EMPTY );
        if ( ! is_array( $parts ) ) {
            return [];
        }

        $parts = array_filter( $parts, function ( $code ) {
            return (bool) preg_match( '/^[a-z]{2}$/', $code );
        } );

        return array_values( array_unique( $parts ) );
    }

    /**
     * Admin-configured country-code restriction — see
     * MLMSoftPhoneFieldCountriesPanel (Extra options page, below the
     * "Register Fields" panel). Empty = no restriction (default: full
     * country list, server-detected default country).
     *
     * @since 3.36.0
     * @since 3.37.0 Reads from WooRegisterFieldsModule instead of its own
     *   option — see class docblock [MLM-4441 lead review point 1].
     * @since 3.45.0
     */
    private function getAllowedCountryCodes(): array
    {
        /**
         * @since 3.50.1 Options through getOptions() (lazy).
         */
        $options = $this->getOptions();
        if ( isset($options['country_flag'], $options['country_flag']['country_list']) ) {
            return preg_split(
                '/[\s,;]+/',
                $options['country_flag']['country_list'],
                -1,
                PREG_SPLIT_NO_EMPTY
            );
        }

        return [];
    }

    /**
     * Resolve a default country entirely server-side — no client-side IP
     * lookup, no third-party service, no per-request external call:
     *
     * 1. The customer's own billing country, if WooCommerce already knows
     *    it (e.g. editing an existing address, or a returning customer).
     * 2. WooCommerce's own IP-based geolocation (`WC_Geolocation`), the
     *    same mechanism WooCommerce itself uses for tax/shipping — no
     *    external request, resolved from a bundled MaxMind database.
     * 3. The store's own configured base location (Settings → General),
     *    a real, admin-chosen default rather than an arbitrary hardcoded
     *    country.
     *
     * Falls through to '' (no default; the field shows the generic globe
     * icon) only if none of the above resolve to anything, which is the
     * globe icon default the library ships with — never an invented country.
     *
     * @since 3.48.2 Static: does not use `$this->options`, so it can be called without creating the module — the constructor creates WooRegisterFieldsModule.
     * @since 3.50.1 The constructor no longer creates WooRegisterFieldsModule (getOptions() does, on first use).
     */
    public static function getServerDetectedCountry(): string
    {
        $country = '';

        if ( function_exists( 'WC' ) && WC()->customer ) {
            $country = (string) WC()->customer->get_billing_country();
        }

        if ( '' === $country && class_exists( '\WC_Geolocation' ) ) {
            $geolocation = \WC_Geolocation::geolocate_ip();
            $country     = (string) ( $geolocation['country'] ?? '' );
        }

        if ( '' === $country && function_exists( 'wc_get_base_location' ) ) {
            $location = wc_get_base_location();
            $country  = (string) ( $location['country'] ?? '' );
        }

        return strtolower( $country );
    }
}

# --- EOF
