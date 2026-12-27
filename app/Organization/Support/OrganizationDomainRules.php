<?php

namespace App\Organization\Support;

use App\Organization\Models\OrganizationDomain;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Shared validation and matching rules for organization email domains across
 * the Admin Dashboard, Organization API, and invitation validation.
 */
final class OrganizationDomainRules
{
    public const DOMAIN_REGEX = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    /** @var list<string> */
    private const PERSONAL_DOMAINS = [
        'gmail.com',
        'googlemail.com',
        'yahoo.com',
        'ymail.com',
        'outlook.com',
        'hotmail.com',
        'live.com',
        'msn.com',
        'icloud.com',
        'me.com',
        'mac.com',
        'aol.com',
        'proton.me',
        'protonmail.com',
        'gmx.com',
        'yandex.com',
        'mail.com',
        'zoho.com',
    ];

    private const PERSONAL_DOMAIN_PATTERN = '/^(yahoo|hotmail|outlook|live)\.[a-z.]+$/';

    public static function normalize(string $domain): string
    {
        $cleaned = strtolower(trim($domain));

        return ltrim($cleaned, '@');
    }

    public static function isValidFormat(string $domain): bool
    {
        return preg_match(self::DOMAIN_REGEX, $domain) === 1;
    }

    public static function isPersonalDomain(string $domain): bool
    {
        $normalized = self::normalize($domain);

        if (in_array($normalized, self::PERSONAL_DOMAINS, true)) {
            return true;
        }

        if (preg_match(self::PERSONAL_DOMAIN_PATTERN, $normalized) === 1) {
            return true;
        }

        foreach (self::PERSONAL_DOMAINS as $personal) {
            if (str_ends_with($normalized, '.'.$personal)) {
                return true;
            }
        }

        return false;
    }

    public static function emailDomain(string $email): string
    {
        $normalized = Str::lower(trim($email));

        if (! str_contains($normalized, '@')) {
            return '';
        }

        return Str::afterLast($normalized, '@');
    }

    /**
     * True when the email's domain matches any verified OrganizationDomain
     * (exact match, or a subdomain when include_subdomains is enabled).
     *
     * @param  Collection<int, OrganizationDomain>  $verifiedDomains
     */
    public static function emailMatchesVerifiedDomains(string $email, Collection $verifiedDomains): bool
    {
        $host = self::emailDomain($email);
        if ($host === '') {
            return false;
        }

        foreach ($verifiedDomains as $domain) {
            $configured = self::normalize($domain->domain);
            if ($host === $configured) {
                return true;
            }

            if ($domain->include_subdomains && str_ends_with($host, '.'.$configured)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Human-readable validation message when an email does not match the organization's verified domains.
     *
     * @param  Collection<int, OrganizationDomain>  $verifiedDomains
     */
    public static function mismatchMessage(Collection $verifiedDomains): string
    {
        $list = $verifiedDomains
            ->map(fn (OrganizationDomain $domain) => '@'.$domain->domain)
            ->implode(', ');

        return "This email must belong to one of this organization's verified domains ({$list}).";
    }
}
