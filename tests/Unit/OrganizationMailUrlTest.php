<?php

namespace Tests\Unit;

use App\Organization\Support\MailUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * URL checks for Organization emails. Plain PHPUnit test case: no application and no database.
 */
class OrganizationMailUrlTest extends TestCase
{
    // --- https() ---

    public static function validHttpsUrls(): array
    {
        return [
            'bare host' => ['https://dashboard.example.com', 'https://dashboard.example.com'],
            'with path' => ['https://dashboard.example.com/logo.png', 'https://dashboard.example.com/logo.png'],
            'with port, path and query' => ['https://example.com:8443/a/b?c=d', 'https://example.com:8443/a/b?c=d'],
            'upper-case scheme' => ['HTTPS://Example.com/x', 'HTTPS://Example.com/x'],
            'surrounding spaces are trimmed' => ['  https://example.com/x  ', 'https://example.com/x'],
            'store link with a query' => ['https://play.google.com/store/apps/details?id=com.pivotirl.mobile', 'https://play.google.com/store/apps/details?id=com.pivotirl.mobile'],
            // https() only checks the format. Whether a host is public is dashboardLogo()'s job.
            'localhost is still a valid https URL' => ['https://localhost:3000', 'https://localhost:3000'],
            'private IP is still a valid https URL' => ['https://192.168.1.5/x', 'https://192.168.1.5/x'],
        ];
    }

    #[DataProvider('validHttpsUrls')]
    public function test_https_accepts_a_valid_absolute_https_url(string $input, string $expected): void
    {
        $this->assertSame($expected, MailUrl::https($input));
    }

    public static function unsuitableUrls(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'spaces only' => ['   '],
            'http' => ['http://example.com/logo.png'],
            'http with port' => ['http://example.com:8080/logo.png'],
            'relative path' => ['/logo.png'],
            'bare file name' => ['logo.png'],
            'protocol-relative' => ['//example.com/logo.png'],
            'javascript scheme' => ['javascript:alert(1)'],
            'data scheme' => ['data:image/png;base64,AAAA'],
            'ftp scheme' => ['ftp://example.com/logo.png'],
            'mailto scheme' => ['mailto:someone@example.com'],
            'scheme only' => ['https://'],
            'no host' => ['https:///logo.png'],
            'one slash' => ['https:/example.com/logo.png'],
            'missing colon' => ['https//example.com/logo.png'],
            'space in the host' => ['https://exa mple.com/logo.png'],
            'space in the path' => ['https://example.com/my logo.png'],
            'line break in the path' => ["https://example.com/logo.png\nBcc: x"],
            'plain words' => ['not a url'],
        ];
    }

    #[DataProvider('unsuitableUrls')]
    public function test_https_rejects_anything_that_is_not_an_absolute_https_url(?string $input): void
    {
        $this->assertNull(MailUrl::https($input));
    }

    // --- fromEnv() ---

    public static function blankEnvValues(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'spaces only' => ['   '],
        ];
    }

    #[DataProvider('blankEnvValues')]
    public function test_from_env_gives_the_default_for_a_blank_value(?string $value): void
    {
        $this->assertSame('https://default.example.com/x', MailUrl::fromEnv($value, 'https://default.example.com/x'));
        $this->assertNull(MailUrl::fromEnv($value));
        $this->assertNull(MailUrl::fromEnv($value, null));
    }

    public function test_from_env_keeps_a_valid_https_value_and_ignores_the_default(): void
    {
        $this->assertSame(
            'https://cdn.example.com/logo.png',
            MailUrl::fromEnv('https://cdn.example.com/logo.png', 'https://default.example.com/x'),
        );
        $this->assertSame('https://cdn.example.com/logo.png', MailUrl::fromEnv(' https://cdn.example.com/logo.png '));
    }

    public static function setButInvalidValues(): array
    {
        return [
            'http' => ['http://cdn.example.com/logo.png'],
            'relative' => ['/logo.png'],
            'javascript' => ['javascript:alert(1)'],
            'malformed' => ['https://'],
            'words' => ['not a url'],
        ];
    }

    #[DataProvider('setButInvalidValues')]
    public function test_from_env_gives_null_not_the_default_for_a_value_that_is_set_but_invalid(string $value): void
    {
        $this->assertNull(MailUrl::fromEnv($value, 'https://default.example.com/x'));
    }

    // --- dashboardLogo() ---

    public static function publicDashboardUrls(): array
    {
        return [
            'bare host' => ['https://dashboard.example.com', 'https://dashboard.example.com/logo.png'],
            'trailing slash' => ['https://dashboard.example.com/', 'https://dashboard.example.com/logo.png'],
            'with a path' => ['https://example.com/app', 'https://example.com/app/logo.png'],
            'with a path and trailing slash' => ['https://example.com/app/', 'https://example.com/app/logo.png'],
            'with a port' => ['https://dashboard.example.com:8443', 'https://dashboard.example.com:8443/logo.png'],
            'public IP address' => ['https://8.8.8.8', 'https://8.8.8.8/logo.png'],
            'a .test host (used by the test suite)' => ['https://dashboard.pivot.test', 'https://dashboard.pivot.test/logo.png'],
        ];
    }

    #[DataProvider('publicDashboardUrls')]
    public function test_dashboard_logo_is_built_from_a_public_https_dashboard_url(string $dashboardUrl, string $expected): void
    {
        $this->assertSame($expected, MailUrl::dashboardLogo($dashboardUrl));
    }

    public static function unsuitableDashboardUrls(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'spaces only' => ['   '],
            'http' => ['http://dashboard.example.com'],
            'http localhost (the .env.example value)' => ['http://localhost:3000'],
            'https localhost' => ['https://localhost'],
            'https localhost with port' => ['https://localhost:3000'],
            'localhost in capitals' => ['https://LOCALHOST'],
            'subdomain of localhost' => ['https://app.localhost'],
            'single-label host' => ['https://dashboard'],
            'loopback IPv4' => ['https://127.0.0.1'],
            'unspecified IPv4' => ['https://0.0.0.0'],
            'private 10.x' => ['https://10.0.0.5'],
            'private 172.16.x' => ['https://172.16.0.1'],
            'private 192.168.x' => ['https://192.168.1.5'],
            'link-local' => ['https://169.254.1.1'],
            'loopback IPv6' => ['https://[::1]'],
            'relative' => ['/dashboard'],
            'javascript' => ['javascript:alert(1)'],
            'has a query' => ['https://dashboard.example.com/?x=1'],
            'has a fragment' => ['https://dashboard.example.com/#top'],
        ];
    }

    #[DataProvider('unsuitableDashboardUrls')]
    public function test_dashboard_logo_is_null_for_an_unsuitable_dashboard_url(?string $dashboardUrl): void
    {
        $this->assertNull(MailUrl::dashboardLogo($dashboardUrl));
    }
}
