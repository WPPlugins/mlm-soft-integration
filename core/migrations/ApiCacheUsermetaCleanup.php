<?php declare(strict_types=1);

namespace MLMSoft\core\migrations;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\user\MLMSoftLocalUser;

/**
 * File: ApiCacheUsermetaCleanup.php
 *
 * Removes the `mlmsoft_v3_api_cache_*` rows from `wp_usermeta`.
 *
 * Until 3.51.0 the API cache saved each answer to the usermeta of the current user and never
 * removed it. WordPress loads all the usermeta of a user on every request, so on newave.kz
 * 101 thousand rows (1.9 GB) made Redis serve ~75 MB/s. 3.51.0 keeps the cache in transients,
 * this class removes what is left.
 *
 * The rows go in batches from Action Scheduler (WP-Cron without it), a few batches per run, so
 * one run stays inside a cron request. After a batch the object cache of the users it touched is
 * dropped: with Redis their old usermeta would be served until it is evicted.
 *
 * @since 3.51.0 MLM-4610
 */
class ApiCacheUsermetaCleanup
{
    public const BATCH_ACTION = MLMSoftPlugin::PLUGIN_PREFIX . 'api_cache_usermeta_cleanup';

    /**
     * Action Scheduler group. For the prefix @see HposOrderMetaMigrator::SCHEDULER_GROUP
     */
    public const SCHEDULER_GROUP = 'msi-api-cache-cleanup';

    /**
     * Rows per DELETE. A row is ~20 KB on average on newave.kz.
     */
    public const BATCH_SIZE = 500;

    /**
     * Seconds one run may spend before it hands over to the next one.
     */
    public const RUN_TIME_LIMIT = 20;

    /**
     * @return void
     */
    public static function init(): void
    {
        add_action(self::BATCH_ACTION, [self::class, 'run'], 10, 1);
    }

    /**
     * Start the cleanup unless a run of it is already pending or running.
     *
     * @return void
     */
    public static function schedule(): void
    {
        if ( function_exists('as_schedule_single_action') ) {
            if ( function_exists('as_has_scheduled_action')
                && as_has_scheduled_action(self::BATCH_ACTION, null, self::SCHEDULER_GROUP) ) {
                return;
            }
        } elseif ( wp_next_scheduled(self::BATCH_ACTION, [1]) ) {
            return;
        }

        self::scheduleRun(1);
    }

    /**
     * @param int $run Number of the run, it makes each scheduled action unique.
     *
     * @return void
     */
    private static function scheduleRun(int $run): void
    {
        if ( function_exists('as_schedule_single_action') ) {
            as_schedule_single_action(time(), self::BATCH_ACTION, [$run], self::SCHEDULER_GROUP);
            return;
        }

        wp_schedule_single_event(time(), self::BATCH_ACTION, [$run]);
    }

    /**
     * Remove batches until the time limit, then schedule the next run if rows remain.
     *
     * @param int $run
     *
     * @return void
     */
    public static function run($run = 1): void
    {
        $deadline = microtime(true) + self::RUN_TIME_LIMIT;

        do {
            $deleted = self::deleteBatch();
        } while ( $deleted === self::BATCH_SIZE && microtime(true) < $deadline );

        /**
         * Scheduled without the check of schedule(): the current run is still "in progress" for
         * Action Scheduler.
         */
        if ( $deleted === self::BATCH_SIZE ) {
            self::scheduleRun((int) $run + 1);
        }
    }

    /**
     * @return int Rows removed.
     */
    public static function deleteBatch(): int
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT umeta_id, user_id FROM {$wpdb->usermeta} WHERE meta_key LIKE %s LIMIT %d",
                $wpdb->esc_like(MLMSoftLocalUser::API_CACHE_META_KEY) . '%',
                self::BATCH_SIZE
            )
        );

        if ( empty($rows) ) {
            return 0;
        }

        $ids = array_map('intval', wp_list_pluck($rows, 'umeta_id'));
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE umeta_id IN (" . implode(',', $ids) . ')');

        foreach ( array_unique(array_map('intval', wp_list_pluck($rows, 'user_id'))) as $userId ) {
            wp_cache_delete($userId, 'user_meta');
        }

        return count($rows);
    }

    /**
     * @return int Rows left.
     */
    public static function pendingCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like(MLMSoftLocalUser::API_CACHE_META_KEY) . '%'
            )
        );
    }
}

# --- EOF
