<?php
/**
 * File: WCAccountModule.php
 */

namespace MLMSoft\integrations\woocommerce\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;
use Exception;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\core\models\user\MLMSoftReferral;
use MLMSoft\core\models\user\MLMSoftRemoteUser;
use MLMSoft\integrations\woocommerce\models\user\MLMSoftRemoteWCUser;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway;
use MLMSoft\integrations\woocommerce\enums\SponsorProfileField;
use MLMSoft\integrations\woocommerce\enums\RegisterFieldStatus;
// use MLMSoft\integrations\woocommerce\modules\WCCheckoutModule;
use MLMSoft\integrations\woocommerce\modules\WooRegisterFieldsInitModule;

class WCAccountModule
{
    public const MLMSOFT_USER_PROFILE_FILTER = 'mlmsoft_user_profile';
    public const MLMSOFT_USER_REGISTER_USERNAME_FILTER = 'mlmsoft_user_register_username';

    /**
     * @var MLMSoftPlugin
     */
    private $mlmsoftPlugin;

    /**
     * @var WCIntegrationOptions
     */
    private $options;

    /**
     * @var array
     *
     * @since 3.30.0
     */
    private $accountFields;

    /**
     * Constructor.
     *
     * @param MLMSoftPlugin $mlmsoftPlugin
     * @param WCIntegrationOptions $options
     */
    public function __construct($mlmsoftPlugin, $options)
    {
        $this->mlmsoftPlugin = $mlmsoftPlugin;
        $this->options = $options;

        /**
         * @since 3.30.0
         */
        add_action('init', [$this, 'on__init']);

        /**
         * @since 3.7.1
         */
        add_filter('woocommerce_registration_errors', array($this, 'checkPaymentMethod'), 9, 3);
        //
        add_filter('woocommerce_registration_errors', array($this, 'checkRegistrationPossibility'), 12, 3);
        add_filter('woocommerce_new_customer_data', array($this, 'newCustomerData'), 100, 2);
        add_action('woocommerce_created_customer', array($this, 'createdCustomer'), 10, 3);
        add_action('woocommerce_save_account_details', array($this, 'saveAccountDetails'), 10, 1);

        /**
         * @since 3.13.0
         * @see wp-admin\user-edit.php
         */
        // add_action('edit_user_profile_update', array($this, 'saveAccountDetails'), 10, 1);
        add_action('edit_user_profile_update', array($this, 'userProfileUpdate'), 10, 1);

        /**
         * @since 3.6.2
         * @since 3.30.0 @deprecated
         */
        // add_action('woocommerce_register_form', array($this, 'addSponsorField'), 1);

        /**
         * @since 3.30.0
         */
        add_action('woocommerce_register_form_start', [$this, 'addRegisterFieldsTop'], 1);
        add_action('woocommerce_register_form', [$this, 'addRegisterFieldsBottom'], 1);

        /**
         * @since 3.30.0 Filters registration errors before a customer account is registered.
         */
        add_filter('woocommerce_registration_errors', [$this, 'validateRegisterFields'], 20, 3);

        /**
         * @since 3.15.0
         * @since 3.30.0 @deprecated
         */
        // add_action('woocommerce_register_form_start', array($this, 'addBillingPhoneField'), 50);

        /**
         * @since 3.13.0
         */
        add_action( 'admin_notices', [$this, 'adminNotices'] );
    }

    /**
     * @since 3.30.0
     */
    public function on__init()
    {
        new WooRegisterFieldsInitModule();
    }

    /**
     * @since 3.30.0
     */
    public function getAccountFields(): array
    {
        if ( is_null($this->accountFields) ) {
            $this->accountFields = $this->getRegisterFieldsModule()->getAccountFields();
        }
        return $this->accountFields;
    }

