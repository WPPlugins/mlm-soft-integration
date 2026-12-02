<?php declare(strict_types=1);

namespace MLMSoft\core\migrations;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * File: UsermetaAccountIndex.php
 *
 * The `(meta_key, meta_value)` index on `wp_usermeta` for the user lookup by NRM account ID.
 *
 * `MLMSoftLocalUser::loadByAccountId()` runs `get_users()` by `mlmsoft_v3_account_id` and its
 * value. WordPress indexes `meta_key` only, so the query reads every row with that key: on
 * newave.kz ~44 thousand rows, 126 ms, about 1 s under load. With this index it takes 0.5 ms.
 *
 * The index name and columns are the same as the one added by hand on newave.kz on 05.10.2026,
 * so there it is found and left as is. `meta_value` is LONGTEXT, so both columns are prefixes:
 * 191 characters of the key (the utf8mb4 limit of the old COMPACT row format) and 32 of the value.
 *
 * @since 3.51.0 MLM-4610
 */
class UsermetaAccountIndex
{
    public const INDEX_NAME = 'mlm_meta_key_value';

    /**
     * @var string
     */
    private static $lastError = '';

    /**
     * @return bool
     */
    public static function exists(): bool
    {
        global $wpdb;

        $found = $wpdb->get_var(
            $wpdb->prepare("SHOW INDEX FROM {$wpdb->usermeta} WHERE Key_name = %s", self::INDEX_NAME)
        );

        return ! empty($found);
    }

    /**
     * Add the index unless it is there. Tries an online change first (`ALGORITHM=INPLACE,
     * LOCK=NONE`: the table stays writable), then a plain `ALTER TABLE` for a server that does
     * not support it.
     *
     * @return bool Whether the index is there now.
     */
    public static function ensure(): bool
    {
        global $wpdb;

        if ( self::exists() ) {
            return true;
        }

        $sql = "ALTER TABLE {$wpdb->usermeta} ADD INDEX " . self::INDEX_NAME . ' (meta_key(191), meta_value(32))';

        $suppress = $wpdb->suppress_errors(true);
        $result = $wpdb->query($sql . ', ALGORITHM=INPLACE, LOCK=NONE');
        if ( false === $result ) {
            $result = $wpdb->query($sql);
        }
        self::$lastError = (string) $wpdb->last_error;
        $wpdb->suppress_errors($suppress);

        /**
         * A concurrent request could have added it in between: "Duplicate key name" is fine.
         */
        return false !== $result || self::exists();
    }

    /**
     * @return string
     */
    public static function getLastError(): string
    {
        return self::$lastError;
    }
}

# --- EOF
