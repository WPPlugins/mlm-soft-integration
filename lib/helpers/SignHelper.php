<?php
/**
 * File: SignHelper.php
 */
namespace MLMSoft\lib\helpers;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftDebug;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;

class SignHelper
{
    public const SIGN_DATA_KEY = MLMSoftPlugin::PLUGIN_PREFIX . 'sign_data';
    public const SIGN_KEY_EXPIRATION = 300;

    /**
     * Action of the WordPress nonce of all MSI admin-ajax endpoints: `$s._n` on the page, `_ajax_nonce` in the request,
     * checked by AjaxApiTrait::apiEndpoint().
     *
     * @since 3.52.2
     */
    public const NONCE_ACTION = MLMSoftPlugin::PLUGIN_PREFIX . 'ajax';

    /**
     * Params `$s` of the frontend scripts: the sign key `_k` and the WordPress nonce `_n`.
     *
     * @since 3.52.2
     *
     * @param bool $withKey False: the empty sign key (e.g. for a guest on the block checkout).
     *
     * @return array{_k: string, _n: string}
     */
    public static function getFrontendParams(bool $withKey = true): array
    {
        return [
            '_k' => $withKey ? self::createSignKey() : '',
            '_n' => wp_create_nonce(self::NONCE_ACTION),
        ];
    }

    /**
     * Sign key of the current user; for a guest it is kept in the PHP session.
     *
     * @since 3.52.1 Guest: no session_start() once the headers are sent (e.g. from the `wp_print_scripts` hook,
     *               PHP Warning "Session cannot be started after headers have already been sent") or when sessions
     *               are disabled — an empty key is returned then: a key that is not stored in the session could
     *               not be validated anyway. A session already started by someone else is used and left open.
     *
     * @return string Empty string when a guest key cannot be stored.
     */
    public static function createSignKey()
    {
        $user = MLMSoftLocalUser::loadFromCurrent();
        if (!$user->ID) {
            $status = session_status();
            if ($status === PHP_SESSION_DISABLED) {
                return '';
            }
            $startedHere = false;
            if ($status !== PHP_SESSION_ACTIVE) {
                if (headers_sent() || ! session_start()) {
                    return '';
                }
                $startedHere = true;
            }
            $existsValue = $_SESSION[self::SIGN_DATA_KEY] ?? null;
            if (!isset($existsValue, $existsValue['expiration']) || $existsValue['expiration'] > time()) {
                $salt = bin2hex(random_bytes(64));
                $key = self::getSignKey($salt);
                $_SESSION[self::SIGN_DATA_KEY] = [
                    'key' => $key,
                    'salt' => $salt,
                    'expiration' => time() + self::SIGN_KEY_EXPIRATION
                ];
            } else {
                $key = $existsValue['key'];
            }
            if ($startedHere) {
                session_write_close();
            }
        } else {
            $key = $user->getUserKey();
            $key = hash('sha256', $key);
        }

        return $key;
    }

    /**
     * @param mixed $body
     * 
     * @since 3.35.0 Fixed query using http_build_query($_GET) with PHP's environment-dependent defaults. That can differ from browser encoding and even from server to server via `arg_separator.output`.
     * @since 3.52.2 The signature is skipped only with MLMSOFT_DEBUG_SKIP_SIGN (MLMSoftDebug::skipSign()),
     *               not with MLMSOFT_DEBUG alone.
     */
    // [INTERNAL] The implementation was prepared with the help of an AI assistant; checked and adapted manually.
    public static function validate($body)
    {
        if (MLMSoftDebug::skipSign()) {
            return null;
        }

        $user = MLMSoftLocalUser::loadFromCurrent();
        if (!$user->ID) {
            session_start();
            $sessionKey = $_SESSION[self::SIGN_DATA_KEY] ?? null;
            session_write_close();
            if (!isset($sessionKey, $sessionKey['salt'])) {
                return MLMSoftPlugin::translate('Session not found');
            }
            $salt = $sessionKey['salt'];
            $key = self::getSignKey($salt);
        } else {
            $key = $user->getUserKey(false);
            $key = hash('sha256', $key);
        }

        if (!isset($_GET['timestamp'])) {
            return MLMSoftPlugin::translate('Request validation error (time)');
        }
        if (!isset($_GET['digest'])) {
            return MLMSoftPlugin::translate('Request validation error (digest)');
        }

        $timestamp = (string) $_GET['timestamp'];
        $digest    = (string) $_GET['digest'];
        $queryArgs = $_GET;
        unset($queryArgs['timestamp'], $queryArgs['digest']);

        if (empty($body)) {
            $body = '{}';
        } else {
            $body = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        /*
         * The frontend signs the request query before timestamp/digest are appended.
         * Older code rebuilt that query using http_build_query($_GET) with PHP's
         * environment-dependent defaults. That can differ from browser encoding
         * (and even from server to server via arg_separator.output), causing a valid
         * request to fail with "internal digest".
         *
         * Validate against several deterministic/canonical representations, with the
         * exact raw query sent by the browser first. This keeps the HMAC protection
         * intact: no unsigned request is accepted, only equivalent serializations of
         * the same signed parameters are considered.
         */
        $queries = [];

        $rawQuery = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';
        if ($rawQuery !== '') {
            $rawParts = explode('&', $rawQuery);
            $signedParts = [];
            foreach ($rawParts as $part) {
                $pair = explode('=', $part, 2);
                $name = rawurldecode($pair[0]);
                if ($name === 'timestamp' || $name === 'digest') {
                    continue;
                }
                $signedParts[] = $part;
            }
            if ($signedParts) {
                $queries[] = implode('&', $signedParts);
            }
        }

        /**
         * Browser encodeURIComponent is closest to RFC3986.
         */
        $queries[] = http_build_query($queryArgs, '', '&', PHP_QUERY_RFC3986);
        /**
         * Keep compatibility with requests created against the plugin's old PHP logic.
         */
        $queries[] = http_build_query($queryArgs, '', '&', PHP_QUERY_RFC1738);
        $queries = array_values(array_unique($queries));

        foreach ($queries as $query) {
            $digestMessage = $body . '|' . $timestamp . '|' . $query;
            $internalDigest = hash_hmac('sha256', $digestMessage, $key);
            if (hash_equals($internalDigest, $digest)) {
                return null;
            }
        }

        return MLMSoftPlugin::translate('Request validation error (internal digest)');
    }

    /**
     * @param string $salt
     */
    private static function getSignKey($salt)
    {
        $user = wp_get_current_user();
        if (!empty($user)) {
            $userData = [
                'userId' => $user->ID,
                'salt' => $salt
            ];
        } else {
            $userData = [
                'userId' => 0,
                'salt' => $salt
            ];
        }
        $key = hash('sha256', json_encode($userData));

        return $key;
    }
}

# --- EOF
