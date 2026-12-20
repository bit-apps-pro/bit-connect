<?php

namespace BitApps\BitConnect\Tests\Services;

use Bit_Connect_MarkPortalUploads;
use PHPUnit\Framework\TestCase;

/**
 * Which profile pictures the migration may mark as portal uploads.
 *
 * @internal
 *
 * @coversNothing
 */
final class MarkPortalUploadsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once \dirname(__DIR__, 2) . '/backend/db/Migrations/Bit_Connect_MarkPortalUploads.php';

        $GLOBALS['__wpdb_calls'] = [];
        // A site of a network: its own posts, the network's users.
        $GLOBALS['wpdb']->prefix = 'wp_2_';
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->prefix = 'wp_';
        $GLOBALS['__wpdb_calls'] = [];
    }

    public function testASiteOfANetworkReadsTheSharedUserMeta(): void
    {
        $query = $this->pictureQuery();

        $this->assertStringContainsString('`wp_usermeta`', $query);
        $this->assertStringNotContainsString('wp_2_usermeta', $query);
        $this->assertStringContainsString('`wp_2_posts`', $query);
    }

    /**
     * The id in the user meta can belong to another site's attachment, and this
     * site can have a file of its own with the same id.
     */
    public function testOnlyThePicturesOwnerCounts(): void
    {
        $this->assertStringContainsString('a.post_author = u.user_id', $this->pictureQuery());
    }

    private function pictureQuery(): string
    {
        (new Bit_Connect_MarkPortalUploads())->up();

        foreach ($GLOBALS['__wpdb_calls'] as $call) {
            if (str_contains((string) $call['query'], 'bit_connect_avatar_id')) {
                return (string) $call['query'];
            }
        }

        $this->fail('The migration did not read the profile pictures.');
    }
}
