<?php

namespace MLMSoft\core\models\user;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use MLMSoft\core\MLMSoftPlugin;
use WP_Error;

class MLMSoftRemoteUser
{
    /**
     * @since 3.9.4
     */
    const ACTIVE_ACCOUNT   = 1;
    const DISABLED_ACCOUNT = 2;
    const DELETED_ACCOUNT  = 3;

    /**
     * @since 3.19.10
     */    
    const TRANSIENT_TOKENS_KEY = 'mlmsoft_tokens_';

    /**
     * @var array
     */
    private $mlmsoftAccount;

    /**
     * @var MLMSoftPlugin
     */
    protected $mlmsoftPlugin;

    private $profile;
    private $planPositions;
    private $planProperties;

    public function __construct($mlmsoftUser)
    {
        $this->mlmsoftAccount = $mlmsoftUser;
        $this->mlmsoftPlugin = MLMSoftPlugin::getInstance();
    }

    public static function loadByAccountId($accountId)
    {
        return new static(self::loadUserData($accountId));
    }

    public static function loadByWpUser($wpUser)
    {
        $localUser = new MLMSoftLocalUser($wpUser);
        $accountId = $localUser->getAccountId();
        if (!$accountId) {
            return false;
        }
        try {
            $data = self::loadUserData($accountId);
        } catch (Exception $e) {
            return false;
        }
        return new static($data);
    }

    public static function loadByAccessToken($token)
    {
        return new static(self::loadUserDataByToken($token));
    }

    /**
     * @since 3.9.4
     */
    private static function getAccountStatusId($login, $mlmSoftPlugin = false): bool | int
    {
        global $wpdb;

        if ( ! $mlmSoftPlugin ) {
            $mlmSoftPlugin = MLMSoftPlugin::getInstance();
        }
        
        $metaKey = MLMSoftLocalUser::ACCOUNT_ID_META_KEY;
        
        $prefix = $wpdb->prefix;
        $query  = $wpdb->prepare("SELECT {$prefix}usermeta.meta_value FROM {$prefix}users 
                INNER JOIN {$prefix}usermeta ON ( {$prefix}users.ID = {$prefix}usermeta.user_id ) 
                WHERE 1=1 AND ( {$prefix}usermeta.meta_key = %s ) AND 
                (user_login LIKE %s OR user_email LIKE %s)",
                $metaKey,
                $login,
                $login
            );
        
        $accountId = $wpdb->get_col($query);

        $accountStatusId = false;    
        if ( ! empty($accountId) && isset($accountId[0]) && (int) $accountId[0] > 0 ) {
            
            $accountId = $accountId[0];
            $accountStatus = $mlmSoftPlugin->api3->get("account/$accountId/profile/account_status_id");
            if ( isset($accountStatus['value'], $accountStatus['value']['raw']) ) {
                $accountStatusId = (int) $accountStatus['value']['raw'];
            }
        }
        
        return $accountStatusId;
    }
    
    public static function loadByLoginAndPass($login, $password)
    {
        $mlmSoftPlugin = MLMSoftPlugin::getInstance();
        try {
            $loginResponse = $mlmSoftPlugin->api3->post('auth/login', [
                'login' => $login,
                'password' => $password,
                'networkAccount' => true
            ]);
        } catch (Exception $e) {

            /**
             * @since 3.9.4
             */
            $accountStatusId = self::getAccountStatusId($login, $mlmSoftPlugin);
            if ($accountStatusId) {
                if ( in_array($accountStatusId, [self::DISABLED_ACCOUNT, self::DELETED_ACCOUNT]) ) {
                    $message =  MLMSoftPlugin::translate('Your account access is restricted. Please contact website administrator.');
                }
            }

            $errors = new WP_Error();
            
            /**
             * @since 3.6.5
             */
            $message = $message ?? $e->getMessage();
            if ( $message === 'Login or password is incorrect' ) {
                /**
                 * Translation @see wp-includes\pluggable.php
                 */       
                $message = __( '<strong>Error:</strong> Invalid username, email address or incorrect password.');
            }
            
            $errors->add('error', $message, 'error');
            return $errors;
        }

        if (!$loginResponse['accessToken']) {
            $errors = new WP_Error();
            $errors->add('error', 'Invalid authorization', 'error');
            return $errors;
        }

        /**
         * @since 3.19.10
         */
        set_transient( self::TRANSIENT_TOKENS_KEY.md5($login), $loginResponse, 60 );        

        return static::loadByAccessToken($loginResponse['accessToken']);
    }

    public static function checkExists($email)
    {
        $mlmsoftPlugin = MLMSoftPlugin::getInstance();
        $res = $mlmsoftPlugin->api3->post('account/check-exists', [
            'email' => $email
        ]);
        return $res['exists'];
    }

    /**
     * @since 3.15.0
     * 
     * @return bool | string
     */
    public static function phoneUniqueness($phone)
    {
        $mlmsoftPlugin = MLMSoftPlugin::getInstance();
        $response = false;
        try {
            $res = $mlmsoftPlugin->api3->post(
                'account/uniqueness-check', 
                [
                    'phone' => $phone
                ]
            );
        } catch (Exception $e) {

            $exception = json_decode($e->getMessage());

            if (json_last_error() !== JSON_ERROR_NONE) {
                return 'JSON decoding error';
            }

            if ( isset( $exception->error, $exception->error->fields, $exception->error->fields->phone ) ) {
                $response = $exception->error->fields->phone[0] ?? false;
            }

            return $response;
        }

        if ( is_array($res) && $res['phoneUnique'] ) {
            $response = true;
        }

        return $response;
    }

