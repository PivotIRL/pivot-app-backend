<?php

namespace App\Organization\Support;

/**
 * Checks the URLs used in Organization emails. Email clients cannot load relative, http or
 * localhost images, and a broken link in an email looks like phishing, so an unsuitable URL
 * becomes null and the email leaves that element out.
 */
final class MailUrl
{
    /**
     * The URL when it is a valid absolute https:// URL, otherwise null.
     */
    public static function https(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '' || preg_match('/\s/', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || ($parts['host'] ?? '') === '') {
            return null;
        }

        return $url;
    }

    /**
     * An empty environment value counts as "not set" and gives the default. A value that is set but
     * not a valid https URL gives null, so a typo is visible instead of silently replaced.
     */
    public static function fromEnv(?string $value, ?string $default = null): ?string
    {
        if (trim((string) $value) === '') {
            return $default;
        }

        return self::https($value);
    }
}
