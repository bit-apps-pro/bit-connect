<?php

namespace BitApps\BitConnect\Tests\Views;

use BitApps\BitConnect\Views\Body;
use BitApps\BitConnect\Views\Menu;
use PHPUnit\Framework\TestCase;

/**
 * The links that the plugin adds to the WordPress menu are translated.
 *
 * Their names were fixed English text, so the WordPress menu stayed in English
 * beside screens that showed in the language of the user.
 *
 * @internal
 *
 * @coversNothing
 */
final class MenuTest extends TestCase
{
    // ReportService caches the number of waiting reports here.
    private const PENDING_COUNT_KEY = 'bit_connect_reports_pending_targets';

    protected function setUp(): void
    {
        // An empty queue, so that "Reports" has no count bubble.
        set_transient(self::PENDING_COUNT_KEY, 0);
    }

    protected function tearDown(): void
    {
        delete_transient(self::PENDING_COUNT_KEY);
        unset($GLOBALS['__wp_translations']);
    }

    public function testEachLabelIsTranslated(): void
    {
        $english = $this->labels();

        $GLOBALS['__wp_translations']['bit-connect'] = array_combine(
            $english,
            array_map(static fn (string $label): string => $label . ' PL', $english)
        );

        $this->assertSame(
            array_map(static fn (string $label): string => $label . ' PL', $english),
            $this->labels()
        );
    }

    public function testEnglishIsUnchanged(): void
    {
        $this->assertSame(
            ['Bit Connect', 'Dashboard', 'Posts', 'Reports', 'Activity', 'Members', 'Topics', 'Stages', 'Statuses', 'Tags', 'Settings', 'Support'],
            $this->labels()
        );
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        return array_column(array_values(Menu::getSideBarMenu(new Body())), 'name');
    }
}
