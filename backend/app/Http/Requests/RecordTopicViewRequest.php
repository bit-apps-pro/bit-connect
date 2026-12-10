<?php

namespace BitApps\BitConnect\Http\Requests;

if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Deps\BitApps\WPKit\Http\Request\Request;
use BitApps\BitConnect\Services\PortalAccess;

/**
 * Request input properties.
 *
 * @property int $id
 */
final class RecordTopicViewRequest extends Request
{
    /**
     * Anyone who can read the forum, guests included: a guest's view counts
     * the same as a member's. A members-only forum refuses this the same way
     * it refuses the page — see PortalAccess.
     */
    public function authorize()
    {
        return PortalAccess::canView();
    }

    public function failedAuthorizationMessage(): string
    {
        return PortalAccess::deniedMessage();
    }

    public function rules()
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages()
    {
        return [
            'id.required' => __('Post ID is required.', 'bit-connect'),
            'id.integer'  => __('Post ID must be a valid integer.', 'bit-connect'),
        ];
    }
}
