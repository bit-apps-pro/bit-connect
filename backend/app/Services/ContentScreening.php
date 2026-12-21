<?php

namespace BitApps\BitConnect\Services;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Enum\Capabilities;

/**
 * Decides whether a new topic or comment is stored, held or refused.
 *
 * The forum writes its comments with wp_insert_comment(), which skips the
 * checks WordPress makes on a comment from its own form. So the two word lists
 * under Settings → Discussion did nothing here. This class reads them:
 *
 *  - a match in **Disallowed Comment Keys** refuses the topic or comment;
 *  - a match in **Comment Moderation** holds a comment for approval.
 *
 * Then `bit_connect_content_verdict` lets a listener — a spam service, for
 * example — give its own answer (see ExtensionPoints::contentVerdict()).
 *
 * This plugin holds comments only. It has no queue for a held topic, so a
 * `hold` on a topic stores the topic; a listener that holds topics does so
 * itself when the topic is inserted.
 *
 * Moderators are exempt, as they are from the rate limit.
 */
final class ContentScreening
{
    public const ALLOW = 'allow';

    public const HOLD = 'hold';

    public const REJECT = 'reject';

    public const CONTEXT_TOPIC = 'topic';

    public const CONTEXT_COMMENT = 'comment';

    /**
     * The last verdict, by what was asked. A topic is screened before its tags
     * are resolved and again where it is written; the second question must not
     * run the listeners — which may call a remote service — a second time.
     *
     * @var null|array{0: string, 1: string} [fingerprint, verdict]
     */
    private static ?array $last = null;

    /**
     * The answer for one new topic or comment.
     *
     * @param string $context one of the CONTEXT_ constants
     * @param int    $userId  the member who writes
     * @param string $title   the topic's title; '' for a comment
     * @param string $content the text as it will be stored
     *
     * @return string one of ALLOW, HOLD, REJECT
     */
    public static function verdict(string $context, int $userId, string $title, string $content): string
    {
        if ($userId > 0 && user_can($userId, Capabilities::MODERATE->value)) {
            return self::ALLOW;
        }

        $fingerprint = md5($context . '|' . $userId . '|' . $title . '|' . $content);

        if (self::$last !== null && self::$last[0] === $fingerprint) {
            return self::$last[1];
        }

        $text = $title . "\n" . $content . "\n" . wp_strip_all_tags($content);

        $verdict = self::ALLOW;

        if (self::matches((string) get_option('disallowed_keys', ''), $text)) {
            $verdict = self::REJECT;
        } elseif (self::matches((string) get_option('moderation_keys', ''), $text)) {
            $verdict = self::HOLD;
        }

        $verdict = ExtensionPoints::contentVerdict($verdict, $context, $userId, $title, $content);

        self::$last = [$fingerprint, $verdict];

        return $verdict;
    }

    /**
     * What to tell a member whose text was refused. It does not name the word:
     * that would tell a spammer what to change.
     */
    public static function rejectionMessage(): string
    {
        return __('This forum does not allow some of the words in your text. Change the text, then try again.', 'bit-connect');
    }

    /**
     * Forget the remembered verdict. For tests.
     */
    public static function reset(): void
    {
        self::$last = null;
    }

    /**
     * Whether any line of a WordPress word list occurs in the text, the way
     * wp_check_comment_disallowed_list() looks for it: anywhere, in any case.
     */
    private static function matches(string $list, string $text): bool
    {
        foreach (explode("\n", $list) as $word) {
            $word = trim($word);

            if ($word === '') {
                continue;
            }

            if (preg_match('#' . preg_quote($word, '#') . '#iu', $text)) {
                return true;
            }
        }

        return false;
    }
}
