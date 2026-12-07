<?php

namespace BitApps\BitConnect\Http\Controller;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Deps\BitApps\WPKit\Hooks\Hooks;
use BitApps\BitConnect\Deps\BitApps\WPKit\Http\Response;
use BitApps\BitConnect\Enum\ActivityActions;
use BitApps\BitConnect\Enum\NotificationTypes;
use BitApps\BitConnect\Enum\PostTypes;
use BitApps\BitConnect\Http\Requests\CreateCommentRequest;
use BitApps\BitConnect\Http\Requests\DeleteCommentRequest;
use BitApps\BitConnect\Http\Requests\GetCommentsByPostRequest;
use BitApps\BitConnect\Http\Requests\UpdateCommentRequest;
use BitApps\BitConnect\Services\ActivityLogService;
use BitApps\BitConnect\Services\CommentRejected;
use BitApps\BitConnect\Services\CommentSanitizerService;
use BitApps\BitConnect\Services\CommentService;
use BitApps\BitConnect\Services\ContentRemovalService;
use BitApps\BitConnect\Services\ContentVisibilityService;
use BitApps\BitConnect\Services\EditAttributionService;
use BitApps\BitConnect\Services\Events\CommentPublication;
use BitApps\BitConnect\Services\Events\Events;
use BitApps\BitConnect\Services\ExtensionPoints;
use BitApps\BitConnect\Services\MentionService;
use BitApps\BitConnect\Services\NotificationService;
use BitApps\BitConnect\Services\PermissionService;
use BitApps\BitConnect\Services\PortalLocation;
use BitApps\BitConnect\Services\PostingLimits;
use BitApps\BitConnect\Services\ProfileSlugService;
use BitApps\BitConnect\Services\ReportService;
use BitApps\BitConnect\Services\TopicService;
use BitApps\BitConnect\Services\UploadClaims;
use BitApps\BitConnect\Services\UserBadgeService;
use InvalidArgumentException;
use WP_Comment;
use WP_Post;

final class CommentController
{
    public function getByPost(GetCommentsByPostRequest $request)
    {
        $postId = $request->id;

        $post = get_post($postId);

        // A private or hidden topic's comments are as private as the topic.
        if (!$post || $post->post_type !== PostTypes::BIT_CONNECT->value || !TopicService::isReadable($post)) {
            return Response::error('Post not found', 404);
        }

        $validated = $request->validated();
        $page = max(1, (int) ($validated['page'] ?? 1));
        $perPage = max(1, (int) ($validated['per_page'] ?? 10));
        // Passed on as asked for rather than narrowed to the two orderings
        // this plugin performs. An ordering it does not know is offered to
        // whatever does — see ExtensionPoints::orderedComments — and falls
        // back to newest-first when nobody answers, which is what an ordering
        // that reaches nothing has always meant here.
        $sort = \is_string($validated['sort'] ?? null) ? $validated['sort'] : 'newest';

        // Load every approved comment once, then split into top-level threads
        // and a parent => children map. Pagination is applied to the top-level
        // threads only; a thread's descendants always travel with it so the
        // frontend can rebuild the full tree for each page.
        // Same narrowing as TopicService::getTopicComments(): a comment hidden
        // by a report stays in the list so its replies keep their parent, and
        // everything else unapproved stays out.
        $allComments = ContentVisibilityService::filterVisibleComments(
            (array) get_comments(
                [
                    'post_id' => $postId,
                    'status'  => 'all',
                    'orderby' => 'comment_date',
                    'order'   => 'ASC',
                ]
            )
        );

        $topLevel = [];
        $childrenByParent = [];
        foreach ($allComments as $comment) {
            if ((int) $comment->comment_parent === 0) {
                $topLevel[] = $comment;
            } else {
                $childrenByParent[(int) $comment->comment_parent][] = $comment;
            }
        }

        // Asked once, here, and carried through both the ordering and the
        // formatting below. Without the add-on this is 0 and every use of it is
        // a comparison that never matches.
        $pinnedId = ExtensionPoints::pinnedCommentId((int) $postId);

        $topLevel = $this->sortTopLevelComments($topLevel, $sort, $pinnedId);

        $total = \count($topLevel);
        $totalPages = max(1, (int) ceil($total / $perPage));

        // A `#comment-N` link has to open on the page that actually holds N.
        // Resolved here rather than in the client because it depends on the
        // sort and on the whole thread list — the client would have to fetch
        // every page in turn to discover the same number.
        $focus = (int) ($validated['focus'] ?? 0);
        if ($focus > 0) {
            // Cast: the route hands `id` back as a string, and the comparison
            // inside is strict.
            $focusPage = $this->pageOfComment($focus, (int) $postId, $topLevel, $childrenByParent, $perPage);

            // Left on the requested page when the comment is gone, or belongs
            // to another topic: a deleted comment should still open the topic
            // rather than fail the whole request.
            if ($focusPage > 0) {
                $page = $focusPage;
            }
        }

        // Past the end once the list shrank under a stale page number.
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;
        $pageTopLevel = \array_slice($topLevel, $offset, $perPage);

        // Flatten each page thread (top-level comment followed by its whole
        // subtree) into the response; the frontend nests them by parent id.
        $formattedComments = [];
        $appendThread = function ($comment) use (&$appendThread, &$formattedComments, $childrenByParent, $pinnedId) {
            $formattedComments[] = $this->formatComment($comment, $pinnedId);
            $children = $childrenByParent[(int) $comment->comment_ID] ?? [];
            foreach ($children as $child) {
                $appendThread($child);
            }
        };
        foreach ($pageTopLevel as $comment) {
            $appendThread($comment);
        }

        return Response::success(
            [
                'data'       => $formattedComments,
                'pagination' => [
                    'total'        => $total,
                    'per_page'     => $perPage,
                    'current_page' => $page,
                    'total_pages'  => $totalPages,
                ],
            ]
        );
    }

