<?php

namespace BitApps\BitConnect\Http\Requests;

if (!defined('ABSPATH')) {
    exit;
}

use BitApps\BitConnect\Config;
use BitApps\BitConnect\Deps\BitApps\WPKit\Http\Request\Request;
use BitApps\BitConnect\Deps\BitApps\WPKit\Utils\Capabilities;
use BitApps\BitConnect\Enum\AdminSettings;
use BitApps\BitConnect\Enum\TopicFieldMode;
use BitApps\BitConnect\Http\Rules\InRule;
use BitApps\BitConnect\Services\AuthService;
use BitApps\BitConnect\Services\TopicFormFields;
use BitApps\BitConnect\Services\TopicViewService;

/**
 * Request input properties.
 *
 * @property array $topicAccess
 * @property array $cleanup
 * @property array $topicFormFields
 * @property null|string $viewCounts
 */
final class UpdateAdminSettingsRequest extends Request
{
    public function authorize()
    {
        return Capabilities::check(AuthService::CAP_MANAGE);
    }

    public function failedAuthorizationMessage(): string
    {
        if (!is_user_logged_in()) {
            return 'You must be logged in to update admin settings.';
        }

        return 'You do not have permission to update admin settings.';
    }

    public function rules()
    {
        return [
            'topicAccess'     => ['required', 'array'],
            'cleanup'         => ['required', 'array'],
            'topicFormFields' => ['required', 'array'],
            // One mode per field — see TopicFieldMode.
            'topicFormFields.topicType' => ['required', 'string', new InRule(TopicFieldMode::values())],
            // Who sees view counts. Optional, so a save from an older screen
            // keeps the stored choice — see toSettingsData().
            'viewCounts' => ['nullable', 'string', new InRule(TopicViewService::visibilityValues())],
        ];
    }

    public function messages()
    {
        return [
            'topicAccess.required'     => 'topicAccess is required.',
            'topicAccess.array'        => 'topicAccess must be an object.',
            'cleanup.required'         => 'cleanup is required.',
            'cleanup.array'            => 'cleanup must be an object.',
            'topicFormFields.required' => 'topicFormFields is required.',
            'topicFormFields.array'    => 'topicFormFields must be an object.',
        ];
    }

    public function toSettingsData(): array
    {
        return [
            // This plugin reads only the two keys it implements off the
            // request, and writes them over whatever is already stored rather
            // than replacing the group. Anything else under topicAccess
            // belongs to whichever plugin put it there, and rebuilding the
            // array from the request would erase a setting this screen never
            // showed every time an administrator pressed Save.
            'topicAccess' => array_merge(
                self::storedTopicAccess(),
                [
                    'comment' => (bool) ($this->topicAccess['comment'] ?? false),
                    'upvote'  => (bool) ($this->topicAccess['upvote'] ?? false),
                ]
            ),
            'cleanup' => [
                'deleteDataOnUninstall' => (bool) ($this->cleanup['deleteDataOnUninstall'] ?? false),
            ],
            // Validated against TopicFieldMode above; normalize() rebuilds the
            // group from those two keys alone, dropping the booleans an earlier
            // build stored in their place.
            'topicFormFields' => TopicFormFields::normalize($this->topicFormFields),
            // Validated above. Absent, the stored choice stays: this method
            // writes the whole option, so a key left out would be erased.
            TopicViewService::SETTING_KEY => \is_string($this->viewCounts ?? null) && $this->viewCounts !== ''
                ? $this->viewCounts
                : TopicViewService::visibility(),
            // No moderation group. This plugin never acts on a report by
            // itself, so it has no threshold to store.
        ];
    }

    /**
     * The Topic Access group as it is stored right now.
     *
     * Read so a save can be written over it rather than in place of it. This
     * plugin owns two of the keys in there and must not assume it owns the
     * rest; see toSettingsData().
     */
    private static function storedTopicAccess(): array
    {
        $stored = Config::getOption(AdminSettings::OPTION_NAME->value, []);

        if (!\is_array($stored) || !\is_array($stored['topicAccess'] ?? null)) {
            return [];
        }

        return $stored['topicAccess'];
    }
}
