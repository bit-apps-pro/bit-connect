<?php

namespace BitApps\BitConnect\Tests\Services;

use BitApps\BitConnect\Enum\Capabilities;
use BitApps\BitConnect\Services\PostingRateExceeded;
use BitApps\BitConnect\Services\PostingRateLimiter;
use BitApps\BitConnect\Services\TopicService;
use PHPUnit\Framework\TestCase;

/**
 * How fast one member may write topics and comments.
 *
 * Nothing bounded this before: one account could fill the forum, and the
 * inboxes of its followers, in a few minutes.
 *
 * @internal
 *
 * @coversNothing
 */
final class PostingRateLimiterTest extends TestCase
{
    private const MEMBER = 42;

    private const NEW_MEMBER = 43;

    private const MODERATOR = 5;

    protected function setUp(): void
    {
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_filters'] = [];
        $GLOBALS['__wp_posts'] = [];
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_user_caps'] = [self::MODERATOR => [Capabilities::MODERATE->value => true]];
        $GLOBALS['__wp_users'] = [
            self::MEMBER     => (object) ['ID' => self::MEMBER, 'display_name' => 'Member', 'user_registered' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)],
            self::NEW_MEMBER => (object) ['ID' => self::NEW_MEMBER, 'display_name' => 'New', 'user_registered' => gmdate('Y-m-d H:i:s', time() - 3600)],
            self::MODERATOR  => (object) ['ID' => self::MODERATOR, 'display_name' => 'Mod', 'user_registered' => gmdate('Y-m-d H:i:s', time() - 60)],
        ];
        $GLOBALS['__wp_current_user_id'] = self::MEMBER;
    }

    protected function tearDown(): void
    {
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_filters'] = [];
        $GLOBALS['__wp_posts'] = [];
        $GLOBALS['__wp_user_caps'] = [];
        $GLOBALS['__wp_users'] = [];
        $GLOBALS['__wp_current_user_id'] = 0;
    }

    public function testAMemberWhoHasWrittenNothingMayWrite(): void
    {
        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::TOPIC, self::MEMBER));
        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::COMMENT, self::MEMBER));
    }

    public function testASecondWriteStraightAwayIsRefused(): void
    {
        PostingRateLimiter::consume(PostingRateLimiter::COMMENT, self::MEMBER);

        $this->assertStringContainsString('too quickly', (string) PostingRateLimiter::refusal(PostingRateLimiter::COMMENT, self::MEMBER));
    }

    public function testThePauseIsPerKindOfWrite(): void
    {
        PostingRateLimiter::consume(PostingRateLimiter::TOPIC, self::MEMBER);

        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::COMMENT, self::MEMBER));
    }

    public function testTheFifthTopicInTheWindowIsAllowedAndTheSixthIsNot(): void
    {
        $this->withoutPause();

        for ($i = 0; $i < 4; ++$i) {
            PostingRateLimiter::consume(PostingRateLimiter::TOPIC, self::MEMBER);
        }

        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::TOPIC, self::MEMBER));

        PostingRateLimiter::consume(PostingRateLimiter::TOPIC, self::MEMBER);

        $this->assertStringContainsString('10 minutes', (string) PostingRateLimiter::refusal(PostingRateLimiter::TOPIC, self::MEMBER));
    }

    public function testTheWindowBelongsToTheFirstWriteNotTheLast(): void
    {
        $this->withoutPause();

        PostingRateLimiter::consume(PostingRateLimiter::TOPIC, self::MEMBER);
        $first = $GLOBALS['__wp_transients']['bit_connect_prl_topic_win_42']['expires_at'];

        PostingRateLimiter::consume(PostingRateLimiter::TOPIC, self::MEMBER);

        $this->assertSame($first, $GLOBALS['__wp_transients']['bit_connect_prl_topic_win_42']['expires_at']);
        $this->assertSame(2, $GLOBALS['__wp_transients']['bit_connect_prl_topic_win_42']['count']);
    }

    public function testAWindowPastItsExpiryCountsForNothing(): void
    {
        $GLOBALS['__wp_transients']['bit_connect_prl_topic_win_42'] = ['count' => 99, 'expires_at' => time() - 1];

        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::TOPIC, self::MEMBER));
    }

    public function testANewAccountHasASmallerLimitOnItsFirstDay(): void
    {
        $this->withoutPause();

        for ($i = 0; $i < 3; ++$i) {
            PostingRateLimiter::consume(PostingRateLimiter::TOPIC, self::NEW_MEMBER);
        }

        $this->assertStringContainsString('new account', (string) PostingRateLimiter::refusal(PostingRateLimiter::TOPIC, self::NEW_MEMBER));
    }

    public function testAnOlderAccountIsNotHeldToTheFirstDayLimit(): void
    {
        $this->withoutPause();

        for ($i = 0; $i < 3; ++$i) {
            PostingRateLimiter::consume(PostingRateLimiter::TOPIC, self::MEMBER);
        }

        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::TOPIC, self::MEMBER));
        $this->assertArrayNotHasKey('bit_connect_prl_topic_new_42', $GLOBALS['__wp_transients']);
    }

    public function testAModeratorIsNeverLimitedOrCounted(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            PostingRateLimiter::consume(PostingRateLimiter::COMMENT, self::MODERATOR);
        }

        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::COMMENT, self::MODERATOR));
        $this->assertSame([], $GLOBALS['__wp_transients']);
    }

    public function testAFilterCannotStopEveryMemberFromPosting(): void
    {
        $GLOBALS['__wp_filters']['bit_connect_posting_rate_limits'] = ['max' => 0, 'window' => 0, 'new_member_max' => 0, 'interval' => 0];

        $this->assertNull(PostingRateLimiter::refusal(PostingRateLimiter::TOPIC, self::NEW_MEMBER));
    }

    public function testCreatingATopicCountsItAndTheNextOneIsRefused(): void
    {
        $topics = new TopicService();

        $this->assertNotNull($topics->createTopic(['post_title' => 'First']));

        $this->expectException(PostingRateExceeded::class);

        $topics->createTopic(['post_title' => 'Second']);
    }

    public function testATopicThatWasNotStoredIsNotCounted(): void
    {
        $GLOBALS['__wp_insert_post_error'] = true;

        try {
            (new TopicService())->createTopic(['post_title' => 'Lost']);
        } finally {
            unset($GLOBALS['__wp_insert_post_error']);
        }

        $this->assertSame([], $GLOBALS['__wp_transients']);
    }

    private function withoutPause(): void
    {
        $GLOBALS['__wp_filters']['bit_connect_posting_rate_limits'] = static function (array $limits): array {
            $limits['interval'] = 0;

            return $limits;
        };
    }
}