    public function create(CreateCommentRequest $request)
    {
        try {
            $comment = (new CommentService())->create(
                (int) $request->id,
                $request->content,
                $request->parent_id ? (int) $request->parent_id : 0,
                (array) ($request->attachments ?? [])
            );
        } catch (CommentRejected $e) {
            return Response::error($e->getMessage(), $e->status());
        }

        return Response::success($this->formatComment($comment));
    }

    public function update(UpdateCommentRequest $request)
    {
        $commentId = $request->id;

        $comment = get_comment($commentId);
        if (!$comment) {
            return Response::error('Comment not found', 404);
        }

        $currentUser = wp_get_current_user();

        // The author, and nobody else. A moderator who thinks a reply has to go
        // removes it; there is no path here that rewrites it in their name.
        if ((int) $comment->user_id !== $currentUser->ID) {
            return Response::error(__('You are not allowed to edit this comment.', 'bit-connect'), 403);
        }

        $sanitizer = new CommentSanitizerService();

        try {
            $content = $sanitizer->sanitize($request->content);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        }

        $authorId = (int) $comment->user_id;
        $oldAttachmentIds = get_comment_meta($commentId, '_bit_connect_comment_attachments', true);
        $oldAttachmentIds = \is_array($oldAttachmentIds) ? array_map('intval', $oldAttachmentIds) : [];

        // Only the author's own uploads. A file the comment holds already may
        // stay; a new one must also be free of any topic, as on create. Any
        // other ID is dropped.
        $newAttachmentIds = null;
        if ($request->attachments !== null) {
            $submitted = array_values(array_unique(array_map('intval', (array) $request->attachments)));
            $allowed = array_merge(
                UploadClaims::ownedBy(array_intersect($submitted, $oldAttachmentIds), $authorId),
                UploadClaims::ownedBy(array_diff($submitted, $oldAttachmentIds), $authorId, [0])
            );
            $newAttachmentIds = array_values(array_intersect($submitted, $allowed));
        }

        $keptAttachmentIds = $newAttachmentIds ?? $oldAttachmentIds;

        if (!CommentService::hasSubstance($content, array_filter($keptAttachmentIds))) {
            return Response::error(__('Comment content is required.', 'bit-connect'), 422);
        }

        try {
            PostingLimits::assertWithin('comment', $content, $newAttachmentIds);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        }

        // Compared before the write: wp_update_comment() overwrites in place and
        // wp_comments carries no modified column, so once this returns there is
        // nothing left to tell an edit from the original.
        $contentChanged = $content !== $comment->comment_content;

        // CommentSanitizerService already ran wp_kses() with the comment
        // allowlist, as on create. For a member, wp_update_comment() runs
        // core's much smaller comment allowlist again, and it adds that filter
        // back when it is removed. That pass removes every paragraph and list,
        // so the sanitized text is put back after it, for this one write.
        $keepSanitized = static function (array $data) use ($commentId, $content): array {
            if ((int) ($data['comment_ID'] ?? 0) === (int) $commentId) {
                $data['comment_content'] = $content;
            }

            return $data;
        };
        add_filter('wp_update_comment_data', $keepSanitized);

        $result = wp_update_comment(
            [
                'comment_ID'      => $commentId,
                'comment_content' => $content,
            ]
        );

        remove_filter('wp_update_comment_data', $keepSanitized);

        if (is_wp_error($result)) {
            return Response::error('Failed to update comment: ' . $result->get_error_message(), 500);
        }

        // Attachments alone are not an edit to the words, so they do not mark
        // the comment as edited.
        // Nothing is logged alongside it: the guard above lets only the author
        // reach this point, and the activity log records what was done to
        // somebody else's content. The row this used to write could never be
        // reached once editing another member's comment was withdrawn.
        if ($contentChanged) {
            EditAttributionService::recordComment($commentId, $currentUser->ID);

            // An edit that adds a name is how somebody gets brought into a
            // conversation already under way — "@aiden this is the bug you
            // hit" — and the person brought in has heard nothing about it yet.
            $this->notifyAddedMentions($comment, $content);

            // A comment still waiting for approval was never announced, so
            // its edit is not news either.
            $edited = get_comment($commentId);
            $post = $edited instanceof WP_Comment ? get_post((int) $edited->comment_post_ID) : null;

            if ($edited instanceof WP_Comment && $post instanceof WP_Post && CommentPublication::isAnnounced($edited)) {
                Events::commentUpdated($edited, $post);
            }
        }

        if ($newAttachmentIds !== null) {
            // A file the author removes is deleted at once, as the member
            // expects. Only the author's own file that no topic holds: a
            // comment saved before this check can still hold another
            // member's file, and that one is only unlinked.
            $removedIds = UploadClaims::ownedBy(array_diff($oldAttachmentIds, $newAttachmentIds), $authorId, [0]);
            foreach ($removedIds as $removedId) {
                wp_delete_attachment($removedId, true);
            }

            if (!empty($newAttachmentIds)) {
                update_comment_meta($commentId, '_bit_connect_comment_attachments', $newAttachmentIds);
            } else {
                delete_comment_meta($commentId, '_bit_connect_comment_attachments');
            }
        }

        UploadClaims::claim(array_merge($newAttachmentIds ?? [], UploadClaims::ownedBy(UploadClaims::idsInContent($content), $authorId)));

        $updatedComment = get_comment($commentId);
        if (!$updatedComment) {
            return Response::error('Comment updated but could not be retrieved', 500);
        }

        // Resolved rather than defaulted: the author of a pinned reply editing
        // a typo in it gets the comment back, and a `pinned` of false here
        // would take the marker off the row until the next full load.
        $formattedComment = $this->formatComment(
            $updatedComment,
            ExtensionPoints::pinnedCommentId((int) $comment->comment_post_ID)
        );

        return Response::success($formattedComment);
    }

