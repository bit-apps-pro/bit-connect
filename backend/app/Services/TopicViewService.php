<?php

namespace BitApps\BitConnect\Services;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Config;
use BitApps\BitConnect\Deps\BitApps\WPDatabase\Connection;
use BitApps\BitConnect\Enum\AdminSettings;
use BitApps\BitConnect\Enum\PostTypes;
use WP_Post;
use WP_Query;

/**
 * How many times a topic was read.
 *
 * A view is one reader opening a topic, counted once per reader per topic in
 * each day. A reload, a second tab or a return visit the same day adds nothing,
 * so the number is close to "how many people read this" without a row per
 * reader in the database.
 *
 * The total is one post meta value, read with the rest of the topic's meta at
 * no extra query. It is added to in SQL, not read and written back: two
 * readers at the same moment would otherwise both store the same number.
 *
 * The page cache never hears of a view. Counting runs from the browser after
 * the page is drawn (the cached HTML cannot count anyone), and purging a topic
 * on every read would empty the cache it exists to fill. A count shown on a
 * cached page is a little behind, which is all a view count needs to be.
 *
 * Who is the same reader:
 *
 * - a member, by user id, wherever they read from;
 * - a guest, by address (AuthRateLimiter::address(), the value a client cannot
 *   choose) together with the browser's random ID (record-view-api.ts). The ID
 *   tells apart guests behind one proxy, CDN or office network, which all have
 *   one address. A client can change its ID at will, so one address adds at
 *   most GUEST_ADDRESS_MAX views in a day, whatever IDs it sends.
 *
 * Addresses and IDs are hashed with the site's secret salt (wp_hash) and kept
 * for one day. Without the salt, a hash of an IPv4 address is easy to reverse.
 * All guests behind one address share one transient, and a site with no
 * object cache takes at most GUEST_ADDRESSES_MAX new addresses a day, so
 * guests cannot fill wp_options.
 *
 * Each reader's list is read and written under a database lock (GET_LOCK), and
 * so is the first view of a topic, which creates its meta row. Without the
 * lock, two requests at the same moment both see "not yet": the same view
 * counts twice, or the topic gets two rows and every later view adds to both.
 *
 * Each counted view is also added to the topic's row for today in the
 * view_days table (addToDay()), so the profile can count the views in a
 * period. The total stays in post meta: lists and sorting read it at no extra
 * query.
 *
 * Not counted: the topic's own author, a topic with a status other than
 * COUNTED_STATUSES (a hidden topic is read only by its author and the
 * moderators), a request that says it comes from a crawler, and a reader past
 * MAX_SEEN topics in one day — that is a script, not a reader.
 */
final class TopicViewService
{
    /** Post meta key for a topic's view total. */
    public const META_VIEW_COUNT = '_bit_connect_view_count';

    /** Who sees view counts: every reader. */
    public const SHOW_EVERYONE = 'everyone';

    /** Who sees view counts: the topic's author and the moderators only. */
    public const SHOW_STAFF = 'staff';

    /** Who sees view counts: nobody. Counting continues. */
    public const SHOW_NOBODY = 'nobody';

    /** Key in the admin_settings option. */
    public const SETTING_KEY = 'viewCounts';

    /** Table, after the site prefix, that holds the views of each day. */
    public const DAYS_TABLE = Config::VAR_PREFIX . 'view_days';

    /**
     * Days of rows that view_days keeps. The longest dated period on the
     * profile is twelve months from the first day of a month: 366 days at
     * most, so some days more.
     */
    public const DAYS_KEPT = 400;

    /** `sortBy` value for most views first. */
    public const ORDER_VIEWS = 'views';

    /** WP_Query var that asks viewOrderClauses() for view order. */
    public const VIEW_ORDER_VAR = 'bit_connect_view_order';

    /**
     * Statuses that collect views: a published topic, and a private one that
     * members can open (TopicService::isReadable decides who).
     */
    public const COUNTED_STATUSES = ['publish', 'private'];

    private const SEEN_PREFIX = 'bit_connect_seen_';

    private const GUEST_ADDRESS_PREFIX = 'bit_connect_guests_';

    /** The most topics one reader adds a view to in a day. */
    private const MAX_SEEN = 300;

    /**
     * The most guest views one address adds in a day, across all topics and
     * all browser IDs. High enough for a busy office or a site behind a CDN
     * that does not pass on the visitor's address; low enough that a script
     * which changes its ID on each request cannot make a count meaningless.
     */
    private const GUEST_ADDRESS_MAX = 500;

