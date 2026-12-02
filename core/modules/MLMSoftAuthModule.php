<?php
/**
 * File: MLMSoftAuthModule.php
 */
namespace MLMSoft\core\modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\core\models\user\MLMSoftRemoteUser;
use MLMSoft\core\lib\crypto\MLMSoftAesEncryption;
use WP_Error;
use WP_User;

class MLMSoftAuthModule
{
    const MLMSOFT_AUTH_SUCCESS_FILTER = 'mlmsoft_auth_success';
    const MLMSOFT_BEFORE_USER_AUTH_FILTER = 'mlmsoft_before_user_auth';
    const MLMSOFT_AUTH_USER_LOGIN_FILTER = 'mlmsoft_auth_user_login';

    /**
     * Transient prefix of the state of a login link from the online office, by the hash of the
     * username and the token. See checkRemoteUserAuth().
     *
     * @since 3.51.0 MLM-4610
     */
    const REMOTE_AUTH_STATE_PREFIX = MLMSoftPlugin::PLUGIN_PREFIX . 'remote_auth_';

    /**
     * Seconds a finished login (success or failure) answers repeats of the same link.
     *
     * @since 3.51.0 MLM-4610
     */
    const REMOTE_AUTH_DONE_TTL = 10;

    /**
     * Seconds a login in progress blocks repeats of the same link at most. Longer than
     * REMOTE_AUTH_DONE_TTL: under load one login took longer than 10 s.
     *
     * @since 3.51.0 MLM-4610
     */
    const REMOTE_AUTH_PROCESSING_TTL = 60;

    /**
     * Seconds a repeat waits for the login in progress to finish.
     *
     * @since 3.51.0 MLM-4610
     */
    const REMOTE_AUTH_WAIT = 5;

    /**
     * State values. A positive value is the ID of the user the link has logged in.
     *
     * @since 3.51.0 MLM-4610
     */
    const REMOTE_AUTH_PROCESSING = 0;
    const REMOTE_AUTH_FAILED = -1;

    /**
     * @var MLMSoftPlugin
     */
    private $mlmsoftPlugin;

    /**
     * @since 3.4.24
     */
    private $remoteUserAuth = false;

    /**
     * State transient of the login link handled in this request.
     *
     * @since 3.51.0 MLM-4610
     *
     * @var string
     */
    private $remoteAuthStateKey = '';
	
    /**
     * Constructor.  
     */    
    public function __construct()
    {
        $this->mlmsoftPlugin = MLMSoftPlugin::getInstance();
		
        /**
         * @since 3.4.24
         */
        $this->checkRemoteUserAuth();

        /**
         * @see wp-includes\pluggable.php
         */
        add_filter('authenticate', [$this, 'checkUserAuth'], 10, 3);

        /**
         * @see wp-includes\user.php
         */
        add_filter('password_reset', [$this, 'passwordReset'], 10, 2);
    }
	