    /**
     * Status of the `billing_phone` field added to the registration page by third-party code.
     *
     * Required by default; Enabled when the Phone register field has the External status
     * (External & Required keeps Required).
     *
     * @since 3.30.0 Inside checkRegistrationPossibility().
     * @since 3.48.2 Separate method, External status.
     */
    public function getExternalBillingPhoneFieldStatus(string $phone): string
    {
        $billingPhoneFieldStatus = RegisterFieldStatus::REQUIRED;

        $phoneField = $this->getRegisterFieldsModule()->getOptionField(WCIntegration::BILLING_PHONE_FIELD_NAME);
        if ( ! empty($phoneField['external']) && empty($phoneField['_required']) ) {
            $billingPhoneFieldStatus = RegisterFieldStatus::ENABLED;
        }

        /**
         * Allows filter the status of the "billing phone" field added by third-party code.
         *
         * Correct return values:
         *  - required (RegisterFieldStatus::REQUIRED)
         *  - enabled (RegisterFieldStatus::ENABLED)
         *  - disabled (RegisterFieldStatus::DISABLED)
         *
         * @since 3.30.0
         *
         * @param string $billingPhoneFieldStatus Billing phone field status.
         * @param string $phone                   Phone value.
         */
        return (string) apply_filters(
            'mlmsoft_integration_billing_phone_field_status',
            $billingPhoneFieldStatus,
            $phone
        );
    }

    /**
     * @since 3.30.0
     * @since 3.32.1 Validate by `field_name` (fixes invite-code / sponsor field POST key mismatch).
     * @since 3.48.2 External & Required phone field.
     *
     * @param WP_Error $errors
     * @param string $username
     * @param string $email
     */
    public function validateRegisterFields($errors, $username, $email)
    {
        if ( ! $this->options->registerFieldsSupportEnabled ) {
            return $errors;
        }

        $accountFields = $this->getAccountFields();

        $error_fields = [];
        foreach ($accountFields as $key => $field) {
            if ( isset( $field['required'] ) && $field['required'] ) {
                /**
                 * @since 3.32.1 Use `field_name` so invite-code mode checks the correct POST key.
                 */
                $postKey = $field['field_name'] ?? $key;
                if ( empty( $_POST[ $postKey ] ) ) {
                    $error_fields[] = ''.$field['label'].'';
                }
            }
        }

        /**
         * An External & Required phone field is rendered by third-party code, so it is not among `$accountFields`.
         * Checked only when the field was submitted: a third-party form may leave it out on purpose.
         *
         * @since 3.48.2
         */
        $phoneField = $this->getRegisterFieldsModule()->getOptionField(WCIntegration::BILLING_PHONE_FIELD_NAME);
        if (
            ! empty($phoneField['external']) && ! empty($phoneField['_required'])
            && ! is_checkout()
            && isset($_POST[WCIntegration::BILLING_PHONE_FIELD_NAME]) && is_string($_POST[WCIntegration::BILLING_PHONE_FIELD_NAME])
        ) {
            $phone = sanitize_text_field(stripslashes($_POST[WCIntegration::BILLING_PHONE_FIELD_NAME]));
            if ( '' === $phone && RegisterFieldStatus::REQUIRED === $this->getExternalBillingPhoneFieldStatus($phone) ) {
                $error_fields[] = $phoneField['label'];
            }
        }

        if ( ! empty($error_fields) ) {

            /**
             * The expected object `$errors` can be null, so to avoid the error, we create a WP_Error object.
             *
             * @since 3.32.0
             */
            if ( is_null($errors) ) {
                $errors = new WP_Error();
            }

            $prefix = MLMSoftPlugin::translate('Missing required profile field');
            if ( count($error_fields) > 1 ) {
                $prefix = MLMSoftPlugin::translate('Missing required profile fields');
            }
            $errors->add(
                'registration_validation_error',
                $prefix.' <strong>'.implode(', ', $error_fields).'</strong>'
            );
        }

        return $errors;
    }

    /**
     * @since 3.13.0
     */
    public function adminNotices()
    {
        global $pagenow;
        if ( 'user-edit.php' !== $pagenow ) {
            return;
        }

        $errorMessage = [];
        $errorMessage['profile']  = 'Error updating user profile';
        $errorMessage['password'] = 'Error updating user password';
        $key = sanitize_text_field($_GET['error']);
        if ( isset($_GET['error']) && array_key_exists( $key, $errorMessage ) ) {
            $notice  = '<div class="notice notice-error">';
            $notice .=   '<p>';
            $notice .=     $errorMessage[$key];
            $notice .=   '</p>';
            $notice .= '</div>';
            echo $notice;
        }
    }

