<?php declare(strict_types=1); 

namespace MLMSoft\core\migrations;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\integrations\woocommerce\models\order\MLMSoftWCOrder;

/**
 * File: HposOrderMetaMigrator.php
 *
 * Moves this plugin's order meta from `wp_postmeta` into `wp_wc_orders_meta`.
 *
 * Until 3.37.0 the plugin wrote its order meta with `update_post_meta()`. On a site running
 * HPOS as the authoritative store that meta lands next to a `shop_order_placehold` row, where
 * WooCommerce neither shows nor reads it. 3.37.0 fixes the writes; this class moves what the
 * old writes left behind.
 *
 * It ships inside a plugin that is installed for tenants nobody watches after an update, so it
 * is built to be boring everywhere else:
 *
 * - *Self-gating.* Without the HPOS tables, or with nothing to move, it issues no write at all.
 *   The automatic run additionally requires HPOS to be the authoritative store — a tenant still
 *   in compatibility mode is already consistent, because there WooCommerce backfills the HPOS
 *   tables itself on `woocommerce_update_order`.
 * - *Idempotent.* `wp_wc_orders_meta` has no unique key on `(order_id, meta_key)` — only an
 *   autoincrement `id` and two ordinary indexes — so `ON DUPLICATE KEY UPDATE` would never fire
 *   and a second run would duplicate every row. Rows are selected with an anti-join instead.
 * - *Additive.* Nothing is deleted from `wp_postmeta`; that copy stays as the way back.
 * - *Batched and resumable.* Progress is an order-id watermark in an option, so an interrupted
 *   run continues instead of restarting.
 * - *Prefix- and collation-safe.* `$wpdb->prefix` throughout, and the key comparison casts both
 *   sides: `wp_postmeta` is commonly `utf8mb4_unicode_520_ci` while the HPOS tables are
 *   `utf8mb4_unicode_ci`, and comparing them raw raises "Illegal mix of collations".
 *
 * Multisite needs no special handling: the plugin boots per site, so each site keeps its own
 * state option and schedules its own run.
 *
 * @since 3.37.0 @see MLM-4178
 */
class HposOrderMetaMigrator
{
    /**
     * Action Scheduler hook for one batch.
     */
    public const BATCH_ACTION = MLMSoftPlugin::PLUGIN_PREFIX . 'hpos_meta_migrate_batch';

    /**
     * Action Scheduler group, so the batches are identifiable in the admin UI.
     * For Scheduler group prefix @see EWalletCouponModule::E_WALLET_COUPON_SCHEDULER_GROUP
     */
    public const SCHEDULER_GROUP = 'msi-hpos-migration';

    /**
     * Option holding the watermark and the outcome.
     */
    public const STATE_OPTION = MLMSoftPlugin::PLUGIN_PREFIX . 'hpos_meta_migration_state';

    /**
     * Orders per batch. Meant to stay well inside a cron request on a shared host.
     */
    public const BATCH_SIZE = 2000;

    /**
     * How long a runner waits for the lock before giving up. Zero: never queue, just skip.
     */
    private const LOCK_TIMEOUT = 0;

    /**
     * @var bool Guards against scheduling twice within one request.
     */
    private static $scheduleChecked = false;

    /**
     * Wire up the batch handler and, where it applies, the automatic first run.
     *
     * @return void
     */
    public static function init(): void
    {
        add_action(self::BATCH_ACTION, [self::class, 'runBatch'], 10, 1);

        /**
         * Front-end requests are left alone: the check is cheap but pointless there, and the
         * work itself belongs to cron.
         */
        if (is_admin() || (function_exists('wp_doing_cron') && wp_doing_cron()) || defined('WP_CLI')) {
            add_action('init', [self::class, 'maybeSchedule'], 20);
        }

        /**
         * The release package drops `bin/`, so the manual entry point has to live inside the
         * plugin itself. It is the only way to run the migration on a site still in
         * compatibility mode, where the automatic start deliberately holds off.
         *
         *   wp mlmsoft hpos-migrate           # status, writes nothing
         *   wp mlmsoft hpos-migrate --apply   # run it to the end
         */
        /** @disregard */
        if (defined('WP_CLI') && WP_CLI && class_exists('\\WP_CLI')) {
            \WP_CLI::add_command('mlmsoft hpos-migrate', [self::class, 'cliCommand']);
        }
    }