    public function delete(DeleteCommentRequest $request)
    {
        $commentId = $request->id;

        $comment = get_comment($commentId);
        if (!$comment) {
            return Response::error('Comment not found', 404);
        }

        $currentUser = wp_get_current_user();

        if ((int) $comment->user_id !== $currentUser->ID && !PermissionService::canDeleteAny()) {
            return Response::error('You are not allowed to delete this comment', 403);
        }

        // Read before anything is destroyed. This delete takes the whole reply
        // subtree with it, so the count of what went with it is part of the
        // record — afterwards there is nothing left to count.
        $deleted = ContentRemovalService::describe(ReportService::TARGET_COMMENT, (int) $commentId);
        $deletedAuthor = (int) $comment->user_id;
        $topic = get_post((int) $comment->comment_post_ID);
        $notice = [
            'topic_title' => $topic ? (string) $topic->post_title : '',
            'excerpt'     => ActivityLogService::excerpt(wp_strip_all_tags((string) $comment->comment_content)),
            'url'         => PortalLocation::topicUrl((int) $comment->comment_post_ID),
        ];

        if (!ContentRemovalService::remove(ReportService::TARGET_COMMENT, (int) $commentId)) {
            return Response::error('Failed to delete comment', 500);
        }

        ActivityLogService::recordIfNotAuthor(
            ActivityActions::DELETE_COMMENT,
            ActivityLogService::TARGET_COMMENT,
            (int) $commentId,
            $deletedAuthor,
            $deleted
        );

        // A moderator removing someone's comment is the same event as a report
        // upheld with removal, and the author is owed the same notice. Without
        // it the comment simply vanished. Addressed explicitly because the
        // comment the default audience would be read from is already gone;
        // the dispatcher drops the actor, so deleting your own tells nobody.
        if ($deletedAuthor > 0) {
            NotificationService::dispatch(
                NotificationTypes::CONTENT_ACTIONED,
                NotificationService::TARGET_COMMENT,
                (int) $commentId,
                $notice,
                (int) $comment->comment_post_ID,
                [$deletedAuthor]
            );
        }

        return Response::success(['id' => (int) $commentId]);
    }