    /**
     * Login via the link from the online office.
     *
     * @since 3.4.24
     * @since 3.7.0 Added `useOnlineOffice`, `onlineOfficeAuthSecretKey` options.
     */
    public function checkRemoteUserAuth()
    {
        if ( ! $this->mlmsoftPlugin->options->useOnlineOffice ) {
            return;
        }
        
        $secret = $this->mlmsoftPlugin->options->onlineOfficeAuthSecretKey;
        if ( empty($secret) && defined('MLMSOFT_REMOTE_AUTH_AES_PHRASE') ) {
            /**
             * @see wp-config.php
             */
            /** @disregard */
            $secret = MLMSOFT_REMOTE_AUTH_AES_PHRASE; 
        }

        if ( empty($secret) ) {
            return;
        }

        /**
         * Added `is_user_logged_in` function.
         *
         * @since 3.8.3
         */
        if ( isset($_GET['incorrect_credentials']) && ! is_user_logged_in() ) {
            wc_add_notice( 
                __('Login or password is incorrect', 'mlmsoft-integration'),					 
                'notice'
            );
        }

        if( isset($_GET['username']) && isset($_GET['token']) ) {
            
            /**
             * @since 3.8.3
             */
            if ( is_user_logged_in() ) {

                $currentUser = wp_get_current_user();

                /**
                 * Make sure the user is logged in under the specified name, otherwise terminate the session.
                 *
                 * @since 3.35.0
                 */
                if ( $currentUser->user_email == $_GET['username'] || $currentUser->user_login == $_GET['username'] ) {           

                    $query = '?'.$_SERVER['QUERY_STRING'];
                    $urlPiece = str_replace($query, '', $_SERVER['REQUEST_URI']);
                    wp_redirect( home_url( trim($urlPiece, '/') ) );
                    exit();

                } else {

                    $urlPiece  = '?token='.$_GET['token'];
                    $urlPiece .= '&username='.$_GET['username'];
                    wp_destroy_current_session();
                    wp_clear_auth_cookie();
                    wp_set_current_user( 0 );
                    wp_redirect(home_url($urlPiece));
                    exit();
                }
            }
            
            $username = sanitize_email($_GET['username']);
            $this->remoteUserAuth = true;

            /**
             * Users press the link again while the site is slow (05.10.2026 on newave.kz: up to
             * 233 times from one IP). A repeat of a link that is being handled or has just been
             * handled does not log in again, see handleRepeatedRemoteAuth().
             *
             * @since 3.51.0 MLM-4610
             */
            $this->remoteAuthStateKey = self::REMOTE_AUTH_STATE_PREFIX . md5($username . '|' . wp_unslash($_GET['token']));
            $state = $this->getRemoteAuthState();
            if ( false !== $state ) {
                $this->handleRepeatedRemoteAuth($state);
            }
            $this->setRemoteAuthState(self::REMOTE_AUTH_PROCESSING);
            
            $password = MLMSoftAesEncryption::decryptRemoteAuthToken($_GET['token'], $secret);
            
            if (!$password) {
                $this->setRemoteAuthState(self::REMOTE_AUTH_FAILED);
                wp_redirect( home_url('my-account/?incorrect_credentials') );
                exit;
            }
            
            $this->checkUserAuth(null, $username, $password);

            /**
             * A successful login redirects and exits in checkUserAuth().
             *
             * @since 3.51.0 MLM-4610
             */
            $this->setRemoteAuthState(self::REMOTE_AUTH_FAILED);
        }
    }

    /**
     * Answer a repeat of a login link without logging in again: the user of a finished login
     * gets the auth cookie and the redirect, a failed one goes to the error, a login in progress
     * is waited for up to REMOTE_AUTH_WAIT seconds. If it is still running, the user goes to the
     * redirect page not logged in.
     *
     * @since 3.51.0 MLM-4610
     *
     * @param int $state
     *
     * @return never
     */
    protected function handleRepeatedRemoteAuth(int $state)
    {
        $deadline = microtime(true) + self::REMOTE_AUTH_WAIT;
        while ( self::REMOTE_AUTH_PROCESSING === $state && microtime(true) < $deadline ) {
            usleep(250000);
            $state = $this->getRemoteAuthState(true);
            if ( false === $state ) {
                break;
            }
        }

        if ( self::REMOTE_AUTH_FAILED === $state ) {
            wp_redirect( home_url('my-account/?incorrect_credentials') );
            exit;
        }

        if ( is_int($state) && $state > 0 ) {
            $user = get_userdata($state);
            if ( $user ) {
                wp_set_current_user($user->ID, $user->user_login);
                wp_set_auth_cookie($user->ID);
            }
        }

        wp_redirect($this->getRemoteAuthRedirectUrl());
        exit;
    }

    /**
     * @since 3.51.0 MLM-4610
     *
     * @param bool $fresh Bypass the in-memory caches (when waiting for another request).
     *
     * @return int|false
     */
    protected function getRemoteAuthState(bool $fresh = false)
    {
        if ( '' === $this->remoteAuthStateKey ) {
            return false;
        }

        if ( $fresh ) {
            if ( wp_using_ext_object_cache() ) {
                $value = wp_cache_get($this->remoteAuthStateKey, 'transient', true);
                return false === $value ? false : (int) $value;
            }
            wp_cache_delete('_transient_' . $this->remoteAuthStateKey, 'options');
            wp_cache_delete('_transient_timeout_' . $this->remoteAuthStateKey, 'options');
        }

        $value = get_transient($this->remoteAuthStateKey);

        return false === $value ? false : (int) $value;
    }

