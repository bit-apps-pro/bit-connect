/**
 * Topic Access as this plugin knows it.
 *
 * No `commentUpvote`. The key exists in the stored option when the add-on is
 * installed — the server writes this screen's save over the stored group
 * rather than replacing it, so the add-on's switch survives — but it never
 * reaches this screen: AdminSettingsController::get() reports only the keys
 * this plugin implements. The add-on reads and writes its own.
 */
export interface TopicAccessSettings {
  comment: boolean
  upvote: boolean
}

export interface CleanupSettings {
  deleteDataOnUninstall: boolean
}

/** How the topic form treats one of its optional fields — see TopicFieldMode.php. */
export type TopicFieldMode = 'hidden' | 'optional' | 'required'

export interface TopicFormFieldsSettings {
  topicType: TopicFieldMode
}

/** Who sees how many times a post was read — see TopicViewService.php. */
export type ViewCountVisibility = 'everyone' | 'nobody' | 'staff'

/**
 * No moderation group. This plugin queues reports for a moderator and never
 * acts on them by itself, so it holds no threshold to show or save; the
 * add-on that hides content on a count stores that number behind its own
 * endpoint and draws its own section for it.
 */
export interface Settings {
  cleanup: CleanupSettings
  topicAccess: TopicAccessSettings
  topicFormFields: TopicFormFieldsSettings
  viewCounts: ViewCountVisibility
}

export interface SettingsFormData {
  cleanup: CleanupSettings
  topicAccess: TopicAccessSettings
  topicFormFields: TopicFormFieldsSettings
  viewCounts: ViewCountVisibility
}

// ---- Authentication Settings ------------------------------------------------

export type AuthMode = 'custom_url' | 'plugin_default'

export interface AuthLoginPageCustomization {
  banner: string
  description: string
  title: string
}

export interface AuthSettings {
  /** Read-only — WordPress's "Anyone can register", provided by server */
  canRegister: boolean
  customLoginUrl: string
  customRegistrationUrl: string
  loginPageCustomization: AuthLoginPageCustomization
  /** Read-only — provided by server, not sent on update */
  loginPageUrl: string
  /** Read-only — the screen with that switch, '' when the user cannot open it */
  membershipSettingsUrl: string
  mode: AuthMode
  redirectAfterLogin: string
  redirectAfterLogout: string
  /** Read-only — provided by server, not sent on update */
  registrationPageUrl: string
  requireEmailVerification: boolean
}

export interface AuthSettingsFormData {
  customLoginUrl: string
  customRegistrationUrl: string
  loginPageCustomization: AuthLoginPageCustomization
  mode: AuthMode
  redirectAfterLogin: string
  redirectAfterLogout: string
  requireEmailVerification: boolean
}
