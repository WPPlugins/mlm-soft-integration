<?php declare(strict_types=1); 
/**
 * File: MLMSoftOptions.php
 */
namespace MLMSoft\core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\base\WPOptionsBase;

/**
 * @since 3.5.5 Added property $domainSignature.
 * @since 3.7.0 Added property $onlineOfficeAuthSecretKey.
 * @since 3.7.0 Added property $useOnlineOffice.
 * @since 3.7.0 Added property $onlineOfficeMenuTitle.
 * @since 3.19.6 Added property $errorHandlingEnabled.
 * @since 3.19.7 Added property $errorHandlingProps.
 * @since 3.20.0 Added property $localUserCacheEnabled.
 * @since 3.20.0 Added property $localUserCacheExpiry.
 * @since 3.50.0 Removed property $domainSignature, see getDomainSignature().
 * @since 3.51.0 Added property $remoteSyncInterval (MLM-4610): minutes between syncs of a user with NRM on login, 0 = every login.
 */
 
/**
 * @property string $projectUrl [project_url]
 * @property string $onlineOfficeUrl [online_office]
 * @property string $api3Login [api3_login]
 * @property string $api3Password [api3_password]
 * @property string $_api3AccessToken [api3_access_token]
 * @property string $_api3RefreshToken [api3_refresh_token]
 * @property array $allowedUsers [allowed_users]
 * @property string $statusPropertyAlias (Status) [status_property_alias]
 * @property boolean $affiliateHeaderEnabled (false) [affiliate_header_enabled]
 * @property boolean $authorizedHeaderEnabled (false) [authorized_user_header_enabled]
 * @property boolean $syncUsers (true) [sync_users]
 * @property string $redirectAfterRemoteAuth [redirect_after_remote_auth]
 * @property string $onlineOfficeAuthSecretKey [online_office_auth_secret_key]
 * @property boolean $useOnlineOffice (false) [use_online_office]
 * @property string $onlineOfficeMenuTitle [online_office_menu_title]
 * @property string $errorHandlingEnabled (true) [api_error_handling_enabled]
 * @property array $errorHandlingProps [api_error_handling_props]
 * @property string $localUserCacheEnabled (false) [api_local_user_cache_enabled]
 * @property string $localUserCacheExpiry [api_local_user_cache_expiry]
 * @property string $remoteSyncInterval (30) [remote_sync_interval]
 */
class MLMSoftOptions extends WPOptionsBase
{
    /**
     * @since 3.48.2 Function public.
     */
    public function getOptionPrefix()
    {
        return MLMSoftPlugin::PLUGIN_PREFIX;
    }

    /**
     * Domain signature sent with NRM documents (`domainSignature`): the full host of `home_url()`,
     * lowercased, without a leading `www.`. E.g. `https://test.newave.kz/` -> `test.newave.kz`,
     * `https://www.newave.ru` -> `newave.ru`.
     *
     * It is computed on every call and never saved, so a site that gets a copy of another
     * site's database sends its own signature.
     *
     * @since 3.50.0 MLM-4786
     *
     * @return string
     */
    public static function getDomainSignature(): string
    {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $host = strtolower(rtrim($host, '.'));

        if ( str_starts_with($host, 'www.') ) {
            $host = substr($host, 4);
        }

        return $host;
    }
}

# --- EOF
