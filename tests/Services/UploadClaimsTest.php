<?php

namespace BitApps\BitConnect\Tests\Services;

use BitApps\BitConnect\Services\UploadClaims;
use PHPUnit\Framework\TestCase;

/**
 * Pins down which uploads count as used, so the daily cleanup of unused ones
 * can never take a file a post shows.
 *
 * @internal
 *
 * @coversNothing
 */
final class UploadClaimsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_post_meta'] = [];
        $GLOBALS['__wp_attachment_urls'] = [
            'https://forum.example/wp-content/uploads/a.png'   => 11,
            'https://forum.example/wp-content/uploads/b.mp4'   => 12,
            'https://forum.example/wp-content/uploads/c&d.png' => 13,
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_attachment_urls']);
        $GLOBALS['__wp_post_meta'] = [];
    }

    public function testThePicturesAndVideosInATextAreItsUploads(): void
    {
        $html = '<p>See <img src="https://forum.example/wp-content/uploads/a.png" alt=""></p>'
            . '<figure class="wp-block-video"><video src="https://forum.example/wp-content/uploads/b.mp4" controls></video></figure>'
            . '<p><img src="https://forum.example/wp-content/uploads/a.png"></p>';

        $this->assertSame([11, 12], UploadClaims::idsInContent($html));
    }

    public function testAnAddressThatIsNotAnUploadIsIgnored(): void
    {
        $html = '<img src="https://elsewhere.example/x.png"><a href="https://forum.example/wp-content/uploads/a.png">a</a>';

        $this->assertSame([], UploadClaims::idsInContent($html));
    }

    public function testAnEscapedAddressIsReadAsWritten(): void
    {
        $this->assertSame([13], UploadClaims::idsInContent('<img src="https://forum.example/wp-content/uploads/c&amp;d.png">'));
    }

    public function testAnUploadWaitsForItsPostAndIsClaimedByIt(): void
    {
        UploadClaims::recordUpload(11);

        $this->assertNotSame('', get_post_meta(11, UploadClaims::PENDING_META, true));

        UploadClaims::claim([11]);

        $this->assertSame('', get_post_meta(11, UploadClaims::PENDING_META, true));
    }

    public function testOnlyThePortalsOwnUploadsAreHandedBackToTheCleanup(): void
    {
        UploadClaims::recordUpload(11);
        UploadClaims::claim([11]);

        // 12 was put in the media library by an administrator, not the portal.
        UploadClaims::release([11, 12]);

        $this->assertNotSame('', get_post_meta(11, UploadClaims::PENDING_META, true));
        $this->assertSame('', get_post_meta(12, UploadClaims::PENDING_META, true));
    }

    /**
     * A post or comment may hold only its author's files. The IDs come from
     * the request, so any other file in the media library could be named.
     */
    public function testOnlyTheUsersOwnAttachmentsAreAccepted(): void
    {
        $GLOBALS['__wp_posts'] = [
            21 => $this->post(21, 'attachment', 5, 0),
            22 => $this->post(22, 'attachment', 6, 0),
            23 => $this->post(23, 'page', 5, 0),
            24 => $this->post(24, 'attachment', 5, 40),
        ];

        $this->assertSame([21, 24], UploadClaims::ownedBy([21, 22, 23, 24, 99, 0, -1, 21], 5));
        $this->assertSame([21], UploadClaims::ownedBy([21, 24], 5, [0]));
        $this->assertSame([21, 24], UploadClaims::ownedBy(['21', '24'], 5, [0, 40]));
        $this->assertSame([], UploadClaims::ownedBy([21], 0));

        $GLOBALS['__wp_posts'] = [];
    }

    /**
     * A deleted comment's own files go to the cleanup. Another member's file
     * that an old comment named is left alone.
     */
    public function testADeletedCommentHandsOnlyItsAuthorsFilesToTheCleanup(): void
    {
        $GLOBALS['__wp_posts'] = [
            21 => $this->post(21, 'attachment', 5, 0),
            22 => $this->post(22, 'attachment', 6, 0),
        ];
        UploadClaims::recordUpload(21);
        UploadClaims::recordUpload(22);
        UploadClaims::claim([21, 22]);
        $GLOBALS['__wp_comment_meta'][70] = ['_bit_connect_comment_attachments' => [21, 22]];
        $comment = new \WP_Comment();
        $comment->comment_ID = 70;
        $comment->user_id = 5;

        UploadClaims::handleCommentDeleted(70, $comment);

        $this->assertNotSame('', get_post_meta(21, UploadClaims::PENDING_META, true));
        $this->assertSame('', get_post_meta(22, UploadClaims::PENDING_META, true));

        $GLOBALS['__wp_posts'] = [];
        $GLOBALS['__wp_comment_meta'] = [];
    }

    private function post(int $id, string $type, int $author, int $parent): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_type = $type;
        $post->post_author = $author;
        $post->post_parent = $parent;

        return $post;
    }
}
