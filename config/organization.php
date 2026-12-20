<?php

use App\Organization\Support\MailUrl;

// The Pivot app's store pages. One source for the invitation page and the Organization emails.
// Override with PIVOT_APP_STORE_URL and PIVOT_PLAY_STORE_URL. An empty value keeps the default,
// and a value that is not a valid https:// URL hides the link.
$appStoreUrl = MailUrl::fromEnv(env('PIVOT_APP_STORE_URL'), 'https://apps.apple.com/app/6760004980');
$playStoreUrl = MailUrl::fromEnv(env('PIVOT_PLAY_STORE_URL'), 'https://play.google.com/store/apps/details?id=com.pivotirl.mobile');

// Whole-number settings for the password reset code. An empty or whitespace-only value counts as "not set",
// and so does anything that is not a whole number or is below the minimum, so a blank line in .env can
// never turn a limit into 0. A valid explicit value is kept as it is.
$resetCodeSetting = static function (string $key, int $default, int $minimum): int {
    $value = env($key);

    // Not set, or turned into a boolean by env() ("true"/"false"): not a whole number.
    if (! is_string($value)) {
        return $default;
    }

    $value = trim($value);

    if (! preg_match('/^\d+$/', $value)) {
        return $default;
    }

    return (int) $value >= $minimum ? (int) $value : $default;
};

return [

    'dashboard' => [
        // Base URL of the Organization Dashboard frontend, used in password setup and reset links.
        'url' => env('ORGANIZATION_DASHBOARD_URL'),

        // Dashboard tokens expire; mobile tokens are not affected by this value.
        'token_ttl_minutes' => (int) env('ORGANIZATION_DASHBOARD_TOKEN_TTL_MINUTES', 720),

        // Lifetime of a password reset code, in minutes. Shown in the reset code email.
        // Default 10; at least 1.
        'reset_code_ttl_minutes' => $resetCodeSetting('ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES', 10, 1),

        // Wrong codes allowed before the code is locked and a new one must be requested. Default 5; at least 1.
        'reset_code_max_attempts' => $resetCodeSetting('ORGANIZATION_DASHBOARD_RESET_CODE_MAX_ATTEMPTS', 5, 1),

        // Minimum seconds between two reset codes for the same account. Default 60; 0 turns the wait off.
        'reset_code_resend_seconds' => $resetCodeSetting('ORGANIZATION_DASHBOARD_RESET_CODE_RESEND_SECONDS', 60, 0),

        // Reset codes and first-time dashboard sign-in details (which contain a generated password) are never sent
        // through the log or array mailers unless this is explicitly true (default false), because those write the
        // email to storage/logs or drop it. With those mailers, new dashboard staff get the setup link instead.
        // Even when true it only applies outside production and staging: those environments (APP_ENV) always
        // reject log and array, whatever this is set to.
        // For developer machines only. Setup and reset-link emails are not affected.
        'reset_code_allow_log_mailer' => filter_var(env('ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Shared settings for Organization emails (footer, logo, font and time zone).
    // A link left empty is hidden from the email.
    'mail' => [
        'support_email' => env('ORGANIZATION_SUPPORT_EMAIL', 'support@pivot.app'),
        'help_url' => env('ORGANIZATION_HELP_URL'),
        'privacy_url' => env('ORGANIZATION_PRIVACY_URL'),
        'terms_url' => env('ORGANIZATION_TERMS_URL'),

        // Optional override: a public absolute https:// image URL. When it is empty the emails embed
        // public/assets/img/logo.png in the message itself (an inline cid: image), so no hosting is needed.
        // A value that is set but not a valid https:// URL gives null and the embedded logo is used.
        'logo_url' => MailUrl::fromEnv(env('ORGANIZATION_MAIL_LOGO_URL')),

        // Stylesheet for the brand font, for mail clients that load web fonts. Empty turns it off.
        'font_url' => env('ORGANIZATION_MAIL_FONT_URL', 'https://fonts.bunny.net/css?family=bricolage-grotesque:400,500,600'),

        // Time zone used for the times shown inside emails.
        'timezone' => env('ORGANIZATION_MAIL_TIMEZONE', 'UTC'),

        // Store links in the Pivot app sign-in email. Null hides the button.
        'app_store_url' => $appStoreUrl,
        'play_store_url' => $playStoreUrl,
    ],

    'invitation' => [
        // Host of the emailed link: {base_url}/organization/join?token=…&code=…
        // It must reach this application.
        'base_url' => env('ORGANIZATION_INVITE_BASE_URL', 'https://api.pivotirl.com.au'),

        // Mobile app deep link opened by the "Open in Pivot app" button, e.g. pivot://organization/join.
        // It receives ?token=…&code=…. Set to empty string to disable and show only the code and store links.
        'app_url' => env('ORGANIZATION_INVITE_APP_URL', 'pivot://organization/join'),

        // Same values as organization.mail.app_store_url and play_store_url, kept for the join page.
        'ios_store_url' => $appStoreUrl,
        'android_store_url' => $playStoreUrl,
    ],

    // Demo report data (organization:reports:seed-demo / cleanup-demo). Both settings are empty on every server
    // by default, and the commands refuse to write unless both are set on the server they run on.
    'demo_reports' => [
        // Must be true for the run only.
        'enabled' => (bool) env('ORGANIZATION_DEMO_SEED_ENABLED', false),
        // Exact "host:port/database" targets the commands may write to, comma-separated in the env value.
        // There is no wildcard and no default: an empty list refuses every write. Put only the Staging
        // database here, on the Staging server.
        'allowed_targets' => array_values(array_filter(array_map(
            fn (string $target) => strtolower(trim($target)),
            explode(',', (string) env('ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS', '')),
        ))),
    ],

    'admin_dashboard' => [
        // Admin Dashboard admins allowed to manage organizations (comma-separated emails).
        // The admins table has no roles, so access is denied to every admin unless listed here.
        'manager_emails' => array_values(array_filter(array_map(
            fn (string $email) => strtolower(trim($email)),
            explode(',', (string) env('ORGANIZATION_ADMIN_EMAILS', '')),
        ))),
    ],

];
