<?php

namespace MLMSoft\core\models\user;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\MLMSoftDebug;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\MLMSoftOptions;
use stdClass;
use WP_Error;
use WP_Roles;
use WP_User;

class MLMSoftLocalUser extends WP_User
{
    const KEY_EXPIRATION = 7; //days

    const ACCOUNT_ID_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'account_id';
    const INVITE_CODE_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'invite_code';
    const STATUS_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'status';
    const USER_KEY_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'user_key';
    const USER_KEY_EXPIRATION_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'user_key_expiration';
    const INTERNAL_USER_FLAG_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'internal_user';

    /**
     * Unix time of the last syncWithRemote().
     *
     * @since 3.51.0 MLM-4610
     */
    const REMOTE_SYNC_TIME_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'remote_sync_time';

    /**
     * Prefix of the usermeta rows the API cache used until 3.51.0 (`mlmsoft_v3_api_cache_<url>`).
     * Nothing writes them any more, ApiCacheUsermetaCleanup removes the old ones.
     *
     * @since 3.20.0
     * @deprecated 3.51.0 MLM-4610 See API_CACHE_TRANSIENT_PREFIX.
     */
    const API_CACHE_META_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'api_cache_';

    /**
     * Transient prefix of cached api3 responses: `mlmsoft_v3_api3_cache_<md5 of the request>`.
     *
     * @since 3.51.0 MLM-4610
     */
    const API_CACHE_TRANSIENT_PREFIX = MLMSoftPlugin::PLUGIN_PREFIX . 'api3_cache_';

    /**
     * @var MLMSoftPlugin
     */
    private $mlmsoftPlugin;

    /**
     * @param int|string|stdClass|WP_User $id
     */
    public function __construct($id)
    {
        parent::__construct($id);
        $this->mlmsoftPlugin = MLMSoftPlugin::getInstance();
    }

    /**
     * @return MLMSoftLocalUser
     */
    public static function loadFromCurrent()
    {
        $user = wp_get_current_user();
        if (!$user) {
            $accountId = MLMSoftDebug::debugAccountId();
            if ($accountId) {
                return self::loadByAccountId($accountId);
            }
        }
        return new MLMSoftLocalUser($user);
    }

    /**
     * @param $accountId
     * @return false|static
     */
    public static function loadByAccountId($accountId)
    {
        $users = get_users(['meta_key' => self::ACCOUNT_ID_META_KEY, 'meta_value' => $accountId]);
        $user = isset($users[0]) ? $users[0] : null;
        if (!$user) {
            return false;
        }
        return new static($user);
    }

    /**
     * @param MLMSoftRemoteUser $remoteUser
     * @return false|static|WP_Error
     */
    public static function loadFromRemote($remoteUser)
    {
        $accountUser = self::loadByAccountId($remoteUser->getAccountField('id', ''));
        if ($accountUser) {
            return $accountUser;
        }

        $emailUser = get_user_by('email', $remoteUser->getProfileFieldValue('email'));
        if (is_wp_error($emailUser)) {
            return $emailUser;
        }
        if ($emailUser) {
            return new static($emailUser);
        }
        return false;
    }

    /**
     * @since 3.51.0 MLM-4610 Added `$password`: the user is created with it, so the login does not
     *               hash and save the password a second time.
     *
     * @param MLMSoftRemoteUser $remoteUser
     * @param string|null       $password
     * @return false|static
     */
    public static function create($remoteUser, $password = null)
    {
        $title = $remoteUser->getAccountField('title');

        $userdata = [
            'user_pass' => is_string($password) && $password !== '' ? $password : 'k9sdfk23asdf9s',
            'user_login' => $remoteUser->getProfileFieldValue('login'),
            'first_name' => $remoteUser->getProfileFieldValue('firstname'),
            'last_name' => $remoteUser->getProfileFieldValue('lastname'),
            'user_email' => $remoteUser->getProfileFieldValue('email'),
            'display_name' => $title,
            'nickname' => $title,
        ];

        $user_id = wp_insert_user($userdata);

        if (is_wp_error($user_id)) {
            return $user_id;
        }
        return new static($user_id);
    }

    /**
     * @return int|string
     */
    public function getAccountId()
    {
        $accountId = get_user_meta($this->ID, self::ACCOUNT_ID_META_KEY, true);
        if (empty($accountId)) {
            return 0;
        }
        return $accountId;
    }

