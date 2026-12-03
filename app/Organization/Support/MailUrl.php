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

    /**
     * {dashboard URL}/logo.png, only when the dashboard URL is a public https URL.
     * Null for a missing or empty URL, http, localhost, a host with no dot, or a private IP address.
     */
    public static function dashboardLogo(?string $dashboardUrl): ?string
    {
        $url = self::https($dashboardUrl);

        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);

        if (isset($parts['query']) || isset($parts['fragment']) || ! self::isPublicHost($parts['host'])) {
            return null;
        }

        return rtrim($url, '/').'/logo.png';
    }

    private static function isPublicHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return str_contains($host, '.');
    }
}