    /**
     * @since 3.30.0
     */
    public function getRegisterFieldsModule()
    {
        static $module = null;
        if ( is_null($module) ) {
            $module = new WooRegisterFieldsModule();
        }
        return $module;
    }

    /**
     * Add registration fields to the part of the page that is located above the Woocommerce email input field.
     *
     * @since 3.30.0
     */
    public function addRegisterFieldsTop()
    {
        if ( ! $this->options->registerFieldsSupportEnabled ) {
            return;
        }

        $accountFields = $this->getRegisterFieldsModule()->getAccountFields('top');

        if ( ! empty($accountFields) ) {
            foreach( $accountFields as $accountField ) {
                $field_name = $accountField['field_name'];
                $value = $this->getFieldValue($field_name);
                $accountField = $this->checkField($accountField, $value);
                woocommerce_form_field($field_name, $accountField, $value);
            }
        }
    }

    /**
     * Add registration fields to the part of the page that is located below the Woocommerce email input field.
     *
     * @since 3.30.0
     */
    public function addRegisterFieldsBottom()
    {
        if ( ! $this->options->registerFieldsSupportEnabled ) {
            return;
        }

        $accountFields = $this->getRegisterFieldsModule()->getAccountFields('bottom');

        if ( ! empty($accountFields) ) {
            foreach( $accountFields as $accountField ) {
                $field_name = $accountField['field_name'];
                $value = $this->getFieldValue($field_name);
                $accountField = $this->checkField($accountField, $value);
                woocommerce_form_field($field_name, $accountField, $value);
            }
        }
    }

    /**
     * @since 3.30.0 Checking a field for special conditions.
     * @since 3.32.1 Readonly only when the value came from the referral cookie,
     *               not after a failed registration re-render with a manually typed value.
     *               Compare the rendered value against the cookie-derived value instead of
     *               just checking `$_POST`: a `readonly` HTML input is still submitted with
     *               the form, so after ANY failed registration (e.g. duplicate phone) the
     *               sponsor value would already be present in `$_POST`, making the old check
     *               think the visitor had edited it and permanently drop `readonly`.
     */
    public function checkField(array $accountField, string|int $value): array
    {
        $sponsorFields = [
            WCIntegration::SPONSOR_ID_FIELD_NAME,
            WCIntegration::SPONSOR_REF_CODE_FIELD_NAME,
        ];

        if ( ! in_array( $accountField['field_name'], $sponsorFields, true ) ) {
            return $accountField;
        }

        $cookieValue = $this->getCookieFieldValue( $accountField['field_name'] );
        $fromCookie  = $cookieValue !== null && $cookieValue !== '' && (string) $cookieValue === (string) $value;

        // Allow editing unless the rendered value still matches what the referral cookie provides.
        if ( ! $fromCookie ) {
            unset( $accountField['custom_attributes']['readonly'] );
            return $accountField;
        }

        /**
         * Show the sponsor from the referral cookie according to the `sponsor_display` setting.
         * Only for a readonly field: an editable one may hold any other sponsor typed by hand,
         * and the line would still name the referral sponsor.
         * @since 3.48.0
         */
        if ( empty( $accountField['custom_attributes']['readonly'] ) ) {
            return $accountField;
        }

        $referral = $this->getCookieReferral();
        if ( $referral ) {
            $description = $this->getRegisterFieldsModule()->getSponsorDescription($referral);
            if ( '' !== $description ) {
                $accountField['description'] = $description;
            }
        }

        return $accountField;
    }

    /**
     * The referral from the referral cookie, loaded once per request.
     *
     * @since 3.48.0
     * @return MLMSoftReferral|false
     */
    private function getCookieReferral()
    {
        static $referrals = [];

        if ( empty( $_COOKIE[ MLMSoftPlugin::REFERRAL_COOKIE_NAME ] ) ) {
            return false;
        }

        $inviteCode = $_COOKIE[ MLMSoftPlugin::REFERRAL_COOKIE_NAME ];

        if ( ! array_key_exists($inviteCode, $referrals) ) {
            $referrals[$inviteCode] = MLMSoftReferral::loadByInviteCode( $inviteCode );
        }

        return $referrals[$inviteCode];
    }