    /**
     * @param integer $accountId
     */
    public function setAccountId($accountId)
    {
		/**
         * $existsAccountId = get_user_meta($this->ID, self::ACCOUNT_ID_META_KEY, true);
         * if ($existsAccountId) {
         *   update_user_meta($this->ID, self::ACCOUNT_ID_META_KEY, $accountId);
         * } else {
         *    add_user_meta($this->ID, self::ACCOUNT_ID_META_KEY, $accountId);
         *}
		 */
		
		/**
		 * Using `update_user_meta` function only to prevent adding multiple meta for each update.
		 * ( @see Description https://developer.wordpress.org/reference/functions/update_user_meta/ )
		 *
		 * @since 3.4.13
		 */
        update_user_meta($this->ID, self::ACCOUNT_ID_META_KEY, $accountId);
    }

    /**
     * Check if user is an internal user.
     *
     * @since 3.28.6 Administrators must always be internal users. If they are not, the flag will be forced to true.
     * 
     * @return bool
     */
    public function isInternalUser()
    {
        if ( in_array( 'administrator', (array) $this->roles ) ) {
            $internalUser = boolval(get_user_meta($this->ID, self::INTERNAL_USER_FLAG_META_KEY, true));
            if ( $internalUser ) {
                return $internalUser;
            }
            $this->setInternalUser(true);
        }
        return boolval(get_user_meta($this->ID, self::INTERNAL_USER_FLAG_META_KEY, true));
    }

    /**
     * @param boolean $flag
     */
    public function setInternalUser($flag)
    {
        update_user_meta($this->ID, self::INTERNAL_USER_FLAG_META_KEY, $flag);
    }

    /**
     * @since 3.51.0 MLM-4610 The object gets the new hash too. Before, `user_pass` kept the old
     *               hash, so a `wp_check_password()` against it right after failed.
     *
     * @param $password
     */
    public function setPassword($password)
    {
        wp_set_password($password, $this->ID);

        $fresh = get_userdata($this->ID);
        if ( $fresh && isset($this->data) ) {
            $this->data->user_pass = $fresh->user_pass;
        }
    }

    /**
     * @since 3.51.0 MLM-4610 Saves the time of the sync, see isRemoteSyncDue().
     *
     * @param MLMSoftRemoteUser $remoteUser
     */
    public function syncWithRemote($remoteUser)
    {
        $this->updateMeta($remoteUser);
        $this->updatePropertyValues($remoteUser);
        $this->updateUserRole($remoteUser);

        update_user_meta($this->ID, self::REMOTE_SYNC_TIME_META_KEY, time());
    }

    /**
     * Has the last syncWithRemote() been at least `$intervalMinutes` ago?
     *
     * @since 3.51.0 MLM-4610
     *
     * @param int $intervalMinutes 0 or less: always due.
     *
     * @return bool
     */
    public function isRemoteSyncDue(int $intervalMinutes): bool
    {
        if ( $intervalMinutes <= 0 ) {
            return true;
        }

        $lastSync = (int) get_user_meta($this->ID, self::REMOTE_SYNC_TIME_META_KEY, true);

        return time() - $lastSync >= $intervalMinutes * MINUTE_IN_SECONDS;
    }

    /**
     * @param MLMSoftRemoteUser $remoteUser
     * @return bool
     */
    public function updateMeta($remoteUser)
    {
        $accountId = $remoteUser->getAccountField('id');
        if (!$accountId) {
            return false;
        }

        if (!get_user_meta($this->ID, self::ACCOUNT_ID_META_KEY)) {
            add_user_meta($this->ID, self::ACCOUNT_ID_META_KEY, $accountId);
        } else {
            update_user_meta($this->ID, self::ACCOUNT_ID_META_KEY, $accountId);
        }

        $inviteCode = $remoteUser->getAccountField('invite_code');

        if (!get_user_meta($this->ID, self::INVITE_CODE_META_KEY)) {
            add_user_meta($this->ID, self::INVITE_CODE_META_KEY, $inviteCode);
        } else {
            update_user_meta($this->ID, self::INVITE_CODE_META_KEY, $inviteCode);
        }

        return true;
    }

    /**
     * @param MLMSoftRemoteUser $remoteUser
     * @return bool
     */
    public function updatePropertyValues($remoteUser)
    {
        $propertyData = $remoteUser->getPlanProperties();
        if (!$propertyData) {
            return false;
        }

        $statusPropertyAlias = $this->mlmsoftPlugin->options->statusPropertyAlias;

        if ($statusPropertyAlias && isset($propertyData[$statusPropertyAlias])) {
            $value = $propertyData[$statusPropertyAlias]['value'];
            update_user_meta($this->ID, self::STATUS_META_KEY, $value['raw']);
            return true;
        }

        return false;
    }

    /**
     * @param MLMSoftRemoteUser $remoteUser
     * @return bool
     */
    public function updateUserRole($remoteUser)
    {
        $propertyData = $remoteUser->getPlanProperties();
        if (!$propertyData) {
            return false;
        }

        $statusPropertyAlias = $this->mlmsoftPlugin->options->statusPropertyAlias;

        if ($statusPropertyAlias && isset($propertyData[$statusPropertyAlias])) {
            $status = $propertyData[$statusPropertyAlias]['value']['presentable'];
            return $this->setUserRole($status);
        }

        return false;
    }