    /** Transient that counts the guest addresses admitted today. */
    private const GUEST_TALLY = 'bit_connect_guest_tally';

    /**
     * The most new guest addresses the site takes in a day, when it has no
     * object cache (see admitNewAddress()). A forum with more different guests
     * than this in one day should have an object cache.
     */
    private const GUEST_ADDRESSES_MAX = 5000;

    /** Seconds to wait for a lock before the view is dropped. */
    private const LOCK_WAIT = 2;

    /**
     * User agents that announce a crawler, a link preview or a headless
     * browser. Not a full list — a bot that does not say what it is gets
     * through — but it removes the crawlers that run scripts and fetch a page
     * often.
     *
     * "bot" counts only as the end of a product name followed by a version,
     * a dash or a separator ("Googlebot/2.1", "Slackbot-LinkExpanding",
     * "PetalBot;"), or as a word of its own. A bare substring also matched
     * phone models such as "CUBOT X30", whose owners are real readers.
     * "+http" is the contact link that crawlers put in their user agent; no
     * browser sends one.
     */
    private const BOT_PATTERN = '~[a-z]bot[/\-_;)]|\bbot\b|telegrambot|\+https?:|crawl|spider|slurp|\bpreview\b|headless|facebookexternalhit|lighthouse|pingdom|python-requests|curl/|wget~i';

    /**
     * @return array<int, string>
     */
    public static function visibilityValues(): array
    {
        return [self::SHOW_EVERYONE, self::SHOW_STAFF, self::SHOW_NOBODY];
    }

    /**
     * The topic's total views.
     */
    public static function count(int $postId): int
    {
        return max(0, (int) get_post_meta($postId, self::META_VIEW_COUNT, true));
    }

    /**
     * Adds one view from this reader, unless they already have one today.
     *
     * @param string $reader the browser's random ID; used for guests only
     *
     * @return bool whether the view was counted
     */
    public static function record(WP_Post $post, int $viewerId, string $userAgent = '', string $reader = ''): bool
    {
        if (!self::isCounted($post)) {
            return false;
        }

        if ($viewerId > 0 && $viewerId === (int) $post->post_author) {
            return false;
        }

        if ($userAgent === '' || preg_match(self::BOT_PATTERN, $userAgent)) {
            return false;
        }

        $postId = (int) $post->ID;

        if ($viewerId > 0) {
            $member = 'u' . $viewerId;
            $counted = self::withLock('seen:' . $member, static fn () => self::markSeen($member, $postId));
        } else {
            $address = AuthRateLimiter::address();

            if ($address === '') {
                return false;
            }

            $reader = preg_match('/^[a-f0-9]{32}$/', $reader) ? $reader : '';

            // One lock for the address covers every guest behind it, so the
            // address budget and each guest's list change together.
            $counted = self::withLock(
                'seen:a' . $address,
                static fn () => self::markGuestSeen($address, $reader, $postId)
            );
        }

        if (!$counted) {
            return false;
        }

        self::increment($postId);
        self::addToDay($postId);

        return true;
    }

    /**
     * Deletes the rows of view_days that no dated period reads. Runs from the
     * daily cron (CronProvider).
     */
    public static function pruneDays(): void
    {
        $cutoff = wp_date('Y-m-d', time() - self::DAYS_KEPT * DAY_IN_SECONDS);

        Connection::query(
            Connection::prepare(
                'DELETE FROM ' . self::daysTable() . ' WHERE day < %s',
                $cutoff
            )
        );
    }

    /** The view_days table with the site prefix. */
    public static function daysTable(): string
    {
        return Connection::prop('prefix') . self::DAYS_TABLE;
    }

    /**
     * Whether views on this topic are counted.
     */
    public static function isCounted(WP_Post $post): bool
    {
        return $post->post_type === PostTypes::BIT_CONNECT->value
            && \in_array($post->post_status, self::COUNTED_STATUSES, true);
    }

    /**
     * The setting: who sees view counts. Everyone unless an admin chose less.
     */
    public static function visibility(): string
    {
        $settings = Config::getOption(AdminSettings::OPTION_NAME->value, []);
        $value = \is_array($settings) ? ($settings[self::SETTING_KEY] ?? null) : null;

        return \in_array($value, self::visibilityValues(), true) ? $value : self::SHOW_EVERYONE;
    }

    /**
     * Whether the current reader sees this topic's view count.
     */
    public static function isVisibleFor(WP_Post $post): bool
    {
        return self::isVisibleForAuthor((int) $post->post_author);
    }