    /**
     * Resolve the sponsor value that the referral cookie alone would provide, ignoring
     * any posted form data. Used to tell a resubmitted (untouched) readonly value apart
     * from a value the visitor actually typed.
     *
     * @since 3.32.1
     */
    private function getCookieFieldValue(string $fieldKey): ?string
    {
        if ( empty( $_COOKIE[ MLMSoftPlugin::REFERRAL_COOKIE_NAME ] ) ) {
            return null;
        }

        $inviteCode = $_COOKIE[ MLMSoftPlugin::REFERRAL_COOKIE_NAME ];

        if ( $fieldKey === WCIntegration::SPONSOR_REF_CODE_FIELD_NAME ) {
            return $inviteCode;
        }

        if ( $fieldKey === WCIntegration::SPONSOR_ID_FIELD_NAME ) {
            $referral = $this->getCookieReferral();
            if ( $referral ) {
                $id = $referral->getAccountField('id', null);
                return is_null($id) ? null : (string) $id;
            }
        }

        return null;
    }

    /**
     * Get a register field value.
     *
     * @since 3.6.2
     * @since 3.30.0 Get the value of a register field for any given key.
     * @since 3.32.1 Reuse `getCookieFieldValue()` and also support the cookie fallback
     *               for the invite-code sponsor field, not just the numeric Sponsor ID one.
     */
    public function getFieldValue(string $fieldKey = ''): string
    {
        if ( '' == $fieldKey ) {
            return '';
        }

        $sponsorFields = [
            WCIntegration::SPONSOR_ID_FIELD_NAME,
            WCIntegration::SPONSOR_REF_CODE_FIELD_NAME,
        ];

        $value = !empty($_POST[$fieldKey]) ? $_POST[$fieldKey] : '';

        if ( '' === $value && in_array($fieldKey, $sponsorFields, true) ) {
            $value = $this->getCookieFieldValue($fieldKey) ?? '';
        }

        return $value;
    }

    /**
     * Add a sponsor field to my-account page.
     *
     * @since 3.6.2
     * @since 3.30.0 @deprecated
     */
    // public function addSponsorField()
    // {
    //     $sponsorFieldStatus = $this->options->registrationSponsorFieldStatus;

    //     if (empty($sponsorFieldStatus) || 'disabled' === $sponsorFieldStatus) {
    //         return;
    //     }

    //     $value = !empty($_POST[WCIntegration::SPONSOR_ID_FIELD_NAME]) ? $_POST[WCIntegration::SPONSOR_ID_FIELD_NAME] : '';
    //     if (!$value && !empty($_COOKIE[MLMSoftPlugin::REFERRAL_COOKIE_NAME])) {
    //         $inviteCode = $_COOKIE[MLMSoftPlugin::REFERRAL_COOKIE_NAME];
    //         $referral = MLMSoftReferral::loadByInviteCode($inviteCode);
    //         if ($referral) {
    //             $value = $referral->getAccountField('id', null);
    //         }
    //     }

    //     $field = WCCheckoutModule::getSponsorIdField();

    //     woocommerce_form_field(WCIntegration::SPONSOR_ID_FIELD_NAME, $field, $value);
    // }

    /**
     * Add a billing phone field to my-account page.
     *
     * @since 3.15.0
     * @since 3.30.0 @deprecated
     */
    // public function addBillingPhoneField()
    // {
    //     $billingPhoneFieldStatus = $this->options->billingPhoneFieldStatus;

    //     if (empty($billingPhoneFieldStatus) || 'disabled' === $billingPhoneFieldStatus) {
    //         return;
    //     }

    //     $field = [
    //         'type'              => 'text',
    //         'label'             => __('Phone', 'woocommerce'),
    //         'required'          => $billingPhoneFieldStatus === 'required' ? true : false,
    //         'field_name'        => 'billing_phone',
    //         'custom_attributes' => ['data-source' => 'msi']
    //     ];

    //     $value = !empty($_POST[WCIntegration::BILLING_PHONE_FIELD_NAME]) ? $_POST[WCIntegration::BILLING_PHONE_FIELD_NAME] : '';

    //     woocommerce_form_field(WCIntegration::BILLING_PHONE_FIELD_NAME, $field, $value);
    // }

