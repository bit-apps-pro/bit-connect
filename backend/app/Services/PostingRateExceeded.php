<?php

namespace BitApps\BitConnect\Services;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use InvalidArgumentException;

/**
 * A member wrote more topics than PostingRateLimiter allows.
 *
 * An InvalidArgumentException on purpose: every route that creates a topic
 * already turns one of those into a refusal with its message, so a route that
 * has never heard of the rate limit still refuses correctly. A route that
 * knows this class answers 429 instead of 422.
 */
final class PostingRateExceeded extends InvalidArgumentException {}
