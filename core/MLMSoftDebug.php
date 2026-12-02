<?php
/**
 * File: MLMSoftDebug.php
 */
namespace MLMSoft\core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MLMSoftDebug
{
    public static function isDebug()
    {
        /** @disregard */
        return defined('MLMSOFT_DEBUG') && MLMSOFT_DEBUG;
    }

    /**
     * Skip the MSI request signature (SignHelper::validate()): MLMSOFT_DEBUG and MLMSOFT_DEBUG_SKIP_SIGN both set.
     * Only for local development (a frontend dev server without `$s._k`), never on client stands. The WordPress nonce
     * and the user capability of admin-ajax are checked anyway.
     *
     * @since 3.52.2
     *
     * @return bool
     */
    public static function skipSign(): bool
    {
        /** @disregard */
        return self::isDebug() && defined('MLMSOFT_DEBUG_SKIP_SIGN') && MLMSOFT_DEBUG_SKIP_SIGN;
    }

    public static function debugAccountId()
    {
        if (!self::isDebug()) {
            return false;
        }
        /** @disregard */
        return defined('MLMSOFT_DEBUG_ACCOUNT') ? MLMSOFT_DEBUG_ACCOUNT : 1;
    }

    public static function getCorsHost()
    {
        if (!self::isDebug()) {
            return false;
        }
        /** @disregard */
        $hosts = defined('MLMSOFT_DEBUG_CORS_HOSTS') ? MLMSOFT_DEBUG_CORS_HOSTS : [];
        $http_origin = $_SERVER['HTTP_ORIGIN'] ?? '';

        if (in_array($http_origin, $hosts)) {
            return $http_origin;
        }
        return '';
    }
}