    /**
     * Tells whoever an edit newly named.
     *
     * Only the names the edit added. Re-telling everyone already in the comment
     * would make a corrected typo indistinguishable from being spoken to, and
     * would let anyone summon the same people again by saving the same words
     * repeatedly.
     *
     * @param WP_Comment $comment the comment as it stood before the write
     * @param string     $content the words as saved
     */
    private function notifyAddedMentions($comment, string $content): void
    {
        $mentioned = MentionService::added((string) $comment->comment_content, $content);

        if ($mentioned === []) {
            return;
        }

        $post = get_post((int) $comment->comment_post_ID);

        NotificationService::dispatch(
            NotificationTypes::MENTION,
            NotificationService::TARGET_COMMENT,
            (int) $comment->comment_ID,
            [
                'topic_title' => $post ? (string) $post->post_title : '',
                // The words as edited, not as written: what the recipient will
                // find when they follow the link is the version that names them.
                'excerpt' => ActivityLogService::excerpt(wp_strip_all_tags($content)),
                'url'     => (string) get_comment_link($comment),
            ],
            (int) $comment->comment_post_ID,
            $mentioned
        );
    }

    /**
     * Sort top-level comments by the requested key.
     *
     * By date, either way round. There is no vote ordering here because there
     * are no reply votes here to order by; a plugin that adds a field to a
     * comment can answer the extension point below with an ordering over it.
     *
     * A pinned reply is then lifted to the front, whatever the sort said. That
     * is the point of pinning it: the topic's author has marked one reply as
     * the one to read, and a reader who switched to "oldest first" has asked
     * about the other two hundred, not about that one. It moves rather than
     * being duplicated, so the thread still appears exactly once.
     *
     * The lift happens here rather than at the call site so it lands before
     * pagination and before pageOfComment() resolves a `#comment-N` link —
     * both of which read the array this returns, and both of which would
     * otherwise answer for an order the reader never sees.
     *
     * @param WP_Comment[] $topLevel
     * @param string       $sort     newest|all, or whatever a listener knows
     * @param int          $pinnedId the pinned reply, or 0 when none is
     *
     * @return WP_Comment[]
     */
    private function sortTopLevelComments($topLevel, $sort, $pinnedId = 0)
    {
        $topLevel = $this->applySort($topLevel, $sort);

        if ($pinnedId <= 0) {
            return $topLevel;
        }

        foreach ($topLevel as $index => $comment) {
            if ((int) $comment->comment_ID === $pinnedId) {
                // Already first under the reader's own sort: leave the array
                // alone rather than splicing it apart and back together.
                if ($index > 0) {
                    array_splice($topLevel, $index, 1);
                    array_unshift($topLevel, $comment);
                }

                break;
            }
        }

        return $topLevel;
    }

    /**
     * The reader's chosen ordering, before pinning has its say.
     *
     * @param WP_Comment[] $topLevel
     * @param string       $sort     newest|all, or whatever a listener knows
     *
     * @return WP_Comment[]
     */
    private function applySort($topLevel, $sort)
    {
        $ordered = ExtensionPoints::orderedComments($topLevel, $sort);

        if ($ordered !== null) {
            return $ordered;
        }

        // "all" => oldest first, everything else => newest first.
        usort(
            $topLevel,
            static function ($a, $b) use ($sort) {
                return $sort === 'all'
                ? strcmp($a->comment_date, $b->comment_date)
                : strcmp($b->comment_date, $a->comment_date);
            }
        );

        return $topLevel;
    }

