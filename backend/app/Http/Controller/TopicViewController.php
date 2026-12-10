<?php

namespace BitApps\BitConnect\Http\Controller;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Deps\BitApps\WPKit\Http\Response;
use BitApps\BitConnect\Enum\PostTypes;
use BitApps\BitConnect\Http\Requests\RecordTopicViewRequest;
use BitApps\BitConnect\Services\TopicService;
use BitApps\BitConnect\Services\TopicViewService;

/**
 * Counting a view when a reader opens a topic. See TopicViewService.
 */
final class TopicViewController
{
    public function record(RecordTopicViewRequest $request)
    {
        $post = get_post((int) $request->id);

        // A topic the reader cannot read is as good as missing: a count on it
        // would confirm it exists.
        if (!$post || $post->post_type !== PostTypes::BIT_CONNECT->value || !TopicService::isReadable($post)) {
            return Response::error(__('Post not found.', 'bit-connect'))->httpStatus(404);
        }

        $userAgent = isset($_SERVER['HTTP_USER_AGENT'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))
            : '';

        // The same answer whether or not the view counted: the reader has
        // nothing to do differently, and a "no" would tell a script when its
        // daily list is full.
        TopicViewService::record($post, get_current_user_id(), $userAgent, (string) ($request->reader ?? ''));

        return Response::success(['recorded' => true]);
    }
}