    /**
     * @param string $name
     * @return bool
     */
    public function setUserRole($name)
    {
        $roles = (new WP_Roles())->roles;
        $roleKey = '';
        foreach ($roles as $key => $role) {
            if (mb_strtolower($role['name']) == mb_strtolower($name)) {
                $roleKey = $key;
                break;
            }
        }
        if (!empty($roleKey)) {
            $this->set_role($roleKey);
            return true;
        }
        return false;
    }

    public function getUserKey($updateIfExpired = true)
    {
        $expiration = get_user_meta($this->ID, self::USER_KEY_EXPIRATION_META_KEY, true);
        $updateKey = false;
        if (!$expiration || (time() > $expiration && $updateIfExpired)) {
            $expiration = time() + self::KEY_EXPIRATION * 24 * 60 * 60;
            update_user_meta($this->ID, self::USER_KEY_EXPIRATION_META_KEY, $expiration);
            $updateKey = true;
        }

        if ($updateKey) {
            $key = base64_encode(random_bytes(64));
            update_user_meta($this->ID, self::USER_KEY_META_KEY, $key);
        } else {
            $key = get_user_meta($this->ID, self::USER_KEY_META_KEY, true);
        }
        return $key;
    }

    /**
     * Seconds a cached api3 response lives: the "Cache expiration time" setting, 120 by default.
     *
     * @since 3.51.0 MLM-4610
     */
    public static function getApiCacheExpiry(): int
    {
        static $expiry = null;
        if ( is_null($expiry) ) {
            $expiry = (int) MLMSoftOptions::getInstance()->localUserCacheExpiry;
            if ( $expiry < 1 ) {
                $expiry = 120;
            }
        }
        return $expiry;
    }

    /**
     * Transient name of a cached response. The key is the request (URL and query params), not
     * the current WordPress user: these requests go with the integration token, so the answer
     * does not depend on who opened the page.
     *
     * @since 3.51.0 MLM-4610
     */
    public static function getApiCacheKey(string $url, array $params = []): string
    {
        $request = $url;
        if ( ! empty($params) ) {
            ksort($params);
            $request .= '?' . http_build_query($params);
        }
        return self::API_CACHE_TRANSIENT_PREFIX . md5($request);
    }

    /**
     * Cache a successful GET response.
     *
     * @since 3.20.0
     * @since 3.51.0 MLM-4610 Stored in a transient keyed by the request with a real TTL
     *               (object cache when the site has one) instead of the current user's usermeta.
     *               Added `$params`.
     */
    public static function setApiCache(string $url, array $response, array $params = []): bool
    {
        if ( ! self::isValidCacheUrl($url) ) {
            return false;
        }

        return set_transient(self::getApiCacheKey($url, $params), $response, self::getApiCacheExpiry());
    }

    /**
     * @since 3.20.0
     * @since 3.51.0 MLM-4610 Read from the transient, see setApiCache(). Added `$params`.
     *
     * @return array|false
     */
    public static function getApiCache(string $url, array $params = [])
    {
        if ( ! self::isValidCacheUrl($url) ) {
            return false;
        }

        $cached = get_transient(self::getApiCacheKey($url, $params));

        return is_array($cached) ? $cached : false;
    }

    /**
     * Drop the cached responses a write to `$url` makes stale: the URL itself and the account's
     * `info`, `profile` and `position`.
     *
     * @since 3.51.0 MLM-4610
     */
    public static function flushApiCache(string $url): void
    {
        if ( ! preg_match('/account\/(\d+)\//', $url, $matches) ) {
            return;
        }

        $accountId = $matches[1];
        $urls = [
            $url,
            "account/$accountId/info",
            "account/$accountId/profile",
            "account/$accountId/position",
        ];
        foreach ( array_unique($urls) as $staleUrl ) {
            delete_transient(self::getApiCacheKey($staleUrl));
        }
    }

    /**
     * @since 3.20.0
     * @since 3.51.0 MLM-4610 Public.
     *
     * Ex:
     *  - account/12345/info
     *  - account/12345/profile
     *  - account/12345/position
     */
    public static function isValidCacheUrl(string $url = ''): bool
    {
        if ( '' == $url ) {
            return false;
        }

        /**
         * Ex: preg_match('/account\/\d+\//', $url, $matches);
         */
        preg_match('/account\/\d+\/(info|profile|position)/', $url, $matches);

        if ( empty($matches) ) {
            return false;
        }

        return true;
    }    
}

# --- EOF
