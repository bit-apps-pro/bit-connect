<?php

namespace BitApps\BitConnect\Tests\Services;

use BitApps\BitConnect\Config;
use BitApps\BitConnect\Providers\InstallerProvider;
use BitApps\BitConnect\Services\DatabaseUpgrade;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins down who upgrades the database after an update, and what a failure does.
 *
 * A visitor's request can run the upgrade, so a failure must not reach the page,
 * and must not mark the upgrade as done.
 *
 * @internal
 *
 * @coversNothing
 */
final class DatabaseUpgradeTest extends TestCase
{
    private const VERSION_OPTION = 'bit_connect_db_version';

    /** @var int */
    private $runs = 0;

    protected function setUp(): void
    {
        $this->reset();
        $GLOBALS['__wp_options'][self::VERSION_OPTION] = '1.0.0';
    }

    protected function tearDown(): void
    {
        $this->reset();
    }

    public function testAVisitorsRequestRunsTheUpgradeOnce(): void
    {
        $this->assertTrue(DatabaseUpgrade::run($this->migration()));
        $this->assertFalse(DatabaseUpgrade::run($this->migration()));

        $this->assertSame(1, $this->runs);
        $this->assertTrue($this->lockWasReleased());
    }

    public function testACurrentDatabaseCostsNoQuery(): void
    {
        $GLOBALS['__wp_options'][self::VERSION_OPTION] = Config::DB_VERSION;

        $this->assertFalse(DatabaseUpgrade::run($this->migration()));
        $this->assertSame(0, $this->runs);
        $this->assertSame([], $GLOBALS['__wpdb_calls']);
    }

    public function testASecondRequestLeavesARunningUpgradeAlone(): void
    {
        $GLOBALS['__wpdb_lock'] = '0';

        $this->assertFalse(DatabaseUpgrade::run($this->migration()));
        $this->assertSame(0, $this->runs);
        $this->assertFalse($this->lockWasReleased());
    }

    public function testAFailureIsCaughtAndTriedAgainLater(): void
    {
        $failing = function (): void {
            ++$this->runs;

            throw new RuntimeException('CREATE command denied');
        };

        $this->assertFalse(DatabaseUpgrade::run($failing));
        $this->assertSame('1.0.0', $GLOBALS['__wp_options'][self::VERSION_OPTION]);
        $this->assertTrue($this->lockWasReleased());

        // Not on every request in between.
        $this->assertFalse(DatabaseUpgrade::run($failing));
        $this->assertSame(1, $this->runs);

        delete_transient(DatabaseUpgrade::RETRY_TRANSIENT);

        $this->assertTrue(DatabaseUpgrade::run($this->migration()));
        $this->assertSame(Config::DB_VERSION, $GLOBALS['__wp_options'][self::VERSION_OPTION]);
    }

    /**
     * The server can stop a request at any line, and then no catch block runs.
     * The stored versions must not say "done" while a table is still missing:
     * neither an update nor a new activation would create it after that.
     */
    public function testTheVersionsAreStoredAfterAllOtherMigrations(): void
    {
        $migrations = InstallerProvider::migration()['migrations'];

        $this->assertSame('Bit_Connect_PluginOptions', end($migrations));
        $this->assertSame(1, \count(array_keys($migrations, 'Bit_Connect_PluginOptions', true)));
        $this->assertContains('Bit_Connect_ViewDays', $migrations);
    }

    /**
     * 1.2.4 stored 1.0.1 first, so a stopped request left a site with that
     * version and no view_days table. Such a site must run the list again.
     */
    public function testASiteThatStoppedHalfwayIn124RunsTheListAgain(): void
    {
        $GLOBALS['__wp_options'][self::VERSION_OPTION] = '1.0.1';

        $this->assertTrue(DatabaseUpgrade::run($this->migration()));
        $this->assertSame(1, $this->runs);
    }

    private function migration(): callable
    {
        return function (): void {
            ++$this->runs;
            $GLOBALS['__wp_options'][self::VERSION_OPTION] = Config::DB_VERSION;
        };
    }

    private function lockWasReleased(): bool
    {
        foreach ($GLOBALS['__wpdb_calls'] as $call) {
            if (str_contains((string) ($call['query'] ?? ''), 'RELEASE_LOCK')) {
                return true;
            }
        }

        return false;
    }

    private function reset(): void
    {
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wpdb_calls'] = [];
        unset($GLOBALS['__wpdb_lock']);
    }
}
