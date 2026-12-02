<?php declare(strict_types=1);

namespace MLMSoft\core\migrations;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\MLMSoftPlugin;
use Throwable;

/**
 * File: MLMSoftUpgrader.php
 *
 * Database upgrade steps of the plugin, run once per site after an update.
 *
 * The site keeps the number of the last step it has run in the `mlmsoft_v3_db_version` option.
 * A step number is not the plugin version: the plugin header holds a version placeholder
 * until the release build, and a step has to run on a site that skips releases.
 *
 * Steps run on `init` of an admin, cron or WP-CLI request, never on a front-end one, and only
 * one request at a time (a short transient lock). Each step must be safe to run again: a step
 * that fails is logged and is not retried by itself, so the site does not repeat a failing
 * `ALTER TABLE` on every admin page.
 *
 * Steps:
 *  1. (3.51.0, MLM-4610) the `mlm_meta_key_value` index on `wp_usermeta`, see UsermetaAccountIndex;
 *     removal of the API cache rows left in `wp_usermeta`, see ApiCacheUsermetaCleanup.
 *
 * @since 3.51.0 MLM-4610
 */
class MLMSoftUpgrader
{
    /**
     * Option with the number of the last step run on this site.
     */
    public const DB_VERSION_OPTION = MLMSoftPlugin::PLUGIN_PREFIX . 'db_version';

    /**
     * Number of the last step in this version of the plugin.
     */
    public const DB_VERSION = 1;

    /**
     * Transient that keeps a second request from running the steps at the same time.
     */
    private const LOCK_TRANSIENT = MLMSoftPlugin::PLUGIN_PREFIX . 'db_upgrade_lock';

    /**
     * @return void
     */
    public static function init(): void
    {
        ApiCacheUsermetaCleanup::init();

        if ( is_admin() || ( function_exists('wp_doing_cron') && wp_doing_cron() ) || defined('WP_CLI') ) {
            add_action('init', [self::class, 'maybeUpgrade'], 20);
        }
    }

    /**
     * @return int
     */
    public static function getDbVersion(): int
    {
        return (int) get_option(self::DB_VERSION_OPTION, 0);
    }

    /**
     * Run the steps this site has not run yet.
     *
     * @return void
     */
    public static function maybeUpgrade(): void
    {
        $current = self::getDbVersion();
        if ( $current >= self::DB_VERSION ) {
            return;
        }

        if ( get_transient(self::LOCK_TRANSIENT) ) {
            return;
        }
        set_transient(self::LOCK_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);

        try {
            for ( $step = $current + 1; $step <= self::DB_VERSION; $step++ ) {
                self::runStep($step);
                update_option(self::DB_VERSION_OPTION, $step, true);
            }
        } finally {
            delete_transient(self::LOCK_TRANSIENT);
        }
    }

    /**
     * @param int $step
     *
     * @return void
     */
    private static function runStep(int $step): void
    {
        try {
            switch ( $step ) {
                case 1:
                    if ( ! UsermetaAccountIndex::ensure() ) {
                        error_log('[MLMSoft] db upgrade 1: could not add the index ' . UsermetaAccountIndex::INDEX_NAME . ' to usermeta: ' . UsermetaAccountIndex::getLastError());
                    }
                    ApiCacheUsermetaCleanup::schedule();
                    break;
            }
        } catch (Throwable $e) {
            error_log('[MLMSoft] db upgrade ' . $step . ' failed: ' . $e->getMessage());
        }
    }
}

# --- EOF
