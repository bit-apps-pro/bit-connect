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
 * Addresses and IDs are hashed with the site's secret salt (wp_hash) into
 * transient names and kept for one day. Without the salt, a hash of an IPv4
 * address is easy to reverse.
 *
 * Each reader's list is read and written under a database lock (GET_LOCK), and
 * so is the first view of a topic, which creates its meta row. Without the
 * lock, two requests at the same moment both see "not yet": the same view
 * counts twice, or the topic gets two rows and every later view adds to both.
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

    /** Seconds to wait for a lock before the view is dropped. */
    private const LOCK_WAIT = 2;

    /**
     * User agents that announce a crawler, a link preview or a headless
     * browser. Not a full list — a bot that does not say what it is gets
     * through — but it removes the crawlers that run scripts and fetch a page
     * often.
     */
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|headless|facebookexternalhit|lighthouse|pingdom|python-requests|curl\/|wget/i';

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

            $guest = 'g' . $address . '|' . (preg_match('/^[a-f0-9]{32}$/', $reader) ? $reader : '');

            // One lock for the address covers every guest behind it, so the
            // address budget and each guest's list change together.
            $counted = self::withLock(
                'seen:a' . $address,
                static fn () => self::markSeen($guest, $postId, $address)
            );
        }

        if (!$counted) {
            return false;
        }

        self::increment($postId);

        return true;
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
     * Records the topic in the reader's list for today. Call under the
     * reader's lock (withLock).
     *
     * One transient per reader, not per reader and topic: a guest reading
     * forty topics writes one row to wp_options, not forty. Entries older than
     * a day are dropped as the list is written.
     *
     * @param string $address for a guest, the address whose daily budget the
     *                        view uses; '' for a member
     *
     * @return bool false when the reader already has a view on this topic
     *              today, has reached MAX_SEEN, or the address has no budget left
     */
    private static function markSeen(string $viewer, int $postId, string $address = ''): bool
    {
        $key = self::SEEN_PREFIX . wp_hash($viewer);
        $seen = get_transient($key);
        $seen = \is_array($seen) ? $seen : [];
        $now = time();

        $seen = array_filter($seen, static fn ($at) => (int) $at > $now - DAY_IN_SECONDS);

        if (isset($seen[$postId]) || \count($seen) >= self::MAX_SEEN) {
            return false;
        }

        if ($address !== '' && !self::spendGuestBudget($address, $now)) {
            return false;
        }

        $seen[$postId] = $now;
        set_transient($key, $seen, DAY_IN_SECONDS);

        return true;
    }

    /**
     * Takes one view from the address's guest budget for the day.
     *
     * @return bool false when the address already added GUEST_ADDRESS_MAX
     *              guest views in the last day
     */
    private static function spendGuestBudget(string $address, int $now): bool
    {
        $key = self::GUEST_ADDRESS_PREFIX . wp_hash($address);
        $budget = get_transient($key);

        if (!\is_array($budget) || (int) ($budget['since'] ?? 0) <= $now - DAY_IN_SECONDS) {
            $budget = ['since' => $now, 'used' => 0];
        }

        if ((int) $budget['used'] >= self::GUEST_ADDRESS_MAX) {
            return false;
        }

        $budget['used'] = (int) $budget['used'] + 1;
        set_transient($key, $budget, max(1, (int) $budget['since'] + DAY_IN_SECONDS - $now));

        return true;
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