    /**
     * WP-CLI entry point. Safe to re-run.
     *
     * @param array $args
     * @param array $assocArgs
     *
     * @return void
     */
    public static function cliCommand($args, $assocArgs): void
    {
        $status = self::status();

        \WP_CLI::log('HPOS tables present : ' . ($status['tables_exist'] ? 'yes' : 'no'));
        \WP_CLI::log('HPOS authoritative  : ' . ($status['hpos_authoritative'] ? 'yes' : 'no'));
        \WP_CLI::log('state               : ' . $status['status']);
        \WP_CLI::log('rows moved so far   : ' . $status['moved']);
        \WP_CLI::log('rows still pending  : ' . $status['pending']);

        if ( ! $status['tables_exist']) {
            \WP_CLI::success('Nothing to do: this site has no HPOS tables.');

            return;
        }

        if ($status['pending'] === 0) {
            /**
             * Nothing left to move, but duplicates can still be there — from a version that
             * predates the run lock, or from a runner that died holding it. `--apply` should
             * clean those up rather than report success and leave them.
             */
            if ( ! empty($assocArgs['apply'])) {
                $removed = self::dedupe();
                \WP_CLI::success(sprintf(
                    'Nothing to move; removed %d duplicate row(s).',
                    $removed
                ));

                return;
            }

            \WP_CLI::success('Nothing to do: every row this plugin owns is already in the HPOS table.');

            return;
        }

        if (empty($assocArgs['apply'])) {
            if ( ! $status['hpos_authoritative']) {
                \WP_CLI::log('Note: HPOS is not authoritative here, so WooCommerce keeps the HPOS');
                \WP_CLI::log('tables in sync itself and this migration is not required until the switch.');
            }
            \WP_CLI::success(sprintf('Dry run. Re-run with --apply to move the %d pending row(s).', $status['pending']));

            return;
        }

        $result = self::runToCompletion(static function ($line) {
            \WP_CLI::log('  ' . $line);
        });

        if ( ! empty($result['skipped'])) {
            \WP_CLI::warning('Another migration run holds the lock; nothing done. Try again once it finishes.');

            return;
        }

        $after = self::status();

        \WP_CLI::success(sprintf(
            'Moved %d row(s) in %d batch(es), removed %d duplicate(s). Rows still pending: %d',
            $result['moved'],
            $result['batches'],
            $result['removed'] ?? 0,
            $after['pending']
        ));
    }

    /**
     * The order meta keys this plugin owns.
     *
     * `paid_in_bonuses` and `bonus_wallet_id` are declared by the order model but never written
     * through the legacy API; they are listed so a tenant that does have them is covered, and
     * they cost nothing when they do not exist.
     *
     * @return string[]
     */
    public static function metaKeys(): array
    {
        return [
            MLMSoftWCOrder::VOLUMES_SENT_FLAG_META_KEY,
            MLMSoftWCOrder::REFERRAL_ACCOUNT_ID_META_KEY,
            MLMSoftWCOrder::PAID_IN_BONUSES_META_KEY,
            MLMSoftWCOrder::BONUS_WALLET_ID,
        ];
    }

    /**
     * Do both HPOS tables exist on this site?
     *
     * @return bool
     */
    public static function tablesExist(): bool
    {
        global $wpdb;

        foreach (['wc_orders', 'wc_orders_meta'] as $suffix) {
            $table = $wpdb->prefix . $suffix;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($found !== $table) {
                return false;
            }
        }

        return true;
    }

    /**
     * Is HPOS the authoritative store on this site?
     *
     * Read from the option rather than through `OrderUtil` so the class stays usable from a
     * maintenance script that has not booted the whole of WooCommerce.
     *
     * @return bool
     */
    public static function isHposAuthoritative(): bool
    {
        return get_option('woocommerce_custom_orders_table_enabled') === 'yes';
    }

    /**
     * Should the migration run by itself on this site?
     *
     * @return bool
     */
    public static function isApplicable(): bool
    {
        return self::isHposAuthoritative() && self::tablesExist();
    }

    /**
     * @return array{status:string, next_id:int, moved:int, started:string, finished:string}
     */
    public static function getState(): array
    {
        $defaults = [
            'status'   => 'idle',
            'next_id'  => 0,
            'moved'    => 0,
            'started'  => '',
            'finished' => '',
        ];

        $state = get_option(self::STATE_OPTION, []);

        return is_array($state) ? array_merge($defaults, $state) : $defaults;
    }

    /**
     * @param array $patch
     *
     * @return array the stored state
     */
    public static function putState(array $patch): array
    {
        $state = array_merge(self::getState(), $patch);
        update_option(self::STATE_OPTION, $state, false);

        return $state;
    }