    public static function createNew($login, $password, $sponsorId, $profile)
    {
        $mlmsoftPlugin = MLMSoftPlugin::getInstance();

        $res = $mlmsoftPlugin->api3->post('account/create', [
            'login' => $login,
            'password' => $password,
            'sponsorId' => $sponsorId,
            'profile' => $profile
        ]);

        if (!$res) {
            return false;
        }

        return static::loadByAccountId($res['info']['account']['id']);
    }


    public function getProfile($formatted = true)
    {
        if (!$this->profile) {
            $this->profile = $this->mlmsoftPlugin->api3->get('account/' . $this->getAccountField('id', 0) . '/profile');
        }
        if (!$this->profile) {
            return [];
        }
        if ($formatted) {
            return $this->formatProfile($this->profile);
        }
        return $this->profile;
    }

    public function getProfileField($fieldAlias, $default = false)
    {
        $profile = $this->getProfile();
        return $this->getFieldOrDefault($profile, $fieldAlias, $default);
    }

    public function getProfileFieldValue($fieldAlias, $default = '')
    {
        $profile = $this->getProfile();
        $field = $this->getFieldOrDefault($profile, $fieldAlias, $default);
        if (isset($field['value'], $field['value']['raw'])) {
            return $field['value']['raw'];
        }
        return $default;
    }

    public function getUserField($field, $default = false)
    {
        $users = $this->getFieldOrDefault($this->mlmsoftAccount, 'users', []);
        if (count($users) > 0) {
            return $this->getFieldOrDefault($users[0], $field, $default);
        }
        return $default;
    }

    public function getFullName()
    {
        return $this->getUserField('firstName') . ' ' . $this->getUserField('lastName');
    }

    public function getAccount()
    {
        return $this->mlmsoftAccount;
    }

    public function getAccountField($field, $default = false)
    {
        $account = $this->getAccount();
        return $this->getFieldOrDefault($account, $field, $default);
    }

    public function getPlanPositions()
    {
        if (!$this->planPositions) {
            $accountId = $this->getAccountField('id');
            $this->planPositions = $this->mlmsoftPlugin->api3->get("account/$accountId/position");
        }
        return $this->planPositions;
    }

    public function getPlanProperty($alias, $default = false)
    {
        $planProperties = $this->getPlanProperties();
        if (isset($planProperties[$alias])) {
            return $planProperties[$alias];
        }
        return $default;
    }

    public function getPlanPropertyValue($alias, $default = false)
    {
        $planProperties = $this->getPlanProperties();
        if (isset($planProperties[$alias])) {
            $planProperty = $planProperties[$alias];
            if (!empty($planProperty) && isset($planProperty['value'], $planProperty['value']['raw'])) {
                return $planProperty['value']['raw'];
            }
        }
        return $default;
    }

    public function getPlanProperties($formatted = true)
    {
        $this->getPlanPositions();
        if (!$this->planProperties) {
            $this->planProperties = [];
            foreach ($this->planPositions as $position) {
                $this->planProperties = array_merge($this->planProperties, $position['properties']);
            }
        }
        if ($formatted) {
            return $this->formatPropertyValues($this->planProperties);
        }
        return $this->planProperties;
    }

    public function setPassword($password)
    {
        $accountId = $this->getAccountField('id', 0);
        return $this->mlmsoftPlugin->api3->post("account/$accountId/set-password", [
            'password' => $password
        ]);
    }

    public function updateProfile($profile)
    {
        $accountId = $this->getAccountField('id', 0);
        $res = $this->mlmsoftPlugin->api3->put('account/' . $accountId . '/profile', [
            'profileFields' => $profile
        ]);
        return (bool)$res;
    }

    public function confirmField($field, $value)
    {
        $accountId = $this->getAccountField('id', 0);
        if (!$accountId) {
            return false;
        }
        $res = $this->mlmsoftPlugin->api3->put('account/' . $accountId . '/profile/' . $field, [
            'value' => $value,
            'forceConfirm' => true
        ]);
        return (bool)$res;
    }


    protected static function loadUserData($accountId)
    {
        $mlmsoftPlugin = MLMSoftPlugin::getInstance();
        return $mlmsoftPlugin->api3->get("account/$accountId/info");
    }

    protected static function loadUserDataByToken($token)
    {
        $mlmsoftPlugin = MLMSoftPlugin::getInstance();
        return $mlmsoftPlugin->api3->get('account/current', [], $token);
    }

    protected function formatProfile($data)
    {
        $result = [];
        foreach ($data as $item) {
            $result[$item['alias']] = $item;
        }
        return $result;
    }

    protected function formatPropertyValues($properties)
    {
        $result = [];
        foreach ($properties as $property) {
            $result[$property['alias']] = $property;
        }
        return $result;
    }

    protected function getFieldOrDefault($array, $field, $default)
    {
        if (isset($array[$field])) {
            return $array[$field];
        }
        return $default;
    }
}