    /**
     * @since 3.51.0 MLM-4610
     *
     * @param int $state
     *
     * @return void
     */
    protected function setRemoteAuthState(int $state): void
    {
        if ( '' === $this->remoteAuthStateKey ) {
            return;
        }

        $ttl = self::REMOTE_AUTH_PROCESSING === $state ? self::REMOTE_AUTH_PROCESSING_TTL : self::REMOTE_AUTH_DONE_TTL;
        set_transient($this->remoteAuthStateKey, $state, $ttl);
    }

    /**
     * Where a login link leads: the page of the "Redirect after remote auth" option, the home
     * page by default.
     *
     * @since 3.5.2
     * @since 3.51.0 MLM-4610 Moved from checkUserAuth().
     *
     * @return string
     */
    protected function getRemoteAuthRedirectUrl(): string
    {
        $redirect_page = trim((string) $this->mlmsoftPlugin->options->redirectAfterRemoteAuth);
        $redirect_to = home_url();

        if ( !empty($redirect_page) ) {
            if ( 0 === strpos($redirect_page, $redirect_to) ) {
                /**
                 * The home URL is already contained in $redirect_page.
                 */
                 $redirect_to = $redirect_page;
            } else {
                if ( 0 === strpos($redirect_page, 'http') ) {
                    /**
                     * We consider the external URL to be incorrect.
                     * Do nothing here.
                     */
                } else {
                    $redirect_to = home_url($redirect_page);
                }
            }
        }

        return $redirect_to;
    }
	