    /**
     * Which page of threads holds a comment, or 0 when it is not on this topic.
     *
     * Pagination counts top-level threads and a thread's descendants travel
     * with it, so a reply lives on whatever page its root ancestor does. The
     * walk up to that root goes through the same visible-comments map the page
     * was built from rather than re-querying: a reply whose parent was hidden
     * by a report is still in that map — it has to be, or its own children
     * would lose their parent — so the chain never breaks halfway.
     *
     * @param int             $commentId       the comment being linked to
     * @param int             $postId          topic the request is for
     * @param WP_Comment[]    $topLevel        threads, already in sort order
     * @param WP_Comment[][]  $childrenByParent parent id => children
     * @param int             $perPage         threads per page
     */
    private function pageOfComment($commentId, $postId, $topLevel, $childrenByParent, $perPage)
    {
        $byId = [];
        foreach ($childrenByParent as $children) {
            foreach ($children as $child) {
                $byId[(int) $child->comment_ID] = $child;
            }
        }

        // Climb to the root of the thread. Bounded by the number of comments
        // seen so a parent cycle — which the database should never hold, but
        // which would hang the request if it did — cannot loop forever.
        $rootId = $commentId;
        $guard = \count($byId) + 1;
        while (isset($byId[$rootId]) && $guard-- > 0) {
            $comment = $byId[$rootId];

            if ((int) $comment->comment_post_ID !== $postId) {
                return 0;
            }

            $rootId = (int) $comment->comment_parent;
        }

        foreach (array_values($topLevel) as $index => $comment) {
            if ((int) $comment->comment_ID === $rootId) {
                return (int) (floor($index / $perPage) + 1);
            }
        }

        return 0;
    }

    /**
     * @param WP_Comment $comment
     * @param int        $pinnedId the topic's pinned reply, or 0 when none is
     */
    private function formatComment($comment, $pinnedId = 0)
    {
        $authorId = (int) $comment->user_id;
        $authorBadge = UserBadgeService::for($authorId);
        $isHidden = ContentVisibilityService::isCommentHidden($comment);
        $keepsWords = ContentVisibilityService::canViewHidden()
            || ContentVisibilityService::isOwnContent($authorId);

        $attachments = TopicService::formatCommentAttachments((int) $comment->comment_ID);

        return ExtensionPoints::commentFields([
            'id'          => (int) $comment->comment_ID,
            'post'        => (int) $comment->comment_post_ID,
            'parent'      => (int) $comment->comment_parent,
            'author'      => (int) $comment->user_id,
            'author_name' => $comment->comment_author,
            // Empty for guest comments (user_id 0), which have no profile.
            'author_slug' => ProfileSlugService::slugFor((int) $comment->user_id),
            'author_url'  => $comment->comment_author_url,
            'date'        => $comment->comment_date,
            'date_gmt'    => $comment->comment_date_gmt,
            'content'     => [
                // A moderator reads the words to judge them, and so does whoever
                // wrote them; everyone else gets the marker, so the thread still
                // makes sense underneath.
                'rendered' => $isHidden && !$keepsWords
                    ? ContentVisibilityService::tombstone()
                    : Hooks::applyFilter('comment_text', $comment->comment_content),
            ],
            'link'               => get_comment_link($comment),
            'status'             => $comment->comment_approved,
            'type'               => $comment->comment_type,
            'author_avatar_urls' => [
                '24' => get_avatar_url($comment, ['size' => 24]),
                '48' => get_avatar_url($comment, ['size' => 48]),
                '96' => get_avatar_url($comment, ['size' => 96]),
            ],
            // No `votes` or `hasVoted`: this plugin does not implement upvotes
            // on replies, so a reply simply has no upvote control. Another
            // plugin may attach fields of its own through commentFields().
            'attachments' => $attachments,
            // The author's standing, or null for an ordinary member.
            'author_badge' => $authorBadge,
            // "Out of public view", not "you may read this". True on a tombstone
            // too, which is what stops the portal offering to report a reply
            // whose words the reader cannot see. Whether to show a badge as well
            // is the client's call, and it makes it from who is reading.
            'hidden' => $isHidden,
            // Who last edited this and when, or null if nobody has. `by_author`
            // separates the plain "(edited)" from a colleague's byline.
            'edited' => EditAttributionService::forComment((int) $comment->comment_ID),
            // The one reply the topic's author singled out, or false on every
            // reply when nothing is pinned — which is every reply on a forum
            // without the add-on, since nothing here can write a pin. Replies
            // are never pinned: only a top-level comment can be, so the
            // comparison below cannot match one even if a stale id named it.
            'pinned' => $pinnedId > 0
                && (int) $comment->comment_ID === $pinnedId
                && (int) $comment->comment_parent === 0,
            // Superseded by author_badge; kept until the portal stops reading it,
            // because post-commons.ts defaults a missing value to false and would
            // silently un-badge every staff comment. Note this now answers true
            // for a bit_connect_forum_moderate-only member, where the old
            // hasModeratorRole() check (manage_options || bit_connect_forum_manage) said no.
            'isAdmin' => $authorBadge !== null,
        ], (int) $comment->comment_ID);
    }
}
