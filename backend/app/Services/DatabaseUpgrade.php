<?php

namespace BitApps\BitConnect\Services;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Config;
use BitApps\BitConnect\Deps\BitApps\WPDatabase\Connection;
use BitApps\BitConnect\Deps\BitApps\WPKit\Migration\MigrationHelper;
use BitApps\BitConnect\Providers\InstallerProvider;
use Throwable;

/**
 * Brings the database up to Config::DB_VERSION after the plugin files change.
 *
 * Runs on the first request after an update, whoever makes it. An update in
 * place does not fire the activation hook, and with automatic updates an
 * administrator may not open the site for days. Until the upgrade runs, the new
 * code works on the old tables and loses what it cannot store.
 *
 * A visitor can make that request, so it must not break the page: a failure is
 * caught, and tried again after RETRY_AFTER seconds.
 */
final class DatabaseUpgrade
{
    /** Transient that holds back the next try after a failure. */
    public const RETRY_TRANSIENT = Config::VAR_PREFIX . 'db_upgrade_wait';

    /** Seconds between two tries. */
    private const RETRY_AFTER = 300;

    /**
     * @param null|callable(): void $migrate runs the migrations; a test passes its own
     *
     * @return bool whether the migrations ran to the end in this request
     */
    public static function run(?callable $migrate = null): bool
    {
        $current = (string) Config::getOption('db_version', '0');

        if (!version_compare($current, Config::DB_VERSION, '<') || get_transient(self::RETRY_TRANSIENT)) {
            return false;
        }

        $prefix = Connection::prop('prefix');
        $lock = 'bc_' . md5($prefix . 'db_upgrade');

        // No wait: while one request upgrades, the others continue as they are.
        // Only '0' means that another request holds the lock. A server without
        // named locks answers null, and must still get its tables. Two runs one
        // after the other are safe, because every migration can run again.
        if ((string) Connection::get_var(Connection::prepare('SELECT GET_LOCK(%s, %d)', $lock, 0)) === '0') {
            return false;
        }

        try {
            if ($migrate === null) {
                MigrationHelper::migrate(InstallerProvider::migration());
            } else {
                $migrate();
            }

            return true;
        } catch (Throwable $error) {
            // The last migration stores the new version, so the old one is
            // still there and the list runs again after the wait. WordPress has
            // already logged the database error.
            set_transient(self::RETRY_TRANSIENT, 1, self::RETRY_AFTER);

            return false;
        } finally {
            Connection::query(Connection::prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
