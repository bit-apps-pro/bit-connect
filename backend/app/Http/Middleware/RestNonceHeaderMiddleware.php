<?php

namespace BitApps\BitConnect\Http\Middleware;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Deps\BitApps\WPKit\Http\Request\Request;
use BitApps\BitConnect\Deps\BitApps\WPKit\Http\Response;

/**
 * Accepts only a request that a script sent with the REST nonce in its header.
 *
 * For a GET route that changes data. A link, an image or a prefetch cannot set a
 * header, so none of them can reach the action. The nonce is verified here too:
 * WordPress checks it only for a request that it signs in with a cookie.
 */
final class RestNonceHeaderMiddleware
{
    public function handle(Request $request)
    {
        $nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE'])) : '';

        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return Response::error(__('Invalid nonce token', 'bit-connect'))->httpStatus(403);
        }

        return true;
    }
}
