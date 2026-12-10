<?php

namespace BitApps\BitConnect\Tests\Services;

use BitApps\BitConnect\Enum\Capabilities;
use BitApps\BitConnect\Services\TopicViewService;
use PHPUnit\Framework\TestCase;
use WP_Post;
use WP_Query;

/**
 * Pins down what counts as a view and who sees the count.
 *
 * The failure modes are quiet: a reload that adds a view makes every number a
 * little too high, and a setting that does not hold leaks the count to readers
 * the admin chose to hide it from. Nothing on the page shows either.
 *
 * @internal
 *
 * @coversNothing
 */
final class TopicViewServiceTest extends TestCase
{
    private const AUTHOR = 7;

    private const READER = 3;

    private const TOPIC = 1491;

    private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';

    private const OPTION = 'bit_connect_admin_settings';

    private const CLAUSES = ['join' => '', 'orderby' => 'wp_posts.post_date DESC', 'where' => ''];

    protected function setUp(): void
    {
        $GLOBALS['__wp_post_meta'] = [];
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_caps'] = [];
        $GLOBALS['__wp_current_user_id'] = 0;
        $GLOBALS['__wp_filters'] = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    }

    protected function tearDown(): void
    {
        $GLOBALS['__wp_post_meta'] = [];
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_caps'] = [];
        $GLOBALS['__wp_current_user_id'] = 0;
        unset($_SERVER['REMOTE_ADDR']);
    }

    // -----------------------------------------------------------------------
    // Counting
    // -----------------------------------------------------------------------

    public function testAFirstViewIsCounted(): void
    {
        $this->assertTrue(TopicViewService::record($this->topic(), self::READER, self::BROWSER));

        $this->assertSame(1, TopicViewService::count(self::TOPIC));
    }

    public function testViewsFromDifferentReadersAddUp(): void
    {
        TopicViewService::record($this->topic(), self::READER, self::BROWSER);
        TopicViewService::record($this->topic(), 4, self::BROWSER);
        TopicViewService::record($this->topic(), 0, self::BROWSER);

        $this->assertSame(3, TopicViewService::count(self::TOPIC));
    }

    public function testAMemberWhoReadsAgainTheSameDayAddsNothing(): void
    {
        TopicViewService::record($this->topic(), self::READER, self::BROWSER);

        $this->assertFalse(TopicViewService::record($this->topic(), self::READER, self::BROWSER));
        $this->assertSame(1, TopicViewService::count(self::TOPIC));
    }

    /**
     * A member is the same reader from any address.
     */
    public function testAMemberOnAnotherAddressIsStillTheSameReader(): void
    {
        TopicViewService::record($this->topic(), self::READER, self::BROWSER);
        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';

        $this->assertFalse(TopicViewService::record($this->topic(), self::READER, self::BROWSER));
    }

    public function testAGuestWhoReloadsAddsNothing(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER);

