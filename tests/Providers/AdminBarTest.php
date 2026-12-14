<?php

namespace BitApps\BitConnect\Tests\Providers;

use BitApps\BitConnect\Config;
use BitApps\BitConnect\Providers\HookProvider;
use BitApps\BitConnect\Services\PortalLocation;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_Post;

/**
 * The plugin hides the WordPress toolbar on the portal, and only there.
 *
 * It once answered `show_admin_bar` with false for every page outside wp-admin,
 * so the toolbar was gone from the whole site while the plugin was active.
 *
 * @internal
 *
 * @coversNothing
 */
final class AdminBarTest extends TestCase
{
    private const PORTAL_PAGE_ID = 42;

    protected function setUp(): void
    {
        $GLOBALS['__wp_posts'] = [$this->makePage(self::PORTAL_PAGE_ID, 'community')];
        $GLOBALS['__wp_did_actions'] = ['wp' => 1];
        Config::updateOption('portal_page', 'community');
        PortalLocation::resetCache();
    }

    protected function tearDown(): void
    {
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_posts'] = [];
        $GLOBALS['__wp_did_actions'] = [];
        unset($GLOBALS['__wp_queried_object'], $GLOBALS['__wp_is_admin']);
        PortalLocation::resetCache();
    }

    public function testTheToolbarStaysOnPagesThatAreNotThePortal(): void
    {
        $GLOBALS['__wp_queried_object'] = $this->makePage(7, 'about', '<p>About us</p>');

        $this->assertTrue($this->filter(true));
    }

    public function testTheToolbarStaysWhereNoPostIsQueried(): void
    {
        // A blog home page, a search or a 404.
        $GLOBALS['__wp_queried_object'] = null;

        $this->assertTrue($this->filter(true));
    }

    public function testTheToolbarIsHiddenOnThePortalPage(): void
    {
        // Topics, profiles and archives all query this page too.
        $GLOBALS['__wp_queried_object'] = $this->makePage(self::PORTAL_PAGE_ID, 'community');

        $this->assertFalse($this->filter(true));
    }

    public function testTheToolbarIsHiddenOnAPageThatEmbedsThePortal(): void
    {
        $GLOBALS['__wp_queried_object'] = $this->makePage(8, 'support', '<p>Hi</p>[bit-connect]');

        $this->assertFalse($this->filter(true));
    }

    public function testAMemberWhoTurnedTheToolbarOffDoesNotGetItBack(): void
    {
        $GLOBALS['__wp_queried_object'] = $this->makePage(7, 'about');

        $this->assertFalse($this->filter(false));
    }

    public function testNothingIsDecidedBeforeThePageIsKnown(): void
    {
        // WordPress keeps the first false for the whole request, so a plugin that
        // asks early must not make this answer final.
        $GLOBALS['__wp_did_actions'] = [];
        $GLOBALS['__wp_queried_object'] = $this->makePage(self::PORTAL_PAGE_ID, 'community');

        $this->assertTrue($this->filter(true));
    }

    public function testTheAdminAreaIsLeftAlone(): void
    {
        $GLOBALS['__wp_is_admin'] = true;
        $GLOBALS['__wp_queried_object'] = $this->makePage(self::PORTAL_PAGE_ID, 'community');

        $this->assertTrue($this->filter(true));
    }

    private function filter(bool $show): bool
    {
        // The constructor registers every hook of the plugin; only the filter is wanted.
        $provider = (new ReflectionClass(HookProvider::class))->newInstanceWithoutConstructor();

        return $provider->hideAdminBar($show);
    }

    private function makePage(int $id, string $slug, string $content = ''): WP_Post
    {
        $page = new WP_Post();
        $page->ID = $id;
        $page->post_name = $slug;
        $page->post_type = 'page';
        $page->post_status = 'publish';
        $page->post_parent = 0;
        $page->post_content = $content;

        return $page;
    }
}
