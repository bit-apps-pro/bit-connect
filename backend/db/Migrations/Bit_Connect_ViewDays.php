<?php

use BitApps\BitConnect\Config;
use BitApps\BitConnect\Deps\BitApps\WPDatabase\Connection;
use BitApps\BitConnect\Deps\BitApps\WPKit\Migration\Migration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Migration for the view_days table: one row per topic per day.
 *
 * The total in post meta (TopicViewService::META_VIEW_COUNT) has no dates, so
 * it cannot say how many views came in the last 30 days. This table holds the
 * same views split by the site's date, for the profile's dated periods.
 *
 * Views from before this table existed are in the total only. A dated period
 * shows the views counted since the update.
 *
 * The primary key is (post_id, day), so TopicViewService adds a view with one
 * INSERT … ON DUPLICATE KEY UPDATE and never needs a lock for the first view
 * of a day. Written by hand, not with the schema builder: the builder adds an
 * `id` column and has no composite primary key.
 */
final class Bit_Connect_ViewDays extends Migration
{
    public function up(): void
    {
        $table = Connection::wpPrefix() . Config::VAR_PREFIX . 'view_days';
        $collate = Connection::get_charset_collate();

        $result = Connection::query(
            "CREATE TABLE IF NOT EXISTS `{$table}` (
                `post_id` BIGINT UNSIGNED NOT NULL,
                `day` DATE NOT NULL,
                `views` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`post_id`, `day`),
                KEY `day` (`day`)
            ) {$collate}"
        );

        if ($result === false) {
            throw new RuntimeException(esc_html('View days migration failed: ' . Connection::prop('last_error')));
        }
    }

    public function down(): void
    {
        $table = Connection::wpPrefix() . Config::VAR_PREFIX . 'view_days';

        Connection::query("DROP TABLE IF EXISTS `{$table}`");
    }
}
