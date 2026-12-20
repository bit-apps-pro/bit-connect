<?php

namespace BitApps\BitConnect\Tests\Services;

use BitApps\BitConnect\Services\SiteCalendar;
use BitApps\BitConnect\Services\TopicViewService;
use BitApps\BitConnect\Services\UserInsightsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins down where the profile's Views number comes from: the rows of each day
 * for a dated period, and each topic's total for all time.
 *
 * The wrong source gives a believable number, so nothing on the page shows it.
 *
 * @internal
 *
 * @coversNothing
 */
final class UserInsightsViewsTest extends TestCase
{
    private const AUTHOR = 7;

    private const DAYS_TABLE = 'wp_bit_connect_view_days';

    protected function setUp(): void
    {
        $this->reset();
    }

    protected function tearDown(): void
    {
        $this->reset();
        unset($GLOBALS['__wpdb_get_var']);
    }

    #[DataProvider('datedPeriods')]
    public function testADatedPeriodAddsUpTheDaysFromItsFirstDay(string $period): void
    {
        $GLOBALS['__wpdb_get_var'] = '12';
        $firstDay = SiteCalendar::bucketStarts($period)[0]->format('Y-m-d');

        $insights = (new UserInsightsService())->forUser(self::AUTHOR, $period);

        $this->assertSame(12, $insights['totals']['views']);

        $queries = $this->queriesWith(self::DAYS_TABLE);
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('SUM(d.views)', $queries[0]);
        $this->assertStringContainsString("d.day >= '{$firstDay}'", $queries[0]);
        $this->assertStringContainsString('p.post_author = ' . self::AUTHOR, $queries[0]);
        $this->assertStringContainsString("p.post_status = 'publish'", $queries[0]);
        // Dated by the view: an old topic that people read this week counts.
        $this->assertStringNotContainsString('post_date', $queries[0]);
        $this->assertSame([], $this->queriesWith(TopicViewService::META_VIEW_COUNT));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function datedPeriods(): array
    {
        return ['7 days' => ['7d'], '30 days' => ['30d'], '12 months' => ['12m']];
    }

    /**
     * The totals also hold the views from before the table of days existed.
     */
    public function testAllTimeReadsTheTotalsAndNotTheDays(): void
    {
        $GLOBALS['__wpdb_get_var'] = '40';

        $insights = (new UserInsightsService())->forUser(self::AUTHOR, 'all');

        $this->assertSame(40, $insights['totals']['views']);
        $this->assertCount(1, $this->queriesWith(TopicViewService::META_VIEW_COUNT));
        $this->assertSame([], $this->queriesWith(self::DAYS_TABLE));
    }

    #[DataProvider('allPeriods')]
    public function testAReaderWhoDoesNotSeeCountsGetsNull(string $period): void
    {
        $GLOBALS['__wp_options']['bit_connect_admin_settings'] = [
            TopicViewService::SETTING_KEY => TopicViewService::SHOW_NOBODY,
        ];

        $insights = (new UserInsightsService())->forUser(self::AUTHOR, $period);

        $this->assertNull($insights['totals']['views']);
        $this->assertSame([], $this->queriesWith(self::DAYS_TABLE));
        $this->assertSame([], $this->queriesWith(TopicViewService::META_VIEW_COUNT));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allPeriods(): array
    {
        return self::datedPeriods() + ['all time' => ['all']];
    }

    private function reset(): void
    {
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_filters'] = [];
        $GLOBALS['__wp_caps'] = [];
        $GLOBALS['__wp_current_user_id'] = 0;
        $GLOBALS['__wpdb_calls'] = [];
    }

    /**
     * @return list<string>
     */
    private function queriesWith(string $text): array
    {
        $queries = array_map(static fn ($call) => (string) ($call['query'] ?? ''), $GLOBALS['__wpdb_calls']);

        return array_values(array_filter($queries, static fn ($query) => str_contains($query, $text)));
    }
}