    /**
     * Whether the current reader sees view counts on this member's topics:
     * one topic's, or the total on their profile.
     */
    public static function isVisibleForAuthor(int $authorId): bool
    {
        switch (self::visibility()) {
            case self::SHOW_NOBODY:
                return false;

            case self::SHOW_STAFF:
                $userId = get_current_user_id();

                return $userId > 0 && ($userId === $authorId || PermissionService::canModerate());

            default:
                return true;
        }
    }

    /**
     * The count for the topic payload: a number, or null when this reader does
     * not see counts or the topic does not collect views (a hidden topic would
     * otherwise show 0 for ever). Null rather than an absent key, so the client
     * has one shape to read.
     */
    public static function forPayload(WP_Post $post): ?int
    {
        return self::isCounted($post) && self::isVisibleFor($post) ? self::count((int) $post->ID) : null;
    }

    /**
     * Whether a list may be put in view order.
     *
     * Only when everyone sees the counts. With the counts hidden, the order
     * would still tell a reader which topics have the most views.
     */
    public static function mayOrderByViews(): bool
    {
        return self::visibility() === self::SHOW_EVERYONE;
    }

    /**
     * `posts_clauses` for a topic list in view order: most first, newest first
     * among equals.
     *
     * A LEFT JOIN on the one meta row, so a topic that nobody has read is
     * still in the list, last. The join is on the key too, so each topic has
     * at most one row and the list has no duplicates.
     *
     * @param array<string, string> $clauses
     * @param WP_Query              $query
     *
     * @return array<string, string>
     */
    public static function viewOrderClauses($clauses, $query)
    {
        if (!$query instanceof WP_Query || !$query->get(self::VIEW_ORDER_VAR)) {
            return $clauses;
        }

        global $wpdb;

        $clauses['join'] .= Connection::prepare(
            " LEFT JOIN {$wpdb->postmeta} AS bc_views ON (bc_views.post_id = {$wpdb->posts}.ID AND bc_views.meta_key = %s)",
            self::META_VIEW_COUNT
        );
        $clauses['orderby'] = "CAST(COALESCE(bc_views.meta_value, '0') AS UNSIGNED) DESC, {$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";

        return $clauses;
    }

    /**
     * Records the topic in a member's list for today. Call under the member's
     * lock (withLock).
     *
     * One transient per member, not per member and topic: a member reading
     * forty topics writes one row to wp_options, not forty. Entries older than
     * a day are dropped as the list is written.
     *
     * @return bool false when the member already has a view on this topic
     *              today, or has reached MAX_SEEN
     */
    private static function markSeen(string $viewer, int $postId): bool
    {
        $key = self::SEEN_PREFIX . wp_hash($viewer);
        $seen = get_transient($key);
        $now = time();
        $seen = self::recent(\is_array($seen) ? $seen : [], $now);

        if (isset($seen[$postId]) || \count($seen) >= self::MAX_SEEN) {
            return false;
        }

        $seen[$postId] = $now;
        set_transient($key, $seen, DAY_IN_SECONDS);

        return true;
    }

    /**
     * Records the topic in a guest's list for today. Call under the address's
     * lock (withLock).
     *
     * All guests behind one address share one transient: the day's budget
     * and each browser's list. A site with no object cache keeps transients
     * in wp_options, and one entry for each browser would add two rows for
     * every new visitor. The entry is small: it holds at most
     * GUEST_ADDRESS_MAX views.
     *
     * @param string $reader the browser's ID, or '' when it sent none
     *
     * @return bool false when this browser already has a view on this topic
     *              today, has reached MAX_SEEN, the address has no budget
     *              left, or the site takes no more new addresses today
     */
    private static function markGuestSeen(string $address, string $reader, int $postId): bool
    {
        $key = self::GUEST_ADDRESS_PREFIX . wp_hash($address);
        $entry = get_transient($key);
        $now = time();

        if (!\is_array($entry) || (int) ($entry['since'] ?? 0) <= $now - DAY_IN_SECONDS) {
            // A new day for this address. Seen lists carry over, so a reload
            // just after the budget resets is still a repeat.
            $seen = \is_array($entry) && \is_array($entry['seen'] ?? null) ? $entry['seen'] : [];

            if (!\is_array($entry) && !self::admitNewAddress($now)) {
                return false;
            }

            $entry = ['since' => $now, 'used' => 0, 'seen' => $seen];
        }

        if ((int) $entry['used'] >= self::GUEST_ADDRESS_MAX) {
            return false;
        }

        // The browser's ID is random and names no one, but it is hashed too:
        // a short hash keeps the entry small.
        $browser = substr(wp_hash('reader|' . $reader), 0, 12);
        $seen = [];

        foreach ((array) $entry['seen'] as $id => $list) {
            $list = self::recent(\is_array($list) ? $list : [], $now);

            if ($list !== []) {
                $seen[$id] = $list;
            }
        }

        $mine = $seen[$browser] ?? [];

        if (isset($mine[$postId]) || \count($mine) >= self::MAX_SEEN) {
            return false;
        }

        $mine[$postId] = $now;
        $seen[$browser] = $mine;
        $entry['seen'] = $seen;
        $entry['used'] = (int) $entry['used'] + 1;
        set_transient($key, $entry, DAY_IN_SECONDS);

        return true;
    }

