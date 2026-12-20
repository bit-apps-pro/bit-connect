<?php

namespace BitApps\BitConnect\Services;

// Prevent direct script access
if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Deps\BitApps\WPKit\Hooks\Hooks;

/**
 * Two checks that catch a simple bot on the portal's registration form.
 *
 *  - **A field no person sees.** The form carries an input that is hidden from
 *    people and from screen readers. A script that fills every input fills it.
 *  - **A minimum fill time.** The form reports how long it was open. A person
 *    needs a few seconds to type an email address and a password twice.
 *
 * Neither stops a bot written for this form; the rate limit and email
 * verification are for that. A request without the fill time is let through:
 * a page cache may serve an older form for a while after an update, and a
 * member who uses it must still be able to register.
 */
final class SignupTrap
{
    /**
     * The least time a person needs to fill the form, in milliseconds.
     */
    private const MIN_FILL_TIME = 3000;

    /**
     * Why the registration is refused, or null when nothing was caught.
     *
     * @param mixed $hiddenField the value of the field no person sees
     * @param mixed $elapsed     how long the form was open, in milliseconds
     */
    public static function refusal($hiddenField, $elapsed): ?string
    {
        if (\is_string($hiddenField) && trim($hiddenField) !== '') {
            return __('The registration did not complete. Reload the page, then try again.', 'bit-connect');
        }

        if ($elapsed === null || $elapsed === '') {
            return null;
        }

        /**
         * Filter the least time the registration form must be open.
         *
         * @param int $milliseconds 0 turns the check off
         */
        $minimum = (int) Hooks::applyFilter('bit_connect_signup_min_fill_time', self::MIN_FILL_TIME);

        if ($minimum > 0 && (int) $elapsed < $minimum) {
            return __('That was very fast. Wait a moment, then try again.', 'bit-connect');
        }

        return null;
    }
}