        $this->assertFalse(TopicViewService::record($this->topic(), 0, self::BROWSER));
        $this->assertSame(1, TopicViewService::count(self::TOPIC));
    }

    public function testGuestsOnDifferentAddressesCountSeparately(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER);
        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';
        TopicViewService::record($this->topic(), 0, self::BROWSER);

        $this->assertSame(2, TopicViewService::count(self::TOPIC));
    }

    public function testAViewFromYesterdayLetsTheReaderCountAgain(): void
    {
        TopicViewService::record($this->topic(), self::READER, self::BROWSER);

        foreach ($GLOBALS['__wp_transients'] as $key => $seen) {
            if (\is_array($seen) && isset($seen[self::TOPIC])) {
                $GLOBALS['__wp_transients'][$key][self::TOPIC] = time() - DAY_IN_SECONDS - 1;
            }
        }

        $this->assertTrue(TopicViewService::record($this->topic(), self::READER, self::BROWSER));
        $this->assertSame(2, TopicViewService::count(self::TOPIC));
    }

    /**
     * The address is hashed into the key and never stored as it is.
     */
    public function testAGuestsAddressIsNotStored(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER);

        $this->assertStringNotContainsString('203.0.113.9', serialize($GLOBALS['__wp_transients']));
    }

    public function testTheAuthorsOwnViewIsNotCounted(): void
    {
        $this->assertFalse(TopicViewService::record($this->topic(), self::AUTHOR, self::BROWSER));
        $this->assertSame(0, TopicViewService::count(self::TOPIC));
    }

    public function testACrawlerIsNotCounted(): void
    {
        $this->assertFalse(
            TopicViewService::record($this->topic(), 0, 'Mozilla/5.0 (compatible; Googlebot/2.1)')
        );
        $this->assertFalse(TopicViewService::record($this->topic(), 0, ''));
        $this->assertSame(0, TopicViewService::count(self::TOPIC));
    }

    public function testAHiddenTopicIsNotCounted(): void
    {
        $topic = $this->topic();
        $topic->post_status = 'bit_connect_hidden';

        $this->assertFalse(TopicViewService::record($topic, self::READER, self::BROWSER));
    }

    public function testAnotherPostTypeIsNotCounted(): void
    {
        $topic = $this->topic();
        $topic->post_type = 'page';

        $this->assertFalse(TopicViewService::record($topic, self::READER, self::BROWSER));
    }

    /**
     * A reader past the daily limit is a script: it reads, and counts nothing.
     */
    public function testAReaderPastTheDailyLimitIsNotCounted(): void
    {
        for ($id = 1; $id <= 300; ++$id) {
            $topic = $this->topic();
            $topic->ID = $id;
            TopicViewService::record($topic, self::READER, self::BROWSER);
        }

        $this->assertFalse(TopicViewService::record($this->topic(), self::READER, self::BROWSER));
        $this->assertSame(0, TopicViewService::count(self::TOPIC));
    }

    // -----------------------------------------------------------------------
    // Who sees the count
    // -----------------------------------------------------------------------

    public function testEveryoneSeesTheCountByDefault(): void
    {
        $this->assertSame(TopicViewService::SHOW_EVERYONE, TopicViewService::visibility());
        $this->assertSame(0, TopicViewService::forPayload($this->topic()));
    }

    public function testAnUnknownStoredValueFallsBackToEveryone(): void
    {
        $this->setVisibility('friends');

        $this->assertSame(TopicViewService::SHOW_EVERYONE, TopicViewService::visibility());
    }

    public function testNobodySeesTheCountWhenItIsSwitchedOff(): void
    {
        $this->setVisibility(TopicViewService::SHOW_NOBODY);
        $GLOBALS['__wp_current_user_id'] = self::AUTHOR;

        $this->assertNull(TopicViewService::forPayload($this->topic()));
    }

    public function testViewsAreStillCountedWhenNobodySeesThem(): void
    {
        $this->setVisibility(TopicViewService::SHOW_NOBODY);

        TopicViewService::record($this->topic(), self::READER, self::BROWSER);

        $this->assertSame(1, TopicViewService::count(self::TOPIC));
    }

    public function testStaffSettingShowsTheCountToTheAuthor(): void
    {
        $this->setVisibility(TopicViewService::SHOW_STAFF);
        $GLOBALS['__wp_current_user_id'] = self::AUTHOR;

        $this->assertSame(0, TopicViewService::forPayload($this->topic()));
    }

    public function testStaffSettingShowsTheCountToAModerator(): void
    {
        $this->setVisibility(TopicViewService::SHOW_STAFF);
        $GLOBALS['__wp_current_user_id'] = self::READER;
        $GLOBALS['__wp_caps'] = [Capabilities::MODERATE->value => true];

        $this->assertSame(0, TopicViewService::forPayload($this->topic()));
    }

    public function testStaffSettingHidesTheCountFromOtherReaders(): void
    {
        $this->setVisibility(TopicViewService::SHOW_STAFF);

        $GLOBALS['__wp_current_user_id'] = self::READER;
        $this->assertNull(TopicViewService::forPayload($this->topic()));

        $GLOBALS['__wp_current_user_id'] = 0;
        $this->assertNull(TopicViewService::forPayload($this->topic()));
    }

    // -----------------------------------------------------------------------
    // Most viewed first
    // -----------------------------------------------------------------------

    public function testAListMayBeInViewOrderOnlyWhenEveryoneSeesTheCounts(): void
    {
        $this->assertTrue(TopicViewService::mayOrderByViews());

        $this->setVisibility(TopicViewService::SHOW_STAFF);
        $this->assertFalse(TopicViewService::mayOrderByViews());

        $this->setVisibility(TopicViewService::SHOW_NOBODY);
        $this->assertFalse(TopicViewService::mayOrderByViews());
    }

    /**
     * A LEFT JOIN on the one meta key: a topic nobody has read stays in the
     * list, last, and no topic appears twice.
     */
    public function testAQueryAskingForViewOrderJoinsEachTopicsViewCount(): void
    {
        $clauses = TopicViewService::viewOrderClauses(
            self::CLAUSES,
            $this->query([TopicViewService::VIEW_ORDER_VAR => true])
        );

        $this->assertStringContainsString(
            "LEFT JOIN wp_postmeta AS bc_views ON (bc_views.post_id = wp_posts.ID AND bc_views.meta_key = '_bit_connect_view_count')",
            $clauses['join']
        );
        $this->assertStringStartsWith("CAST(COALESCE(bc_views.meta_value, '0') AS UNSIGNED) DESC", $clauses['orderby']);
        $this->assertStringContainsString('wp_posts.post_date DESC', $clauses['orderby']);
    }

    public function testEveryOtherQueryIsLeftAlone(): void
    {
        $this->assertSame(self::CLAUSES, TopicViewService::viewOrderClauses(self::CLAUSES, $this->query([])));
    }

    /**
     * The profile total follows the same rule as a topic's count.
     */
    public function testAProfileTotalFollowsTheSetting(): void
    {
        $this->setVisibility(TopicViewService::SHOW_STAFF);

        $GLOBALS['__wp_current_user_id'] = self::READER;
        $this->assertFalse(TopicViewService::isVisibleForAuthor(self::AUTHOR));
        $this->assertTrue(TopicViewService::isVisibleForAuthor(self::READER));
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function query(array $vars): WP_Query
    {
        return new class($vars) extends WP_Query {
            /** @param array<string, mixed> $vars */
            public function __construct(private array $vars) {}

            /** @return mixed */
            public function get($key, $default = '')
            {
                return $this->vars[$key] ?? $default;
            }
        };
    }

    private function setVisibility(string $value): void
    {
        $GLOBALS['__wp_options'][self::OPTION] = [TopicViewService::SETTING_KEY => $value];
    }

    private function topic(): WP_Post
    {
        $post = new WP_Post();
        $post->ID = self::TOPIC;
        $post->post_author = self::AUTHOR;
        $post->post_type = 'bit-connect';
        $post->post_title = 'Cannot log in';
        $post->post_status = 'publish';

        return $post;
    }
}