    /**
     * @since 3.35.0 Typed params.
     * 
     * @param null|WP_User|WP_Error $user     WP_User if the user is authenticated. WP_Error or null otherwise.
     * @param string                $username Username or email address.
     * @param string                $password User password.
     */    
    public function checkUserAuth($user, $username, $password)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return $user;
        }
        $allowedUsers = $this->mlmsoftPlugin->options->allowedUsers;

        $internalUser = !empty($allowedUsers) && in_array($username, $allowedUsers) || isset($_REQUEST["standard_login"]) || isset($_COOKIE["standard_login"]);

        /**
         * ID of the local user whose saved password has just been checked against `$password`.
         *
         * @since 3.51.0 MLM-4610
         */
        $passwordCheckedUserId = 0;
        if (!$internalUser) {
            $wpUser = wp_authenticate_username_password($user, $username, $password);
            if (is_wp_error($wpUser)) {
                $wpUser = wp_authenticate_email_password($user, $username, $password);
            }
            if (!is_wp_error($wpUser)) {
                $mlmsoftUser = new MLMSoftLocalUser($wpUser);
                $internalUser = $mlmsoftUser->isInternalUser();
                if ( ! $user instanceof WP_User && $wpUser instanceof WP_User ) {
                    $passwordCheckedUserId = (int) $wpUser->ID;
                }
            }
        }
        if ($internalUser) {
            return $user;
        } else {
            remove_filter('authenticate', 'wp_authenticate_username_password', 20);
            remove_filter('authenticate', 'wp_authenticate_email_password', 20);
            remove_filter('authenticate', 'wp_authenticate_spam_check', 99);
        }

        if ($user instanceof WP_User) {
            return $user;
        }

        if (is_wp_error($user)) {
            return $user;
        }

        if (empty($username) || empty($password)) {
            $error = new WP_Error();
            if (empty($username)) {
                /**
                 * @since 3.6.5
                 */
                $error->add('empty_username', __('<strong>Error:</strong> The username field is empty.'));
            }
            if (empty($password)) {
                /**
                 * @since 3.6.5
                 */
                $error->add('empty_password', __('<strong>Error:</strong> The password field is empty.'));
            }
            return $error;
        }

        $action = isset($_GET['action']) ? $_GET['action'] : '';

        if (!is_user_logged_in() && $action !== 'logout') {

            $beforeAuth = apply_filters_ref_array(self::MLMSOFT_BEFORE_USER_AUTH_FILTER, [$user, $username, $password]);
            if ($beforeAuth instanceof WP_Error) {
                return $beforeAuth;
            }

            $userLogin = apply_filters_ref_array(self::MLMSOFT_AUTH_USER_LOGIN_FILTER, [$username, $password]);
            if ($userLogin instanceof WP_Error) {
                return $userLogin;
            }

            $sessionValues = [];
            if (array_key_exists('redirect_to', $_REQUEST)) {
                $sessionValues['redirect_to'] = esc_url_raw($_REQUEST['redirect_to']);
            }
            $sessionValues['rememberme'] = true;

            $this->mlmsoftPlugin->setSessionValues($sessionValues);

            $remoteUser = MLMSoftRemoteUser::loadByLoginAndPass($userLogin, $password);
            if (is_wp_error($remoteUser)) {
				/**
				 * Login or password is incorrect.
				 */
                return $remoteUser;
            }
            $localUser = MLMSoftLocalUser::loadFromRemote($remoteUser);
            $isNewUser = false;
            if (!$localUser) {
                $localUser = MLMSoftLocalUser::create($remoteUser, $password);
                $isNewUser = true;
            }
            if (is_wp_error($localUser)) {
                return $localUser;
            }

            /**
             * The password is saved only when it differs from the local one: `wp_set_password()`
             * hashes it with bcrypt and writes to the database on every login otherwise. A new user
             * is created with this password.
             *
             * @since 3.51.0 MLM-4610
             */
            $passwordMatches = $isNewUser
                || $passwordCheckedUserId === (int) $localUser->ID
                || wp_check_password($password, $localUser->data->user_pass, $localUser->ID);
            if ( ! $passwordMatches ) {
                $localUser->setPassword($password);
            }

            /**
             * Sync with NRM at most once per "remoteSyncInterval" minutes (30 by default, 0 = every
             * login). A new user, or a user found by email without the account ID, is synced now.
             *
             * @since 3.51.0 MLM-4610
             */
            $syncInterval = (int) $this->mlmsoftPlugin->options->remoteSyncInterval;
            $accountIdChanged = (string) $localUser->getAccountId() !== (string) $remoteUser->getAccountField('id', '');
            if ( $isNewUser || $accountIdChanged || $localUser->isRemoteSyncDue($syncInterval) ) {
                $localUser->syncWithRemote($remoteUser);
            }

            /**
             * @since 3.51.0 MLM-4610 Added 4th param `$remoteUser`: the user loaded from NRM, so
             *               handlers do not load it again.
             */
            $error = apply_filters_ref_array(self::MLMSOFT_AUTH_SUCCESS_FILTER, [$user, $localUser, $password, $remoteUser]);
            if ($error instanceof WP_Error) {
                return $error;
            }
		
            /**
             * @since 3.4.24
             * @since 3.51.0 MLM-4610 No second `wp_check_password()`: the local password matches
             *               `$password` here, it has been checked or just saved above.
             */
            if ( $this->isRemoteUserAuth() ) {
                wp_set_current_user($localUser->ID, $localUser->user_login);
                wp_set_auth_cookie($localUser->ID);

                $this->setRemoteAuthState((int) $localUser->ID);

                /**
                 * Redirect after login to the page specified in the option.
                 *
                 * @since 3.5.2
                 */
                wp_redirect($this->getRemoteAuthRedirectUrl());
                exit;
            }
			
            return $localUser;
        }

        return new WP_Error();
    }

    /**
     * @since 3.35.0 Typed params.
     * 
     * @param WP_User $user    The user.
	 * @param string  $newPass New user password.
     */
    public function passwordReset($user, $newPass)
    {
        $syncUsers = $this->mlmsoftPlugin->options->syncUsers;
        if (!$syncUsers) {
            return;
        }
        $remoteUser = MLMSoftRemoteUser::loadByWpUser($user);
        if ($remoteUser) {
            $remoteUser->setPassword($newPass);
        }
    }
	
    /**
     * @since 3.4.24
     *
     * @return boolean
     */
    public function isRemoteUserAuth()
    {
        return $this->remoteUserAuth;
    }
}

# --- EOF
