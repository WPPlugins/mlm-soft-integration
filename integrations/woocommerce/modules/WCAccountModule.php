<?php


namespace MLMSoft\integrations\woocommerce\modules;


use Exception;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\core\models\user\MLMSoftReferral;
use MLMSoft\core\models\user\MLMSoftRemoteUser;
use MLMSoft\integrations\woocommerce\models\user\MLMSoftRemoteWCUser;
use MLMSoft\integrations\woocommerce\WCIntegration;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\integrations\woocommerce\modules\WCCheckoutModule; // @since 3.6.2
use MLMSoft\integrations\woocommerce\paymentGateways\eWallet\MLMSoftEWalletGateway; // @since 3.7.1
use WP_Error;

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
     * WCAccountModule constructor.
     * @param MLMSoftPlugin $mlmsoftPlugin
     * @param WCIntegrationOptions $options
     */
    public function __construct($mlmsoftPlugin, $options)
    {
        $this->mlmsoftPlugin = $mlmsoftPlugin;
        $this->options = $options;

        /**
         * @since 3.7.1
         */
        add_filter('woocommerce_registration_errors', array($this, 'checkPaymentMethod'), 9, 3);

        add_filter('woocommerce_registration_errors', array($this, 'checkRegistrationPossibility'), 10, 3);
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
         */
        add_action('woocommerce_register_form', array($this, 'addSponsorField'), 1);

        /**
         * @since 3.15.0
         */
        add_action('woocommerce_register_form_start', array($this, 'addBillingPhoneField'), 50);

        /**
         * @since 3.13.0
         */
        add_action( 'admin_notices', [$this, 'adminNotices'] );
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
     * Add a sponsor field to my-account page.
     *
     * @since 3.6.2
     */
    public function addSponsorField()
    {
        $sponsorFieldStatus = $this->options->registrationSponsorFieldStatus;

        if (empty($sponsorFieldStatus) || 'disabled' === $sponsorFieldStatus) {
            return;
        }

        $value = !empty($_POST[WCIntegration::SPONSOR_ID_FIELD_NAME]) ? $_POST[WCIntegration::SPONSOR_ID_FIELD_NAME] : '';
        if (!$value && !empty($_COOKIE[MLMSoftPlugin::REFERRAL_COOKIE_NAME])) {
            $inviteCode = $_COOKIE[MLMSoftPlugin::REFERRAL_COOKIE_NAME];
            $referral = MLMSoftReferral::loadByInviteCode($inviteCode);
            if ($referral) {
                $value = $referral->getAccountField('id', null);
            }
        }

        $field = WCCheckoutModule::getSponsorIdField();

        woocommerce_form_field(WCIntegration::SPONSOR_ID_FIELD_NAME, $field, $value);
    }

    /**
     * Add a billing phone field to my-account page.
     *
     * @since 3.15.0
     */
    public function addBillingPhoneField()
    {
        $billingPhoneFieldStatus = $this->options->billingPhoneFieldStatus;

        if (empty($billingPhoneFieldStatus) || 'disabled' === $billingPhoneFieldStatus) {
            return;
        }

        $field = [
            'type'              => 'text',
            'label'             => __('Phone', 'woocommerce'),
            'required'          => $billingPhoneFieldStatus === 'required' ? true : false,
            'field_name'        => 'billing_phone',
            'custom_attributes' => ['data-source' => 'msi']
        ];

        $value = !empty($_POST[WCIntegration::BILLING_PHONE_FIELD_NAME]) ? $_POST[WCIntegration::BILLING_PHONE_FIELD_NAME] : '';

        woocommerce_form_field(WCIntegration::BILLING_PHONE_FIELD_NAME, $field, $value);
    }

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
        $accountExists = MLMSoftRemoteUser::checkExists($email);

        if ($accountExists) {
            /**
             * @since 3.9.10
             */
            $errors->add('error', __('User with this email already exists.', 'mlmsoft-integration'), 'error');
            return $errors;
        }

        /**
         * @since 3.15.0
         */

        /**
         * Billing Phone Field
         */        
        $billingPhoneFieldStatus = $this->options->billingPhoneFieldStatus;

        $phone = isset($_REQUEST[WCIntegration::BILLING_PHONE_FIELD_NAME]) ? $_REQUEST[WCIntegration::BILLING_PHONE_FIELD_NAME] : false;

        if ( $phone && is_string($billingPhoneFieldStatus) ) {

            $phone = sanitize_text_field( stripslashes($phone) );
            
            $uniquenessCheck = false;
            switch($billingPhoneFieldStatus) {
                case 'enabled' :
                    if ( ! empty($phone) ) {
                        $uniquenessCheck = true;
                    }
                    break;
                case 'required' :
                    $uniquenessCheck = true;
                    break;
            }

            if ( $uniquenessCheck ) {
                $unique = MLMSoftRemoteUser::phoneUniqueness($phone);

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
         * External Billing Phone Field
         */
        $externalBillingPhoneFieldStatus = $this->options->externalBillingPhoneFieldStatus;

        $phone = isset($_REQUEST[WCIntegration::EXTERNAL_BILLING_PHONE_FIELD_NAME]) ? $_REQUEST[WCIntegration::EXTERNAL_BILLING_PHONE_FIELD_NAME] : false;

        if ( $phone && is_string($externalBillingPhoneFieldStatus) ) {

            $phone = sanitize_text_field( stripslashes($phone) );
            
            $uniquenessCheck = false;
            switch($externalBillingPhoneFieldStatus) {
                case 'enabled' :
                    if ( ! empty($phone) ) {
                        $uniquenessCheck = true;
                    }
                    break;
                case 'required' :
                    $uniquenessCheck = true;
                    break;
            }

            if ( $uniquenessCheck ) {
                $unique = MLMSoftRemoteUser::phoneUniqueness($phone);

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

        $referral = $this->getReferralFromRequest();
        if (is_wp_error($referral)) {
            return $referral;
        }

        if (!$referral) {
            return $errors;
        }

        $_REQUEST[WCIntegration::SPONSOR_REF_CODE_FIELD_DATA_NAME] = $referral->getAccount();

        return $errors;
    }

    public function newCustomerData($newUser)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return $newUser;
        }

        $referral = $this->getReferralFromRequest();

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

        $remoteUser = MLMSoftRemoteUser::createNew($login, $password, $sponsorId, $profile);

        if (!$remoteUser) {
            return new WP_Error('', MLMSoftPlugin::translate('Internal error. Can not create user'));
        }

        $userLogin = apply_filters_ref_array(self::MLMSOFT_USER_REGISTER_USERNAME_FILTER, [$profile['email'], $remoteUser]);
        if ($userLogin instanceof WP_Error) {
            return $userLogin;
        }
        // Saving User Profile in Wordpress
        $newUser['user_login'] = $userLogin;
        $newUser['nickname'] = $profile['firstname'] . ' ' . $profile['lastname'];
        $newUser['first_name'] = $profile['firstname'];
        $newUser['last_name'] = $profile['lastname'];
        $newUser['user_email'] = $profile['email'];

        return $newUser;
    }

    public function createdCustomer($user_id, $newUser, $password_generated)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return;
        }

        $login = wc_strtolower($newUser['user_email']);
        $password = $newUser['user_pass'];

        $remoteUser = MLMSoftRemoteUser::loadByLoginAndPass($login, $password);
        $localUser = MLMSoftLocalUser::loadFromRemote($remoteUser);
        $localUser->syncWithRemote($remoteUser);
    }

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
     * @return MLMSoftReferral|WP_Error|null
     */
    private function getReferralFromRequest()
    {
        $checkSponsorField = $this->options->registrationSponsorField;

        switch ($checkSponsorField) {
            case 'id':
                if (!isset($_REQUEST[WCIntegration::SPONSOR_ID_FIELD_NAME])) {
                    break;
                }
                $sponsorId = sanitize_text_field(stripslashes($_REQUEST[WCIntegration::SPONSOR_ID_FIELD_NAME]));
                if ($sponsorId) {
                    $referral = MLMSoftReferral::loadByAccountId($sponsorId);
                    if (!$referral) {
                        return new WP_Error('error', MLMSoftPlugin::translate('Sponsor with this id doesn\'t exists.'));
                    }
                } else {
                    $referral = MLMSoftReferral::loadFromSession();
                }
                return $referral;
            case 'ref_code':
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

        return null;
    }
}
