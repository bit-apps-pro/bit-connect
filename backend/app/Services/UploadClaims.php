<?php

namespace BitApps\BitConnect\Services;

use BitApps\BitConnect\Deps\BitApps\WPKit\Hooks\Hooks;
use WP_Comment;
use WP_Post;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Uploads that no post has used yet, and clearing them away.
 *
 * A file reaches the media library the moment a member picks it, long before
 * the topic or comment it is for is saved — and often it never is: the modal
 * is closed, the video is taken out of the text again, the upload finishes
 * after the member gave up on it. Each upload is marked pending when it
 * arrives, the mark comes off when a saved post uses it, and the daily cleanup
 * deletes whatever is still pending a day later.
 *
 * Only uploads made through the portal carry the mark, so nothing an
 * administrator put in the media library, and nothing uploaded before this
 * existed, is ever considered.
 */
final class UploadClaims
{
    /** Post meta holding when an unused upload arrived. */
    public const PENDING_META = '_bit_connect_pending_upload';

    /** Post meta marking an attachment as one a member uploaded through the portal. */
    public const PORTAL_META = '_bit_connect_portal_upload';

    /** How long an upload may wait for its post before it is cleared away. */
    public const GRACE = DAY_IN_SECONDS;

    /** Uploads deleted per cleanup run, so one run cannot time out on a backlog. */
    private const BATCH = 100;

    public static function registerHooks(): void
    {
        Hooks::addAction('delete_comment', [self::class, 'handleCommentDeleted'], 10, 2);
    }

    /**
     * Hand a deleted comment's files to the cleanup.
     *
     * Runs before WordPress removes the comment's meta, so the list is still
     * there. Only the comment author's own files that no topic holds: a
     * comment saved before the save path checked this can name another
     * member's file.
     *
     * @param int|string      $commentId
     * @param null|WP_Comment $comment
     */
    public static function handleCommentDeleted($commentId, $comment = null): void
    {
        $ids = get_comment_meta((int) $commentId, '_bit_connect_comment_attachments', true);

        if (!\is_array($ids) || !$comment instanceof WP_Comment) {
            return;
        }

        self::release(self::ownedBy($ids, (int) $comment->user_id, [0]));
    }

    public static function markPending(int $attachmentId): void
    {
        if ($attachmentId > 0) {
            update_post_meta($attachmentId, self::PENDING_META, time());
        }
    }

    /**
     * Mark uploads as used by a saved post.
     *
     * @param int[] $attachmentIds
     */
    public static function claim(array $attachmentIds): void
    {
        foreach (self::ids($attachmentIds) as $id) {
            delete_post_meta($id, self::PENDING_META);
        }
    }

    /**
     * Hand uploads a post no longer uses back to the cleanup.
     *
     * Only the portal's own uploads: one an administrator attached from the
     * media library is left alone.
     *
     * @param int[] $attachmentIds
     */
    public static function release(array $attachmentIds): void
    {
        foreach (self::ids($attachmentIds) as $id) {
            if (get_post_meta($id, self::PORTAL_META, true)) {
                self::markPending($id);
            }
        }
    }

    /**
     * The attachments among the IDs that the user uploaded.
     *
     * A post or comment may hold only its author's own files. The IDs come
     * from the request, so without this check a member could name any file in
     * the media library: link it to their post, read its address, or remove
     * it from their post again and so have it deleted.
     *
     * @param int[]      $attachmentIds
     * @param null|int[] $parents       the post_parent values to accept; null accepts any
     *
     * @return int[]
     */
    public static function ownedBy(array $attachmentIds, int $userId, ?array $parents = null): array
    {
        if ($userId <= 0) {
            return [];
        }

        return array_values(array_filter(
            self::ids($attachmentIds),
            static function (int $id) use ($userId, $parents): bool {
                $attachment = get_post($id);

                return $attachment instanceof WP_Post
                    && $attachment->post_type === 'attachment'
                    && (int) $attachment->post_author === $userId
                    && ($parents === null || \in_array((int) $attachment->post_parent, $parents, true));
            }
        ));
    }

    /**
     * Record an upload made through the portal, pending until a post uses it.
     */
    public static function recordUpload(int $attachmentId): void
    {
        if ($attachmentId <= 0) {
            return;
        }

        self::markPortal($attachmentId);
        self::markPending($attachmentId);
    }

    /**
     * Mark an attachment as the portal's own, without the pending mark: for
     * a profile picture or cover, which is used the moment it is uploaded and
     * is never waiting on a post. The mark keeps it out of the Media Library
     * (ForumUploadsInLibrary).
     */
    public static function markPortal(int $attachmentId): void
    {
        if ($attachmentId > 0) {
            update_post_meta($attachmentId, self::PORTAL_META, 1);
        }
    }

    /**
     * The uploads a post's HTML shows: pictures and videos placed in the text.
     *
     * Read from each `src`, resolved to its attachment by WordPress; an
     * address that is not one of this site's uploads resolves to nothing.
     *
     * @return int[]
     */
    public static function idsInContent(string $html): array
    {
        $ids = [];
        foreach (self::sourcesInContent($html) as $url) {
            $ids[] = (int) attachment_url_to_postid($url);
        }

        return self::ids($ids);
    }

    /**
     * The address of each picture and video placed in a post's HTML, decoded
     * as the browser reads it. No lookup: for checking a known upload against
     * the text, where idsInContent() would cost a query per address.
     *
     * @return string[]
     */
    public static function sourcesInContent(string $html): array
    {
        if (!preg_match_all('/<(?:img|video)\b[^>]*?\ssrc\s*=\s*(["\'])([^"\']+)\1/i', $html, $matches)) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (string $url): string => html_entity_decode($url, \ENT_QUOTES),
            $matches[2]
        )));
    }

    /**
     * Delete uploads still unused after the grace period.
     *
     * Attached ones are skipped whatever their mark says: a post holds them.
     */
    public static function cleanup(): void
    {
        $stale = get_posts(
            [
                'post_type'      => 'attachment',
                'post_status'    => 'inherit',
                'post_parent'    => 0,
                'fields'         => 'ids',
                'posts_per_page' => self::BATCH,
                'no_found_rows'  => true,
                'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- A cron cleanup, in small batches, of unclaimed uploads.
                    [
                        'key'     => self::PENDING_META,
                        'value'   => time() - self::GRACE,
                        'compare' => '<',
                        'type'    => 'NUMERIC',
                    ],
                ],
            ]
        );

        foreach ($stale as $id) {
            wp_delete_attachment((int) $id, true);
        }

        ChunkedUpload::cleanup();
    }

    /**
     * @param array<mixed> $ids
     *
     * @return int[]
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)));
    }
}