    /**
     * Check the payment method before registering a new user on the checkout page
     * to prevent the user and order from being created when the "Pay with bonus" option is selected.
     *
     * @since 3.7.1
     *
     * @param WP_Error $errors
     * @param string $username
     * @param string $email
     * @return mixed
     */
    public function checkPaymentMethod($errors, $username, $email)
    {
        if (is_checkout()) {

            if (!empty($_POST['payment_method']) && $_POST['payment_method'] === MLMSoftEWalletGateway::GATEWAY_ID) {

                /**
                 * @see mlm-soft-integration\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway.php
                 */
                $message = apply_filters(
                    'mlmsoft_integration_checkout_ewallet_payments_message',
                    MLMSoftPlugin::translate('This payment system is not meant for direct payments.')
                );

                if (!empty($message)) {
                    $errors->add('error', $message, 'error');
                }
            }
        }

        return $errors;
    }

    /**
     * The callback will be fired on the `my-account` and `checkout` pages.
     *
     * @since 3.30.0 New checking rules have been added.
     *
     * @param WP_Error $errors
     * @param string $username
     * @param string $email
     * @return mixed
     */
    public function checkRegistrationPossibility($errors, $username, $email)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return $errors;
        }

        /**
         * Check billing_phone field.
         *
         * The `billing_phone` check is performed for the `my-account` & `checkout` pages.
         *
         * @since 3.30.0
         */
        $phone = isset($_REQUEST[WCIntegration::BILLING_PHONE_FIELD_NAME]) ? $_REQUEST[WCIntegration::BILLING_PHONE_FIELD_NAME] : false;

        /**
         * Disable phone number verification on the checkout page.
         *
         * @since 3.32.0
         */
        if ( is_checkout() ) {
            $phone = false;
        }

        if ( $phone !== false ) {

            if ( ! empty($phone) ) {
                $phone = sanitize_text_field( stripslashes($phone) );
            }

            $accountFields = $this->getAccountFields();
            $billingPhoneField = isset($accountFields[WCIntegration::BILLING_PHONE_FIELD_NAME]) ? $accountFields[WCIntegration::BILLING_PHONE_FIELD_NAME] : false;

            $billingPhoneFieldStatus = RegisterFieldStatus::DISABLED;
            if ( $billingPhoneField === false ) {

                /**
                 * A case where the `billing_phone` field is added to the registration page
                 * by a third-party plugin or code and also requires processing.
                 *
                 * @since 3.30.0
                 */
                if ( is_string($phone) ) {
                    $billingPhoneFieldStatus = $this->getExternalBillingPhoneFieldStatus($phone);
                }

            } else {
                if ( isset($billingPhoneField['required']) ) {
                    if ( $billingPhoneField['required'] ) {
                        $billingPhoneFieldStatus = RegisterFieldStatus::REQUIRED;
                    } else {
                        $billingPhoneFieldStatus = RegisterFieldStatus::ENABLED;
                    }
                }
            }

            $uniquenessCheck = false;
            switch($billingPhoneFieldStatus) {
                case RegisterFieldStatus::DISABLED :
                    // Do nothing.
                    break;
                case RegisterFieldStatus::ENABLED :
                    if ( ! empty($phone) ) {
                        $uniquenessCheck = true;
                    }
                    break;
                case RegisterFieldStatus::REQUIRED :
                    $uniquenessCheck = true;
                    break;
                default:
                    //
            }

            if ( $uniquenessCheck ) {

                $phone = $this->getClearedPhone($phone);
                $unique = MLMSoftRemoteUser::phoneUniqueness($phone);

                /**
                 * @since 3.32.0
                 */
                if ( is_null($errors) ) {
                    $errors = new WP_Error();
                }

                if ( is_string($unique) ) {
                    $errors->add('error', __($unique, 'mlmsoft-integration'), 'error');
                    return $errors;
                }

                if ( ! $unique ) {
                    $errors->add('error', __('An account with this phone number is already registered.', 'mlmsoft-integration'), 'error');
                    return $errors;
                }
            }
        }

        /**
         * Check email field.
         *
         * @since 3.30.0
         */
        $accountExists = MLMSoftRemoteUser::checkExists($email);

        if ($accountExists) {
            /**
             * @since 3.9.10
             */
            $errors->add('error', __('User with this email already exists.', 'mlmsoft-integration'), 'error');
            return $errors;
        }

        /**
         * Check referral.
         */
        $referral = $this->getReferralFromRequest();
        if (is_wp_error($referral)) {
            if ( is_null($errors) ) {
                $errors = new WP_Error();
            }
            $errors->add('error', $referral->get_error_message());
            return $errors;
        }

        if (!$referral) {
            /**
             * @since 3.32.1 The remote MLM API always requires a sponsor to create an
             * account ("sponsorId parameter required"), so fail fast here instead of
             * letting the request reach `newCustomerData()` / the remote API call.
             *
             * @param bool $sponsorRequired Whether a sponsor is required to register. Default true.
             */
            $sponsorRequired = apply_filters('mlmsoft_integration_sponsor_required', true);
            if ( $sponsorRequired ) {
                if ( is_null($errors) ) {
                    $errors = new WP_Error();
                }
                $errors->add('error', MLMSoftPlugin::translate('Sponsor ID is required to create an account.'));
            }
            return $errors;
        }

        $_REQUEST[WCIntegration::SPONSOR_REF_CODE_FIELD_DATA_NAME] = $referral->getAccount();

        return $errors;
    }

    /**
     * @param array $newUser An array of customer (user) data.
     *
     * @since 3.32.1 Never return `WP_Error` here: this filter's result is passed
     *   straight into `wp_insert_user()` without an `is_wp_error()` check
     *   (see `wc_create_new_customer()`), and `wp_insert_user()` casts any
     *   non-array/non-WP_User/non-ArrayAccess object to `(array)`, which for
     *   `WP_Error` yields its own `errors`/`error_data` properties instead of
     *   `user_login`/`user_email`/`user_pass`. That silently produced
     *   WordPress's generic "Cannot create a user with an empty login name."
     *   error instead of our real message. Throwing an `Exception` instead is
     *   safe: `WC_Form_Handler::process_registration()` wraps the whole
     *   `wc_create_new_customer()` call in try/catch and shows
     *   `$e->getMessage()` as a normal notice.
     */
    public function newCustomerData($newUser)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return $newUser;
        }

        $referral = $this->getReferralFromRequest();
        if (is_wp_error($referral)) {
            throw new Exception($referral->get_error_message());
        }

        $login = wc_strtolower($newUser['user_email']);
        $password = $newUser['user_pass'];
        $sponsorId = $referral ? (int) $referral->getAccountField('id', 0) : 0;

        $profile = [
            'firstname' => sanitize_text_field(stripslashes($_REQUEST['billing_first_name'])),
            'lastname' => sanitize_text_field(stripslashes($_REQUEST['billing_last_name'])),
            'email' => wc_strtolower($newUser['user_email']),
            'phone' => sanitize_text_field(stripslashes($_REQUEST['billing_phone'])),
        ];

        $profile = apply_filters_ref_array(self::MLMSOFT_USER_PROFILE_FILTER, [$profile, $sponsorId]);

        if ( ! $sponsorId ) {
            throw new Exception(MLMSoftPlugin::translate('Sponsor ID is required to create an account.'));
        }

        // Let API exceptions (e.g. from MLMSoftApi3::post()) propagate: same reasoning as above.
        $remoteUser = MLMSoftRemoteUser::createNew($login, $password, $sponsorId, $profile);

        if (!$remoteUser) {
            throw new Exception(MLMSoftPlugin::translate('Internal error. Can not create user'));
        }

        $userLogin = apply_filters_ref_array(self::MLMSOFT_USER_REGISTER_USERNAME_FILTER, [$profile['email'], $remoteUser]);
        if ($userLogin instanceof WP_Error) {
            throw new Exception($userLogin->get_error_message());
        }
        /**
         * Saving User Profile in Wordpress.
         */
        $newUser['user_login'] = $userLogin;
        $newUser['nickname'] = $profile['firstname'] . ' ' . $profile['lastname'];
        $newUser['first_name'] = $profile['firstname'];
        $newUser['last_name'] = $profile['lastname'];
        $newUser['user_email'] = $profile['email'];

        return $newUser;
    }

    /**
     * @param integer $user_id New customer (user) ID.
     * @param array   $newUser Array of customer (user) data.
     * @param string  $password_generated The generated password for the account.
     */
    public function createdCustomer($user_id, $newUser, $password_generated)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return;
        }

        $login = wc_strtolower($newUser['user_email']);
        $password = $newUser['user_pass'];

        $remoteUser = MLMSoftRemoteUser::loadByLoginAndPass($login, $password);

        /**
         * Both calls below used to run on whatever came back.
         * `loadByLoginAndPass()` returns a WP_Error on any failed sign-in
         * — an expired token, api3 unreachable, a login NRM does not
         * accept — and `loadFromRemote()` then called `getAccountField()`
         * on it, which is fatal. The fatal is raised inside
         * `wc_create_new_customer()`, so in a WooCommerce checkout it
         * killed the request before the order was created: the customer
         * got the white screen, the NRM account already existed, and no
         * order was ever placed. The account link is worth retrying
         * later; the order is not worth losing over it.
         *
         * @since 3.35.5
         */
        if (is_wp_error($remoteUser) || !$remoteUser) {
            $reason = is_wp_error($remoteUser) ? $remoteUser->get_error_message() : 'no account returned';
            error_log('MLM Soft Integration: WordPress user ' . $user_id . ' was not linked to its NRM account — ' . $reason);
            return;
        }

        /**
         * `loadFromRemote()` finds the local user by account id and then
         * by email, and returns false when it finds neither — which is
         * exactly the case here, since this user has just been created
         * and carries no account id yet. Its id is the argument of this
         * very hook, so use it.
         *
         * @since 3.35.5
         */
        $localUser = MLMSoftLocalUser::loadFromRemote($remoteUser);
        if (is_wp_error($localUser) || !$localUser) {
            $localUser = new MLMSoftLocalUser($user_id);
        }

        $localUser->syncWithRemote($remoteUser);
    }

    /**
     * @param int $wpUserId User ID being saved.
     */
    public function saveAccountDetails($wpUserId)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return;
        }

        $localUser = new MLMSoftLocalUser($wpUserId);
        $remoteUser = MLMSoftRemoteWCUser::loadByWpUser($localUser);
        if (!$remoteUser) {
            return;
        }
        try {
            $res = $remoteUser->updateWCProfile($localUser, $_REQUEST);
        } catch (Exception $e) {
            $res = false;
        }
        if (!$res) {
            wc_add_notice('Error updating user profile', 'error');
            return;
        }

        if (!empty($_REQUEST['password_1'])) {
            $res = $remoteUser->setPassword($_REQUEST['password_1']);
            if (!$res) {
                wc_add_notice('Error updating user password', 'error');
            }
        }
    }

    /**
     * @scope admin
     *
     * @since 3.13.0
     *
     * @param int $wpUserId User ID being saved.
     */
    public function userProfileUpdate($wpUserId)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return;
        }

        $localUser = new MLMSoftLocalUser($wpUserId);
        $remoteUser = MLMSoftRemoteWCUser::loadByWpUser($localUser);
        if (!$remoteUser) {
            return;
        }

        $updateAgain = false;
        try {
            $res = $remoteUser->updateWCProfile($localUser, $_REQUEST);
        } catch (Exception $e) {
            $res = false;
            if ( $e->getMessage() == 'Error when editing a profile field' ) {
                $updateAgain = true;
            }
        }

        if ( $updateAgain ) {
            $res = true;
            unset( $_REQUEST['billing_phone'] );
            try {
                $res = $remoteUser->updateWCProfile($localUser, $_REQUEST);
            } catch (Exception $e) {
                $res = false;
            }
        }

        if (!$res) {
            // wc_add_notice('Error updating user profile', 'error');
            $url = add_query_arg(
                [
                    'user_id' => $_REQUEST['user_id'],
                    'error'   => 'profile'
                ],
                admin_url('user-edit.php')
            );
            wp_redirect($url);
            exit;
        }

        if (!empty($_REQUEST['password_1'])) {
            $res = $remoteUser->setPassword($_REQUEST['password_1']);
            if (!$res) {
                // wc_add_notice('Error updating user password', 'error');
                $url = add_query_arg(
                    [
                        'user_id' => $_REQUEST['user_id'],
                        'error'   => 'password'
                    ],
                    admin_url('user-edit.php')
                );
                wp_redirect($url);
                exit;
            }
        }
    }

    /**
     * Resolve which sponsor field type to read from the registration request.
     *
     * Prefer new register_fields settings (Extra Options → Register Form);
     * fall back to legacy registration_sponsor_field, then to what was posted.
     *
     * @since 3.32.1
     */
    private function getSponsorProfileFieldType(): string
    {
        if ( $this->options->registerFieldsSupportEnabled ) {
            $registerFields = $this->options->registerFields;
            $sponsorField   = $registerFields[ WCIntegration::SPONSOR_ID_FIELD_NAME ] ?? null;

            if ( is_array( $sponsorField ) ) {
                $status = $sponsorField['status'] ?? RegisterFieldStatus::DISABLED;
                if ( $status !== RegisterFieldStatus::DISABLED ) {
                    $type = $sponsorField['sponsor_profile_field'] ?? '';
                    if ( $type === SponsorProfileField::ID || $type === SponsorProfileField::REFERRAL_CODE ) {
                        return $type;
                    }
                    return SponsorProfileField::ID;
                }
            }
        }

        $legacy = $this->options->registrationSponsorField;
        if ( $legacy === SponsorProfileField::ID || $legacy === SponsorProfileField::REFERRAL_CODE ) {
            return $legacy;
        }

        // Infer from the submitted form when options are missing / out of sync.
        if ( isset( $_REQUEST[ WCIntegration::SPONSOR_ID_FIELD_NAME ] ) ) {
            return SponsorProfileField::ID;
        }
        if ( isset( $_REQUEST[ WCIntegration::SPONSOR_REF_CODE_FIELD_NAME ] ) ) {
            return SponsorProfileField::REFERRAL_CODE;
        }

        return '';
    }

    /**
     * @since 3.30.0 Using `SponsorProfileField` class.
     * @since 3.32.1 Resolve field type via `getSponsorProfileFieldType()` (register_fields + legacy + POST).
     *
     * @return MLMSoftReferral|WP_Error|null
     */
    private function getReferralFromRequest()
    {
        /**
         * @since 3.32.1
         */
        $checkSponsorField = $this->getSponsorProfileFieldType();

        switch ($checkSponsorField) {
            // case 'id':
            case SponsorProfileField::ID :
                if (!isset($_REQUEST[WCIntegration::SPONSOR_ID_FIELD_NAME])) {
                    break;
                }
                $sponsorId = sanitize_text_field(stripslashes($_REQUEST[WCIntegration::SPONSOR_ID_FIELD_NAME]));
                if ($sponsorId) {
                    /**
                     * @since 3.32.1 Catch API failures when loading sponsor by account id.
                     */
                    try {
                        $referral = MLMSoftReferral::loadByAccountId($sponsorId);
                    } catch (Exception $e) {
                        return new WP_Error('error', MLMSoftPlugin::translate('Sponsor with this id doesn\'t exists.'));
                    }
                    if (!$referral) {
                        return new WP_Error('error', MLMSoftPlugin::translate('Sponsor with this id doesn\'t exists.'));
                    }
                } else {
                    $referral = MLMSoftReferral::loadFromSession();
                }
                return $referral;
            // case 'ref_code':
            case SponsorProfileField::REFERRAL_CODE :
                if (!isset($_REQUEST[WCIntegration::SPONSOR_REF_CODE_FIELD_NAME])) {
                    break;
                }
                $value = sanitize_text_field(stripslashes($_REQUEST[WCIntegration::SPONSOR_REF_CODE_FIELD_NAME]));
                if ($value) {
                    $referral = MLMSoftReferral::loadByInviteCode($value);
                    if (!$referral) {
                        return new WP_Error('error', MLMSoftPlugin::translate('Cannot find any sponsor with this sponsor referral code in the database.'));
                    }
                } else {
                    $referral = MLMSoftReferral::loadFromSession();
                }
                return $referral;
        }

        /**
         * @since 3.32.1 Last resort: session referral when field type is unknown / out of sync.
         */
        $sessionReferral = MLMSoftReferral::loadFromSession();
        return $sessionReferral ? $sessionReferral : null;
    }

    /**
     * @since 3.19.9
     */
    private function getClearedPhone(string $phone = ''): string
    {
        if ( '' == $phone ) {
            return $phone;
        }

        return str_replace([' ', '(', ')', '-'], '', $phone);
    }
}

# --- EOF