    /**
     * Whether a guest address with no entry may start one today.
     *
     * Only on a site with no object cache, where each address is two rows in
     * wp_options until WordPress deletes expired transients. A script that
     * changes its address on each request could otherwise fill the table.
     * With an object cache, transients never reach wp_options, so there is no
     * limit.
     */
    private static function admitNewAddress(int $now): bool
    {
        if (wp_using_ext_object_cache()) {
            return true;
        }

        return self::withLock('guest-addresses', static function () use ($now) {
            $tally = get_transient(self::GUEST_TALLY);

            if (!\is_array($tally) || (int) ($tally['since'] ?? 0) <= $now - DAY_IN_SECONDS) {
                $tally = ['since' => $now, 'count' => 0];
            }

            if ((int) $tally['count'] >= self::GUEST_ADDRESSES_MAX) {
                return false;
            }

            $tally['count'] = (int) $tally['count'] + 1;
            set_transient(self::GUEST_TALLY, $tally, max(1, (int) $tally['since'] + DAY_IN_SECONDS - $now));

            return true;
        });
    }

    /**
     * The entries of a [postId => time] list from the last day.
     *
     * @param array<int|string, mixed> $list
     *
     * @return array<int|string, mixed>
     */
    private static function recent(array $list, int $now): array
    {
        return array_filter($list, static fn ($at) => (int) $at > $now - DAY_IN_SECONDS);
    }

    private static function increment(int $postId): void
    {
        if (self::addOne($postId) === 0) {
            // No row yet. The lock keeps a second first view, at the same
            // moment, from inserting a second row: it waits, then finds the
            // row and adds to it.
            self::withLock('views:' . $postId, static function () use ($postId) {
                if (self::addOne($postId) === 0) {
                    add_post_meta($postId, self::META_VIEW_COUNT, 1, true);
                }

                return true;
            });
        }

        wp_cache_delete($postId, 'post_meta');
    }

    /**
     * Adds one to the topic's row for today, on the site's calendar.
     *
     * One statement: the primary key (post_id, day) makes the first view of a
     * day an insert and each later view an update, with no lock. A failure
     * here (for example, the table is not there yet) loses the dated view
     * only. The total is already counted.
     */
    private static function addToDay(int $postId): void
    {
        Connection::query(
            Connection::prepare(
                'INSERT INTO ' . self::daysTable() . ' (post_id, day, views) VALUES (%d, %s, 1)
                 ON DUPLICATE KEY UPDATE views = views + 1',
                $postId,
                wp_date('Y-m-d')
            )
        );
    }

    /**
     * Adds one to the topic's total in SQL.
     *
     * @return int rows changed: 0 when the topic has no total yet
     */
    private static function addOne(int $postId): int
    {
        global $wpdb;

        return (int) Connection::query(
            Connection::prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = %s",
                $postId,
                self::META_VIEW_COUNT
            )
        );
    }

    /**
     * Runs $work while this request holds a named MySQL lock.
     *
     * The name includes the table prefix, so two sites on one database server
     * do not wait on each other. If the lock is not free within LOCK_WAIT
     * seconds, $work does not run: one view is lost, which is better than a
     * view counted twice.
     *
     * @param callable(): bool $work
     */
    private static function withLock(string $name, callable $work): bool
    {
        global $wpdb;

        // MySQL lock names are at most 64 characters.
        $lock = 'bc_' . md5($wpdb->prefix . $name);

        if ((string) Connection::get_var(Connection::prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT)) !== '1') {
            return false;
        }

        try {
            return (bool) $work();
        } finally {
            Connection::query(Connection::prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
