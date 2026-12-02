<?php
/**
 * File: MLMSoftAccountInfoBlock.php
 */
namespace MLMSoft\pages\admin\user;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\components\admin\AdminComponentLoader;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;
use MLMSoft\traits\SignedAjaxApiTrait;
use WP_User;

class MLMSoftAccountInfoBlock
{
    use SignedAjaxApiTrait;

    public const ENDPOINT_NAME = MLMSoftPlugin::PLUGIN_PREFIX . 'user_profile_api';

    /** @var AdminComponentLoader */
    private $adminComponentLoader;

    public function __construct()
    {
        $this->adminComponentLoader = new AdminComponentLoader();
        add_action('edit_user_profile', [$this, 'showUserAccountInfo'], 10000, 1);
        add_action('show_user_profile', [$this, 'showUserAccountInfo'], 10000, 1);

        /**
         * @since 3.52.2 edit_users, and edit_user of the edited user in the handlers (canEditUser()); only `wp_ajax_`.
         */
        $this->addHandler('set-account-id', [$this, 'setAccountId'], 'edit_users');
        $this->addHandler('set-wp-user-info', [$this, 'setWpUserInfo'], 'edit_users');
        $this->initAdminOnly(self::ENDPOINT_NAME);
    }

    /**
     * The current user may edit the user `$userId` (WordPress meta capability edit_user: e.g. a shop manager only
     * customers); otherwise the request ends with 403.
     *
     * @since 3.52.2
     *
     * @param int $userId
     *
     * @return void
     */
    private function canEditUser($userId): void
    {
        if ( ! current_user_can('edit_users') || ! current_user_can('edit_user', $userId) ) {
            $this->sendError(MLMSoftPlugin::translate('You are not allowed to do this.'), 403);
        }
    }

    /**
     * @param WP_User $user
     */
    /**
     * @since 3.52.2 Only for a user who may edit this user (the same check as the API): a customer
     *               on his own profile page no longer gets the form, which could not be saved.
     */
    public function showUserAccountInfo($user)
    {
        if ( ! current_user_can('edit_users') || ! current_user_can('edit_user', $user->ID) ) {
            return;
        }
        $user = new MLMSoftLocalUser($user);
        $internalUsers = MLMSoftPlugin::getInstance()->options->allowedUsers;
		
		/**
		 * Typecast to prevent `PHP Fatal error: Argument $haystack must be of type array, string given` in in_array function.
		 * @since 3.4.13
		 */
        $internalUsers = (array) MLMSoftPlugin::getInstance()->options->allowedUsers;		
		
        $login = $user->user_login;
        $internalUser = $user->isInternalUser();
        if (in_array($login, $internalUsers) && !$internalUser) {
            $internalUser = true;
        }
        $this->adminComponentLoader->addScriptParams('accountInfo', ['accountId' => $user->getAccountId(), 'wpUserId' => $user->ID, 'internalUser' => $internalUser]);
        $this->adminComponentLoader->showComponent('account-info');
    }

    /**
     * @since 3.52.2 canEditUser().
     */
    public function setAccountId($body)
    {
        $accountId = $body['accountId'] ?? null;
        $userId = (int) ($body['wpUserId'] ?? 0);
        $this->canEditUser($userId);

        $user = new MLMSoftLocalUser($userId);
        if ($user->ID) {
            $user->setAccountId($accountId);
            return true;
        }
        return false;
    }

    /**
     * @since 3.52.2 canEditUser(); a change of the internal user status (option allowedUsers and
     *               the user meta) needs manage_options as well.
     */
    public function setWpUserInfo($body)
    {
        $userId = (int) ($body['wpUserId'] ?? 0);
        $this->canEditUser($userId);

        $user = new MLMSoftLocalUser($userId);
        if ($user->ID) {
            $userInfo = $body['userInfo'] ?? [];
            $accountId = $userInfo['accountId'] ?? null;

            $internalUser = boolval($userInfo['internalUser'] ?? false);

            $options = MLMSoftPlugin::getInstance()->options;
            $allowedUsers = $options->allowedUsers;

            $wasInternalUser = $user->isInternalUser()
                || (is_array($allowedUsers) && in_array($user->user_login, $allowedUsers));
            if ($internalUser !== $wasInternalUser && ! current_user_can('manage_options')) {
                $this->sendError(MLMSoftPlugin::translate('You are not allowed to do this.'), 403);
            }

            if (!$internalUser) {
                if (is_array($allowedUsers) && in_array($user->user_login, $allowedUsers)) {
                    $allowedUsers = array_diff($allowedUsers, [$user->user_login]);
                    $options->allowedUsers = $allowedUsers;
                }
            } else {
                if (!is_array($allowedUsers)) {
                    $allowedUsers = [];
                }
                if (!in_array($user->user_login, $allowedUsers)) {
                    $allowedUsers[] = $user->user_login;
                    $options->allowedUsers = $allowedUsers;
                }
            }

            $user->setAccountId($accountId);
            $user->setInternalUser($internalUser);
            return true;
        }
        return false;
    }
}