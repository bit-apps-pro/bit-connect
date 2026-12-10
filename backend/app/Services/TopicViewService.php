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
 *   choose). The address is hashed into a transient name and kept for one day;
 *   it is never stored as it is.
 *
 * Not counted: the topic's own author, a topic that is not published (a hidden
 * topic is read only by its author and the moderators), a request that says it
 * comes from a crawler, and a reader past MAX_SEEN topics in one day — that is
 * a script, not a reader.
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

    private const SEEN_PREFIX = 'bit_connect_seen_';

    /** The most topics one reader adds a view to in a day. */
    private const MAX_SEEN = 300;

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
     * @return bool whether the view was counted
     */
    public static function record(WP_Post $post, int $viewerId, string $userAgent = ''): bool
    {
        if ($post->post_type !== PostTypes::BIT_CONNECT->value || $post->post_status !== 'publish') {
            return false;
        }

        if ($viewerId > 0 && $viewerId === (int) $post->post_author) {
            return false;
        }

        if ($userAgent === '' || preg_match(self::BOT_PATTERN, $userAgent)) {
            return false;
        }

        $viewer = $viewerId > 0 ? 'u' . $viewerId : AuthRateLimiter::address();

        if ($viewer === '') {
            return false;
        }

        if (!self::markSeen($viewer, (int) $post->ID)) {
            return false;
        }

        self::increment((int) $post->ID);

        return true;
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
     * not see counts. Null rather than an absent key, so the client has one
     * shape to read.
     */
    public static function forPayload(WP_Post $post): ?int
    {
        return self::isVisibleFor($post) ? self::count((int) $post->ID) : null;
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
     * Records the topic in the reader's list for today.
     *
     * One transient per reader, not per reader and topic: a guest reading
     * forty topics writes one row to wp_options, not forty. Entries older than
     * a day are dropped as the list is written.
     *
     * @return bool false when the reader already has a view on this topic
     *              today, or has reached MAX_SEEN
     */
    private static function markSeen(string $viewer, int $postId): bool
    {
        $key = self::SEEN_PREFIX . md5($viewer);
        $seen = get_transient($key);
        $seen = \is_array($seen) ? $seen : [];
        $now = time();

        $seen = array_filter($seen, static fn ($at) => (int) $at > $now - DAY_IN_SECONDS);

        if (isset($seen[$postId]) || \count($seen) >= self::MAX_SEEN) {
            return false;
        }

        $seen[$postId] = $now;
        set_transient($key, $seen, DAY_IN_SECONDS);

        return true;
    }

    private static function increment(int $postId): void
    {
        // The first view creates the row. `unique` makes a second first view,
        // at the same moment, fail here and go on to the UPDATE below.
        if (get_post_meta($postId, self::META_VIEW_COUNT, true) === '' && add_post_meta($postId, self::META_VIEW_COUNT, 1, true)) {
            return;
        }

        global $wpdb;

        Connection::query(
            Connection::prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = %s",
                $postId,
                self::META_VIEW_COUNT
            )
        );

        wp_cache_delete($postId, 'post_meta');
    }
}
