<?php

namespace BitApps\BitConnect\Tests\Services;

use BitApps\BitConnect\Enum\Capabilities;
use BitApps\BitConnect\Services\ContentScreening;
use BitApps\BitConnect\Services\TopicService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The WordPress word lists, and the listener's say, on a new topic or comment.
 *
 * The forum writes with wp_insert_comment() and wp_insert_post(), which skip
 * the checks WordPress makes on its own comment form, so the lists under
 * Settings → Discussion used to do nothing here.
 *
 * @internal
 *
 * @coversNothing
 */
final class ContentScreeningTest extends TestCase
{
    private const MEMBER = 42;

    private const MODERATOR = 5;

    protected function setUp(): void
    {
        ContentScreening::reset();

        $GLOBALS['__wp_filters'] = [];
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_posts'] = [];
        $GLOBALS['__wp_users'] = [];
        $GLOBALS['__wp_options'] = [
            'disallowed_keys' => "casino\n\n  cheap pills  ",
            'moderation_keys' => 'discount',
        ];
        $GLOBALS['__wp_user_caps'] = [self::MODERATOR => [Capabilities::MODERATE->value => true]];
        $GLOBALS['__wp_current_user_id'] = self::MEMBER;
    }

    protected function tearDown(): void
    {
        ContentScreening::reset();

        $GLOBALS['__wp_filters'] = [];
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_user_caps'] = [];
        $GLOBALS['__wp_posts'] = [];
        $GLOBALS['__wp_current_user_id'] = 0;
    }

    public function testOrdinaryTextIsAllowed(): void
    {
        $this->assertSame('allow', $this->comment('How do I reset my password?'));
    }

    public function testADisallowedWordRefusesTheText(): void
    {
        $this->assertSame('reject', $this->comment('<p>Best CASINO bonus</p>'));
        $this->assertSame('reject', $this->comment('buy cheap pills now'));
    }

    public function testADisallowedWordSplitByMarkupIsStillFound(): void
    {
        $this->assertSame('reject', $this->comment('<p>ca<b>si</b>no</p>'));
    }

    public function testADisallowedWordInATopicTitleRefusesTheTopic(): void
    {
        $this->assertSame('reject', ContentScreening::verdict('topic', self::MEMBER, 'Casino night', 'Body'));
    }

    public function testAModerationWordHoldsTheText(): void
    {
        $this->assertSame('hold', $this->comment('A discount for you'));
    }

    public function testAModeratorIsNotScreened(): void
    {
        $this->assertSame('allow', ContentScreening::verdict('comment', self::MODERATOR, '', 'casino'));
    }

    public function testAListenerMayGiveItsOwnAnswer(): void
    {
        $GLOBALS['__wp_filters']['bit_connect_content_verdict'] = 'hold';

        $this->assertSame('hold', $this->comment('How do I reset my password?'));
    }

    public function testAnAnswerThatIsNotAVerdictIsIgnored(): void
    {
        $GLOBALS['__wp_filters']['bit_connect_content_verdict'] = 'maybe';

        $this->assertSame('reject', $this->comment('casino'));
    }

    public function testTheSameQuestionAsksTheListenersOnce(): void
    {
        $asked = 0;
        $GLOBALS['__wp_filters']['bit_connect_content_verdict'] = static function ($verdict) use (&$asked) {
            ++$asked;

            return $verdict;
        };

        $this->comment('Hello');
        $this->comment('Hello');

        $this->assertSame(1, $asked);
    }

    public function testATopicWithADisallowedWordIsNotCreated(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            (new TopicService())->createTopic(['post_title' => 'Casino night', 'post_content' => 'Body']);
        } finally {
            $this->assertSame([], $GLOBALS['__wp_posts']);
        }
    }

    private function comment(string $content): string
    {
        return ContentScreening::verdict('comment', self::MEMBER, '', $content);
    }
}
