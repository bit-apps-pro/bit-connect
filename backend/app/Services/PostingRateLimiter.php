<?php

namespace BitApps\BitConnect\Services;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Deps\BitApps\WPKit\Hooks\Hooks;
use BitApps\BitConnect\Enum\Capabilities;

/**
 * Bounds how fast one member may write topics and comments.
 *
 * Voting and reporting were limited; writing was not, so one account — a bot
 * that registered, or a member whose password was taken — could fill the forum
 * and the inboxes of everybody following it. Three limits, all of which must
 * have room:
 *
 *  - **a pause** between two writes of the same kind, which is also what stops
 *    a double submit;
 *  - **a window** — so many in ten minutes, for every member;
 *  - **a first day** — a smaller number for an account less than a day old,
 *    which is where spam accounts do their work.
 *
 * Moderators are exempt: they answer many members in a row, and they are the
 * people who clean up after the accounts this is for.
 *
 * Called from TopicService and CommentService rather than from a controller, so
 * every route that writes for a member meets it. Only a write that was stored
 * is counted.
 */
final class PostingRateLimiter
{
    public const TOPIC = 'topic';

    public const COMMENT = 'comment';

    private const KEY_PREFIX = 'bit_connect_prl_';

    /**
     * How long an account counts as new, in seconds.
     */
    private const NEW_MEMBER_AGE = 86400;

    /**
     * Per kind of write: how many in the window, the window in seconds, how
     * many on a new member's first day, and the pause between two in seconds.
     *
     * @var array<string, array{max: int, window: int, new_member_max: int, interval: int}>
     */
    private const DEFAULTS = [
        self::TOPIC   => ['max' => 5, 'window' => 600, 'new_member_max' => 3, 'interval' => 5],
        self::COMMENT => ['max' => 20, 'window' => 600, 'new_member_max' => 10, 'interval' => 5],
    ];

    /**
     * Why the member may not write now, or null when they may.
     *
     * Does not consume anything — call consume() once the write is stored.
     *
     * @param string $action one of the class constants
     */
    public static function refusal(string $action, int $userId): ?string
    {
        if ($userId <= 0 || self::isExempt($userId)) {
            return null;
        }

        $limits = self::limits($action, $userId);
        $now = time();

        $last = get_transient(self::key($action, 'last', $userId));

        if ($limits['interval'] > 0 && $last !== false && $now - (int) $last < $limits['interval']) {
            return __('You are posting too quickly. Wait a few seconds, then try again.', 'bit-connect');
        }

        $window = self::state($action, 'win', $userId);

        if ($window !== null && $window['count'] >= $limits['max']) {
            return self::waitMessage($window['expires_at'] - $now);
        }

        if (self::isNewMember($userId)) {
            $firstDay = self::state($action, 'new', $userId);

            if ($firstDay !== null && $firstDay['count'] >= $limits['new_member_max']) {
                return __('You reached the limit for a new account. Try again tomorrow.', 'bit-connect');
            }
        }

        return null;
    }

    /**
     * Refuse the write when refusal() has a reason.
     *
     * @throws PostingRateExceeded with that reason as its message
     */
    public static function assertAllowed(string $action, int $userId): void
    {
        $refusal = self::refusal($action, $userId);

        if ($refusal !== null) {
            throw new PostingRateExceeded(esc_html($refusal));
        }
    }

    /**
     * Count one stored write.
     */
    public static function consume(string $action, int $userId): void
    {
        if ($userId <= 0 || self::isExempt($userId)) {
            return;
        }

        $limits = self::limits($action, $userId);

        if ($limits['interval'] > 0) {
            set_transient(self::key($action, 'last', $userId), time(), $limits['interval']);
        }

        self::increment($action, 'win', $userId, $limits['window']);

        if (self::isNewMember($userId)) {
            self::increment($action, 'new', $userId, self::NEW_MEMBER_AGE);
        }
    }

    /**
     * Whether the account is less than a day old.
     */
    public static function isNewMember(int $userId): bool
    {
        $user = get_userdata($userId);

        if (!$user || empty($user->user_registered)) {
            return false;
        }

        // user_registered is stored in GMT.
        $registered = strtotime($user->user_registered . ' UTC');

        return $registered !== false && time() - $registered < self::NEW_MEMBER_AGE;
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    private static function isExempt(int $userId): bool
    {
        return user_can($userId, Capabilities::MODERATE->value);
    }

    /**
     * The limits in force, after the filter has had its say.
     *
     * @return array{max: int, window: int, new_member_max: int, interval: int}
     */
    private static function limits(string $action, int $userId): array
    {
        $defaults = self::DEFAULTS[$action] ?? self::DEFAULTS[self::COMMENT];

        /**
         * Filter the posting limits for one kind of write.
         *
         * `max` and `new_member_max` are clamped to at least 1, so a filter
         * cannot stop every member from posting. An `interval` of 0 removes
         * the pause.
         *
         * @param array{max:int,window:int,new_member_max:int,interval:int} $limits
         * @param string                                                    $action 'topic' or 'comment'
         * @param int                                                       $userId the member who writes
         */
        $limits = (array) Hooks::applyFilter('bit_connect_posting_rate_limits', $defaults, $action, $userId);

        return [
            'max'            => max(1, (int) ($limits['max'] ?? $defaults['max'])),
            'window'         => max(1, (int) ($limits['window'] ?? $defaults['window'])),
            'new_member_max' => max(1, (int) ($limits['new_member_max'] ?? $defaults['new_member_max'])),
            'interval'       => max(0, (int) ($limits['interval'] ?? $defaults['interval'])),
        ];
    }

    /**
     * The window belongs to the first write in it, not the last — see
     * ReportRateLimiter::consume() for why the expiry travels in the value.
     */
    private static function increment(string $action, string $bucket, int $userId, int $window): void
    {
        $state = self::state($action, $bucket, $userId);
        $now = time();

        $expiresAt = $state === null ? $now + $window : $state['expires_at'];
        $count = $state === null ? 0 : $state['count'];

        set_transient(
            self::key($action, $bucket, $userId),
            ['count' => $count + 1, 'expires_at' => $expiresAt],
            max(1, $expiresAt - $now)
        );
    }

    /**
     * The open window, or null when there is none. A window past its expiry is
     * none: a persistent object cache may keep the row a moment longer.
     *
     * @return null|array{count: int, expires_at: int}
     */
    private static function state(string $action, string $bucket, int $userId): ?array
    {
        $value = get_transient(self::key($action, $bucket, $userId));

        if (!\is_array($value) || !isset($value['count'], $value['expires_at'])) {
            return null;
        }

        if ((int) $value['expires_at'] <= time()) {
            return null;
        }

        return ['count' => (int) $value['count'], 'expires_at' => (int) $value['expires_at']];
    }

    private static function waitMessage(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return \sprintf(
            // translators: %d: number of minutes
            _n(
                'You reached the posting limit. Try again in %d minute.',
                'You reached the posting limit. Try again in %d minutes.',
                $minutes,
                'bit-connect'
            ),
            $minutes
        );
    }

    private static function key(string $action, string $bucket, int $userId): string
    {
        return self::KEY_PREFIX . $action . '_' . $bucket . '_' . $userId;
    }
}
