<?php
/**
 * Versioned schema installation and upgrade checks.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Install
{
    public const DB_OPTION = 'wcqpe_db_version';
    public const DELETE_OPTION = 'wcqpe_delete_data_on_uninstall';
    public const OPTION_RETENTION_DAYS = 'wcqpe_retention_days';
    public const OPTION_MAX_PERCENT = 'wcqpe_max_percent_decrease';
    public const SCHEDULED_HOOKS = [
        'wcqpe_process_operation',
        'wcqpe_recover',
        'wcqpe_cleanup',
    ];

    public static function activate(): void
    {
        self::createTables();
        self::seedDefaults();
        Plugin::addCaps();
        if (get_option(self::DELETE_OPTION, null) === null) {
            add_option(self::DELETE_OPTION, 'no', '', false);
        }
        update_option(self::DB_OPTION, WCQPE_DB_VERSION, false);
        self::ensureRecurringScheduled();
    }

    public static function deactivate(): void
    {
        self::clearScheduledHooks();
    }

    /**
     * Clears every scheduled event belonging to this product in both
     * Action Scheduler (by group) and WP-Cron (by hook).
     */
    public static function clearScheduledHooks(): void
    {
        $group = defined('WCQPE_AS_GROUP') ? WCQPE_AS_GROUP : 'wcqpe';
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], $group);
        }
        if (function_exists('_get_cron_array')) {
            $events = [];
            $crons = _get_cron_array();
            if (is_array($crons)) {
                foreach ($crons as $timestamp => $cron) {
                    if (!is_array($cron)) {
                        continue;
                    }
                    foreach (self::SCHEDULED_HOOKS as $hook) {
                        if (empty($cron[$hook]) || !is_array($cron[$hook])) {
                            continue;
                        }
                        foreach ($cron[$hook] as $event) {
                            $args = isset($event['args']) && is_array($event['args']) ? $event['args'] : [];
                            $events[] = [(int) $timestamp, $hook, $args];
                        }
                    }
                }
            }
            foreach ($events as [$timestamp, $hook, $args]) {
                wp_unschedule_event($timestamp, $hook, $args);
            }
        }
        foreach (self::SCHEDULED_HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }

    public static function ensureRecurringScheduled(): void
    {
        if (!Plugin::asAvailable()) {
            return;
        }
        if (!as_has_scheduled_action('wcqpe_recover', [], 'wcqpe')) {
            as_schedule_recurring_action(time() + 60, 300, 'wcqpe_recover', [], 'wcqpe');
        }
        if (!as_has_scheduled_action('wcqpe_cleanup', [], 'wcqpe')) {
            as_schedule_recurring_action(time() + 120, 86400, 'wcqpe_cleanup', [], 'wcqpe');
        }
    }

    public static function maybeUpgrade(): void
    {
        $installed = (string) get_option(self::DB_OPTION, '');
        if ($installed === WCQPE_DB_VERSION) {
            return;
        }
        if ($installed !== '' && version_compare($installed, WCQPE_DB_VERSION, '>')) {
            return;
        }
        self::createTables();
        self::seedDefaults();
        Plugin::addCaps();
        update_option(self::DB_OPTION, WCQPE_DB_VERSION, false);
    }

    public static function createTables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $operations = Plugin::table('operations');
        $operationItems = Plugin::table('operation_items');
        $history = Plugin::table('price_history');
        $events = Plugin::table('events');

        $sql = [];
        $sql[] = "CREATE TABLE {$operations} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(30) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            params_json longtext NULL,
            `cursor` bigint(20) unsigned NOT NULL DEFAULT 0,
            total bigint(20) unsigned NOT NULL DEFAULT 0,
            processed bigint(20) unsigned NOT NULL DEFAULT 0,
            failed bigint(20) unsigned NOT NULL DEFAULT 0,
            lease_owner varchar(64) NOT NULL DEFAULT '',
            lease_expires_at datetime NULL,
            scheduled_at datetime NULL,
            started_at datetime NULL,
            finished_at datetime NULL,
            error text NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY status_scheduled (status, scheduled_at),
            KEY type_status (type, status),
            KEY created_at (created_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$operationItems} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            operation_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            field varchar(30) NOT NULL DEFAULT 'regular_price',
            before_json longtext NULL,
            after_json longtext NULL,
            item_status varchar(20) NOT NULL DEFAULT 'pending',
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            error text NULL,
            restore_of_id bigint(20) unsigned NULL DEFAULT NULL,
            applied_at datetime NULL,
            restored_at datetime NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY operation_target (operation_id, product_id, variation_id, field),
            UNIQUE KEY legacy_id (legacy_id),
            KEY target (product_id, variation_id),
            KEY op_status (operation_id, item_status)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$history} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            operation_id bigint(20) unsigned NULL DEFAULT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            field varchar(30) NOT NULL DEFAULT 'regular_price',
            old_value varchar(64) NULL,
            new_value varchar(64) NULL,
            changed_at datetime NOT NULL,
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source varchar(20) NOT NULL DEFAULT 'bulk',
            restore_of_id bigint(20) unsigned NULL DEFAULT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY target_changed (product_id, variation_id, changed_at),
            KEY operation_id (operation_id),
            KEY source_changed (source, changed_at),
            KEY changed_at (changed_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            operation_id bigint(20) unsigned NULL DEFAULT NULL,
            severity varchar(20) NOT NULL DEFAULT 'info',
            event varchar(80) NOT NULL,
            message text NULL,
            context_json longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY operation_id (operation_id)
        ) {$charset};";

        foreach ($sql as $statement) {
            dbDelta($statement);
        }
    }

    public static function seedDefaults(): void
    {
        if (get_option(self::DELETE_OPTION, null) === null) {
            add_option(self::DELETE_OPTION, 'no', '', false);
        }
        if (get_option(self::OPTION_RETENTION_DAYS, null) === null) {
            add_option(self::OPTION_RETENTION_DAYS, '0', '', false);
        }
        if (get_option(self::OPTION_MAX_PERCENT, null) === null) {
            add_option(self::OPTION_MAX_PERCENT, '0', '', false);
        }
    }
}
