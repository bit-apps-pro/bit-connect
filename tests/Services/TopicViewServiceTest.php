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
        unset($_SERVER['REMOTE_ADDR'], $GLOBALS['__wpdb_lock'], $GLOBALS['__wp_ext_object_cache']);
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

    /**
     * A bare md5 of an IPv4 address is reversed in seconds. The key uses the
     * site's salted hash.
     */
    public function testAGuestsKeyIsASaltedHash(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER);

        $keys = implode(' ', array_keys($GLOBALS['__wp_transients']));

        $this->assertStringNotContainsString(md5('203.0.113.9'), $keys);
        $this->assertStringContainsString(wp_hash('203.0.113.9'), $keys);
    }

    /**
     * With no object cache, each transient is two wp_options rows. All the
     * browsers behind one address share one transient.
     */
    public function testGuestsBehindOneAddressShareOneStoredEntry(): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId($i));
        }

        $this->assertSame(3, TopicViewService::count(self::TOPIC));
        $this->assertCount(1, $this->guestEntries());
    }

    /**
     * A script that changes its address on each request cannot fill
     * wp_options: past the day's limit, a new address is not counted.
     */
    public function testANewGuestAddressIsRefusedPastTheDailyLimit(): void
    {
        $GLOBALS['__wp_transients']['bit_connect_guest_tally'] = ['since' => time(), 'count' => 5000];

        $this->assertFalse(TopicViewService::record($this->topic(), 0, self::BROWSER));
        $this->assertSame([], $this->guestEntries());

        // Members do not add guest entries, so they still count.
        $this->assertTrue(TopicViewService::record($this->topic(), self::READER, self::BROWSER));
    }

    public function testAnAddressSeenBeforeStillCountsPastTheDailyLimit(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId(1));
        $GLOBALS['__wp_transients']['bit_connect_guest_tally'] = ['since' => time(), 'count' => 5000];

        $this->assertTrue(TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId(2)));
    }

    /**
     * With an object cache, transients never reach wp_options, so there is no
     * limit on new addresses.
     */
    public function testAnObjectCacheLiftsTheNewAddressLimit(): void
    {
        $GLOBALS['__wp_ext_object_cache'] = true;
        $GLOBALS['__wp_transients']['bit_connect_guest_tally'] = ['since' => time(), 'count' => 5000];

        $this->assertTrue(TopicViewService::record($this->topic(), 0, self::BROWSER));
    }

    /**
     * Guests behind one proxy or CDN share an address. Their browser IDs keep
     * them apart.
     */
    public function testGuestsOnOneAddressWithDifferentBrowsersCountSeparately(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId(1));
        TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId(2));

        $this->assertSame(2, TopicViewService::count(self::TOPIC));
    }

    public function testAGuestWithTheSameBrowserIdWhoReloadsAddsNothing(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId(1));

        $this->assertFalse(TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId(1)));
        $this->assertSame(1, TopicViewService::count(self::TOPIC));
    }

    /**
     * An ID in the wrong shape is ignored, not trusted as a separate reader.
     */
    public function testAMalformedBrowserIdReadsAsNoId(): void
    {
        TopicViewService::record($this->topic(), 0, self::BROWSER);

        $this->assertFalse(TopicViewService::record($this->topic(), 0, self::BROWSER, 'not-an-id'));
    }

    /**
     * A script that sends a new browser ID on each request cannot add more
     * than the address's daily budget.
     */
    public function testOneAddressAddsAtMost500GuestViewsADay(): void
    {
        for ($i = 1; $i <= 500; ++$i) {
            TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId($i));
        }

        $this->assertFalse(TopicViewService::record($this->topic(), 0, self::BROWSER, self::readerId(501)));
        $this->assertSame(500, TopicViewService::count(self::TOPIC));

        // Members are not part of a guest budget.
        $this->assertTrue(TopicViewService::record($this->topic(), self::READER, self::BROWSER));
    }

    /**
     * When another request holds the reader's lock, the view is dropped: one
     * view lost is better than one view counted twice.
     */
    public function testAViewIsDroppedWhenTheLockIsNotFree(): void
    {
        $GLOBALS['__wpdb_lock'] = '0';

        $this->assertFalse(TopicViewService::record($this->topic(), self::READER, self::BROWSER));
        $this->assertSame(0, TopicViewService::count(self::TOPIC));
    }

    /**
     * The first view creates the one meta row; later views add to it in SQL.
     */
    public function testTheTotalIsOneRowThatLaterViewsAddTo(): void
    {
        TopicViewService::record($this->topic(), self::READER, self::BROWSER);
        TopicViewService::record($this->topic(), 4, self::BROWSER);

        $this->assertSame(2, TopicViewService::count(self::TOPIC));
        $this->assertSame(2, (int) $GLOBALS['__wp_post_meta'][self::TOPIC][TopicViewService::META_VIEW_COUNT]);
    }

    /**
     * Each counted view also goes to the topic's row for today, which the
     * profile's dated periods read. A view that does not count writes no row.
     */
    public function testACountedViewIsAddedToTodaysRow(): void
    {
        $GLOBALS['__wpdb_calls'] = [];

        TopicViewService::record($this->topic(), self::READER, self::BROWSER);
        TopicViewService::record($this->topic(), self::READER, self::BROWSER);

        $inserts = array_values(array_filter(
            $GLOBALS['__wpdb_calls'],
            static fn ($call) => str_contains((string) $call['query'], 'wp_bit_connect_view_days')
        ));

        $this->assertCount(1, $inserts);
        $this->assertStringContainsString(
            '(' . self::TOPIC . ", '" . gmdate('Y-m-d') . "', 1)",
            $inserts[0]['query']
        );
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE views = views + 1', $inserts[0]['query']);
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

    /**
     * Crawlers and link previews as they name themselves.
     */
    public function testKnownCrawlersAndLinkPreviewsAreNotCounted(): void
    {
        $agents = [
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'Mozilla/5.0 (Linux; Android 7.0;) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; PetalBot;+https://webmaster.petalsearch.com/site/petalbot)',
            'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)',
            'TelegramBot (like TwitterBot)',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2)',
            'Mozilla/5.0 (compatible; Bytespider; spider-feedback@bytedance.com)',
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0 Safari/537.36',
        ];

        foreach ($agents as $i => $agent) {
            $this->assertFalse(
                TopicViewService::record($this->topic(), 0, $agent, self::readerId($i)),
                $agent
            );
        }

        $this->assertSame(0, TopicViewService::count(self::TOPIC));
    }

    /**
     * "bot" inside a phone model is a real reader.
     */
    public function testAPhoneWhoseModelContainsBotIsCounted(): void
    {
        $this->assertTrue(TopicViewService::record(
            $this->topic(),
            0,
            'Mozilla/5.0 (Linux; Android 11; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36',
            self::readerId(1)
        ));
        $this->assertTrue(TopicViewService::record(
            $this->topic(),
            0,
            'Mozilla/5.0 (Linux; Android 10; Cubot P40) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36',
            self::readerId(2)
        ));
    }

    public function testAHiddenTopicIsNotCounted(): void
    {
        $topic = $this->topic();
        $topic->post_status = 'bit_connect_hidden';

        $this->assertFalse(TopicViewService::record($topic, self::READER, self::BROWSER));
    }

    /**
     * Members open private topics, so those collect views too. Otherwise each
     * one shows 0 for ever.
     */
    public function testAPrivateTopicIsCounted(): void
    {
        $topic = $this->topic();
        $topic->post_status = 'private';

        $this->assertTrue(TopicViewService::record($topic, self::READER, self::BROWSER));
        $this->assertSame(1, TopicViewService::forPayload($topic));
    }

    /**
     * A topic that never collects views sends no count, not a 0 for ever.
     */
    public function testAHiddenTopicSendsNoCount(): void
    {
        $topic = $this->topic();
        $topic->post_status = 'bit_connect_hidden';

        $this->assertNull(TopicViewService::forPayload($topic));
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

    /**
     * The stored guest entries, one for each address.
     *
     * @return array<string, mixed>
     */
    private function guestEntries(): array
    {
        return array_filter(
            $GLOBALS['__wp_transients'],
            static fn ($key) => str_starts_with((string) $key, 'bit_connect_guests_'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** A browser ID in the shape record-view-api.ts makes. */
    private static function readerId(int $n): string
    {
        return md5('browser-' . $n);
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