    /**
     * Schedule the first batch when the site needs one and none is pending.
     *
     * @return bool true when a batch was scheduled by this call
     */
    public static function maybeSchedule(): bool
    {
        if (self::$scheduleChecked) {
            return false;
        }
        self::$scheduleChecked = true;

        $state = self::getState();
        if (in_array($state['status'], ['done', 'running'], true)) {
            return false;
        }

        if ( ! self::isApplicable()) {
            return false;
        }

        if ( ! function_exists('as_schedule_single_action') || ! function_exists('as_has_scheduled_action')) {
            return false;
        }

        if (self::pendingCount() === 0) {
            self::putState([
                'status'   => 'done',
                'finished' => current_time('mysql'),
            ]);

            return false;
        }

        return self::scheduleBatch((int) $state['next_id'], true);
    }

    /**
     * @param int  $fromId
     * @param bool $markRunning
     *
     * @return bool
     */
    private static function scheduleBatch(int $fromId, bool $markRunning = false): bool
    {
        if ( ! function_exists('as_schedule_single_action')) {
            return false;
        }

        if (function_exists('as_has_scheduled_action')
            && as_has_scheduled_action(self::BATCH_ACTION, [$fromId], self::SCHEDULER_GROUP)) {
            return false;
        }

        if ($markRunning) {
            $patch = ['status' => 'running'];
            if (self::getState()['started'] === '') {
                $patch['started'] = current_time('mysql');
            }
            self::putState($patch);
        }

        as_schedule_single_action(time(), self::BATCH_ACTION, [$fromId], self::SCHEDULER_GROUP);

        return true;
    }

    /**
     * Action Scheduler callback: migrate one id range and queue the next.
     *
     * @param int $fromId
     *
     * @return void
     */
    public static function runBatch($fromId = 0): void
    {
        if ( ! self::tablesExist()) {
            return;
        }

        /**
         * Another runner holds the lock: leave the work to it rather than racing it. The
         * watermark is shared, so skipping this batch loses nothing.
         */
        if ( ! self::acquireLock()) {
            return;
        }

        try {
            $result = self::migrateBatch((int) $fromId);
        } finally {
            self::releaseLock();
        }

        if ($result['finished']) {
            self::putState([
                'status'   => 'done',
                'next_id'  => $result['next_id'],
                'finished' => current_time('mysql'),
            ]);

            return;
        }

        self::putState(['status' => 'running', 'next_id' => $result['next_id']]);
        self::scheduleBatch($result['next_id']);
    }

    /**
     * Migrate one id range.
     *
     * @param int $fromId
     *
     * @return array{moved:int, next_id:int, finished:bool}
     */
    public static function migrateBatch(int $fromId): array
    {
        global $wpdb;

        $maxId = (int) $wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}wc_orders");
        if ($maxId <= 0) {
            return ['moved' => 0, 'next_id' => $fromId, 'finished' => true];
        }

        $toId  = $fromId + self::BATCH_SIZE - 1;
        $moved = self::migrateRange($fromId, $toId);

        if ($moved > 0) {
            self::putState(['moved' => self::getState()['moved'] + $moved]);
        }

        $nextId = $toId + 1;

        return [
            'moved'    => $moved,
            'next_id'  => $nextId,
            'finished' => $nextId > $maxId,
        ];
    }

    /**
     * Copy the rows of one order-id range that the HPOS table is missing.
     *
     * @param int $fromId
     * @param int $toId
     *
     * @return int rows inserted
     */
    public static function migrateRange(int $fromId, int $toId): int
    {
        global $wpdb;

        $keys = self::metaKeys();
        if (empty($keys)) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));

        /**
         * The LEFT JOIN is what keeps this idempotent: `wp_wc_orders_meta` carries no unique key
         * on `(order_id, meta_key)`, so an upsert is not available and a plain INSERT would
         * duplicate on every re-run. The CONVERT/COLLATE pair is not cosmetic either — the two
         * tables routinely disagree on collation and the comparison errors out without it.
         */
        $sql = "
            INSERT INTO {$wpdb->prefix}wc_orders_meta (order_id, meta_key, meta_value)
            SELECT pm.post_id, pm.meta_key, pm.meta_value
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = pm.post_id
            LEFT JOIN {$wpdb->prefix}wc_orders_meta om
                   ON om.order_id = pm.post_id
                  AND CONVERT(om.meta_key USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    = CONVERT(pm.meta_key USING utf8mb4) COLLATE utf8mb4_unicode_ci
            WHERE pm.meta_key IN ({$placeholders})
              AND om.order_id IS NULL
              AND pm.post_id BETWEEN %d AND %d
        ";

        $params = array_merge($keys, [$fromId, $toId]);
        $result = $wpdb->query($wpdb->prepare($sql, $params));

        return $result === false ? 0 : (int) $result;
    }

    /**
     * How many rows are still only in `wp_postmeta`?
     *
     * @return int
     */
    public static function pendingCount(): int
    {
        global $wpdb;

        if ( ! self::tablesExist()) {
            return 0;
        }

        $keys         = self::metaKeys();
        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));

        $sql = "
            SELECT COUNT(*)
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = pm.post_id
            LEFT JOIN {$wpdb->prefix}wc_orders_meta om
                   ON om.order_id = pm.post_id
                  AND CONVERT(om.meta_key USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    = CONVERT(pm.meta_key USING utf8mb4) COLLATE utf8mb4_unicode_ci
            WHERE pm.meta_key IN ({$placeholders})
              AND om.order_id IS NULL
        ";

        return (int) $wpdb->get_var($wpdb->prepare($sql, $keys));
    }

    /**
     * Run every remaining batch in this process. For the maintenance script, not for a request.
     *
     * @param callable|null $progress receives a status line per batch
     *
     * @return array{moved:int, batches:int}
     */
    public static function runToCompletion(?callable $progress = null): array
    {
        if ( ! self::acquireLock()) {
            return ['moved' => 0, 'batches' => 0, 'removed' => 0, 'skipped' => true];
        }

        $fromId  = (int) self::getState()['next_id'];
        $moved   = 0;
        $batches = 0;

        self::putState(['status' => 'running', 'started' => current_time('mysql')]);

        do {
            $result   = self::migrateBatch($fromId);
            $moved   += $result['moved'];
            $batches += 1;
            $fromId   = $result['next_id'];

            self::putState(['next_id' => $fromId]);

            if ($progress !== null) {
                $progress(sprintf(
                    'orders up to %d — moved %d row(s) in this batch, %d total',
                    $fromId - 1,
                    $result['moved'],
                    $moved
                ));
            }
        } while ( ! $result['finished']);

        $removed = self::dedupe();

        self::putState(['status' => 'done', 'finished' => current_time('mysql')]);
        self::releaseLock();

        return ['moved' => $moved, 'batches' => $batches, 'removed' => $removed, 'skipped' => false];
    }

    /**
     * Name of the server-wide advisory lock for this site.
     *
     * `GET_LOCK()` names are global to the MySQL server and several of these sites share one,
     * so the database name and table prefix are part of it.
     *
     * @return string
     */
    private static function lockName(): string
    {
        global $wpdb;

        return 'mlmsoft_v3_hpos_migration_' . $wpdb->dbname . '_' . $wpdb->prefix;
    }

    /**
     * Take the exclusive run lock, if it is free.
     *
     * The automatic Action Scheduler run and a manual one can otherwise overlap, and then the
     * anti-join is no defence: both runners read the same range, both find the row missing and
     * both insert it. Observed exactly once while migrating 42 871 rows on dev.top-lak.shop —
     * precisely the kind of defect a small test never reaches.
     *
     * @return bool
     */
    private static function acquireLock(): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::lockName(), self::LOCK_TIMEOUT)
        ) === 1;
    }

    /**
     * @return void
     */
    private static function releaseLock(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lockName()));
    }

    /**
     * Drop duplicate rows of this plugin's own keys, keeping the earliest of each.
     *
     * Belt and braces behind the lock: a runner killed before it released the lock, or a row
     * duplicated by a version that predates the lock, still gets cleaned up. Scoped to the keys
     * this plugin owns — other plugins duplicate their own order meta, and that is not ours to
     * delete.
     *
     * @return int rows removed
     */
    public static function dedupe(): int
    {
        global $wpdb;

        if ( ! self::tablesExist()) {
            return 0;
        }

        $keys         = self::metaKeys();
        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));

        $sql = "
            DELETE m FROM {$wpdb->prefix}wc_orders_meta m
            INNER JOIN (
                SELECT MIN(id) AS keep_id, order_id, meta_key
                FROM {$wpdb->prefix}wc_orders_meta
                WHERE meta_key IN ({$placeholders})
                GROUP BY order_id, meta_key
                HAVING COUNT(*) > 1
            ) d ON d.order_id = m.order_id
               AND d.meta_key = m.meta_key
               AND m.id > d.keep_id
        ";

        $removed = $wpdb->query($wpdb->prepare($sql, $keys));

        return $removed === false ? 0 : (int) $removed;
    }

    /**
     * Human-readable status for the maintenance script.
     *
     * @return array
     */
    public static function status(): array
    {
        $state = self::getState();

        return [
            'tables_exist'       => self::tablesExist(),
            'hpos_authoritative' => self::isHposAuthoritative(),
            'status'             => $state['status'],
            'next_id'            => (int) $state['next_id'],
            'moved'              => (int) $state['moved'],
            'pending'            => self::pendingCount(),
            'started'            => $state['started'],
            'finished'           => $state['finished'],
        ];
    }
}
