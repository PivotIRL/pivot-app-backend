<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Loads config/organization.php with chosen environment values and checks the email settings.
 * Plain PHPUnit test case: no application and no database. Only process environment values are
 * changed, and they are restored after every test.
 */
class OrganizationMailConfigTest extends TestCase
{
    private const APP_STORE = 'https://apps.apple.com/app/6760004980';

    private const PLAY_STORE = 'https://play.google.com/store/apps/details?id=com.pivotirl.mobile';

    private const FONT = 'https://fonts.bunny.net/css?family=bricolage-grotesque:400,500,600';

    private const KEYS = [
        'ORGANIZATION_DASHBOARD_URL',
        'ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES',
        'ORGANIZATION_DASHBOARD_RESET_CODE_MAX_ATTEMPTS',
        'ORGANIZATION_DASHBOARD_RESET_CODE_RESEND_SECONDS',
        'ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER',
        'ORGANIZATION_SUPPORT_EMAIL',
        'ORGANIZATION_HELP_URL',
        'ORGANIZATION_PRIVACY_URL',
        'ORGANIZATION_TERMS_URL',
        'ORGANIZATION_MAIL_LOGO_URL',
        'ORGANIZATION_MAIL_FONT_URL',
        'ORGANIZATION_MAIL_TIMEZONE',
        'PIVOT_APP_STORE_URL',
        'PIVOT_PLAY_STORE_URL',
    ];

    /** @var array<string, array{env: mixed, server: mixed, getenv: string|false}> */
    private array $original = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::KEYS as $key) {
            $this->original[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];

            // Start from "nothing set", so a developer's own .env cannot change the result.
            $this->setEnv($key, null);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $key => $value) {
            $value['env'] === null ? $this->unsetEverywhere($key) : $_ENV[$key] = $value['env'];
            if ($value['server'] === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $value['server']; }
            $value['getenv'] === false ? putenv($key) : putenv("{$key}={$value['getenv']}");
        }

        parent::tearDown();
    }

    /**
     * null removes the variable, a string (including '') sets it, like a line in .env.
     */
    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            $this->unsetEverywhere($key);

            return;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }

    private function unsetEverywhere(string $key): void
    {
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);
    }

    /**
     * @param  array<string, string|null>  $env
     */
    private function config(array $env = []): array
    {
        foreach ($env as $key => $value) {
            $this->setEnv($key, $value);
        }

        return require dirname(__DIR__, 2).'/config/organization.php';
    }

    // --- Defaults ---

    public function test_the_defaults_when_nothing_is_set(): void
    {
        $config = $this->config();

        $this->assertSame(10, $config['dashboard']['reset_code_ttl_minutes']);
        $this->assertSame('support@pivot.app', $config['mail']['support_email']);
        $this->assertNull($config['mail']['help_url']);
        $this->assertNull($config['mail']['privacy_url']);
        $this->assertNull($config['mail']['terms_url']);
        $this->assertSame(self::FONT, $config['mail']['font_url']);
        $this->assertSame('UTC', $config['mail']['timezone']);
        $this->assertNull($config['mail']['logo_url']);
    }

    public function test_the_mail_settings_follow_their_environment_values(): void
    {
        $config = $this->config([
            'ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES' => '15',
            'ORGANIZATION_SUPPORT_EMAIL' => 'help@pivot.test',
            'ORGANIZATION_HELP_URL' => 'https://pivot.test/help',
            'ORGANIZATION_PRIVACY_URL' => 'https://pivot.test/privacy',
            'ORGANIZATION_TERMS_URL' => 'https://pivot.test/terms',
            'ORGANIZATION_MAIL_FONT_URL' => 'https://fonts.test/other.css',
            'ORGANIZATION_MAIL_TIMEZONE' => 'Asia/Colombo',
        ]);

        $this->assertSame(15, $config['dashboard']['reset_code_ttl_minutes']);
        $this->assertSame('help@pivot.test', $config['mail']['support_email']);
        $this->assertSame('https://pivot.test/help', $config['mail']['help_url']);
        $this->assertSame('https://pivot.test/privacy', $config['mail']['privacy_url']);
        $this->assertSame('https://pivot.test/terms', $config['mail']['terms_url']);
        $this->assertSame('https://fonts.test/other.css', $config['mail']['font_url']);
        $this->assertSame('Asia/Colombo', $config['mail']['timezone']);
    }

    public function test_an_empty_font_value_turns_the_font_off(): void
    {
        $this->assertSame('', $this->config(['ORGANIZATION_MAIL_FONT_URL' => ''])['mail']['font_url']);
    }

    public function test_empty_footer_link_values_stay_empty_so_the_links_are_hidden(): void
    {
        $config = $this->config([
            'ORGANIZATION_HELP_URL' => '',
            'ORGANIZATION_PRIVACY_URL' => '',
            'ORGANIZATION_TERMS_URL' => '',
        ]);

        $this->assertEmpty($config['mail']['help_url']);
        $this->assertEmpty($config['mail']['privacy_url']);
        $this->assertEmpty($config['mail']['terms_url']);
    }

    // --- Logo: explicit value ---

    public function test_an_explicit_https_logo_url_is_used(): void
    {
        $config = $this->config(['ORGANIZATION_MAIL_LOGO_URL' => 'https://cdn.example.com/logo.png']);

        $this->assertSame('https://cdn.example.com/logo.png', $config['mail']['logo_url']);
    }

    public function test_an_explicit_logo_url_wins_over_an_unsuitable_dashboard_url(): void
    {
        $config = $this->config([
            'ORGANIZATION_DASHBOARD_URL' => 'http://localhost:3000',
            'ORGANIZATION_MAIL_LOGO_URL' => 'https://cdn.example.com/logo.png',
        ]);

        $this->assertSame('https://cdn.example.com/logo.png', $config['mail']['logo_url']);
    }

    public static function invalidExplicitLogoUrls(): array
    {
        return [
            'http' => ['http://cdn.example.com/logo.png'],
            'relative' => ['/logo.png'],
            'bare file name' => ['logo.png'],
            'javascript' => ['javascript:alert(1)'],
            'malformed' => ['https://'],
            'words' => ['not a url'],
        ];
    }

    #[DataProvider('invalidExplicitLogoUrls')]
    public function test_an_invalid_explicit_logo_url_gives_null_even_with_a_usable_dashboard_url(string $logo): void
    {
        $config = $this->config([
            'ORGANIZATION_DASHBOARD_URL' => 'https://dashboard.example.com',
            'ORGANIZATION_MAIL_LOGO_URL' => $logo,
        ]);

        $this->assertNull($config['mail']['logo_url']);
    }

    // --- Logo: dashboard fallback ---

    public static function blankLogoValues(): array
    {
        return [
            'not set at all' => [null],
            'empty, as in .env.example' => [''],
            'spaces only' => ['   '],
        ];
    }

    #[DataProvider('blankLogoValues')]
    public function test_a_blank_logo_value_falls_back_to_the_public_https_dashboard_logo(?string $logo): void
    {
        $config = $this->config([
            'ORGANIZATION_DASHBOARD_URL' => 'https://dashboard.example.com',
            'ORGANIZATION_MAIL_LOGO_URL' => $logo,
        ]);

        $this->assertSame('https://dashboard.example.com/logo.png', $config['mail']['logo_url']);
    }

    public function test_the_fallback_logo_ignores_a_trailing_slash_on_the_dashboard_url(): void
    {
        $config = $this->config(['ORGANIZATION_DASHBOARD_URL' => 'https://dashboard.example.com/']);

        $this->assertSame('https://dashboard.example.com/logo.png', $config['mail']['logo_url']);
    }

    public static function unsuitableDashboardUrls(): array
    {
        return [
            'not set' => [null],
            'empty' => [''],
            'spaces only' => ['   '],
            'http' => ['http://dashboard.example.com'],
            'the .env.example value' => ['http://localhost:3000'],
            'https localhost' => ['https://localhost:3000'],
            'localhost subdomain' => ['https://app.localhost'],
            'single-label host' => ['https://dashboard'],
            'loopback IP' => ['https://127.0.0.1'],
            'private IP' => ['https://192.168.1.5'],
        ];
    }

    #[DataProvider('unsuitableDashboardUrls')]
    public function test_an_unsuitable_dashboard_url_gives_no_logo_and_never_a_relative_path(?string $dashboardUrl): void
    {
        $config = $this->config([
            'ORGANIZATION_DASHBOARD_URL' => $dashboardUrl,
            'ORGANIZATION_MAIL_LOGO_URL' => '',
        ]);

        $this->assertNull($config['mail']['logo_url']);
    }

    public function test_the_dashboard_url_setting_itself_is_not_changed(): void
    {
        $this->assertSame('http://localhost:3000', $this->config(['ORGANIZATION_DASHBOARD_URL' => 'http://localhost:3000'])['dashboard']['url']);
        $this->assertNull($this->config(['ORGANIZATION_DASHBOARD_URL' => null])['dashboard']['url']);
    }

    // --- Store URLs ---

    public function test_the_default_store_urls_are_exactly_the_existing_ones(): void
    {
        $config = $this->config();

        $this->assertSame(self::APP_STORE, $config['mail']['app_store_url']);
        $this->assertSame(self::PLAY_STORE, $config['mail']['play_store_url']);
    }

    public function test_the_invitation_page_keys_use_the_same_store_urls(): void
    {
        $config = $this->config();

        $this->assertSame(self::APP_STORE, $config['invitation']['ios_store_url']);
        $this->assertSame(self::PLAY_STORE, $config['invitation']['android_store_url']);
        $this->assertSame($config['mail']['app_store_url'], $config['invitation']['ios_store_url']);
        $this->assertSame($config['mail']['play_store_url'], $config['invitation']['android_store_url']);
    }

    public function test_empty_store_values_keep_the_defaults(): void
    {
        $config = $this->config(['PIVOT_APP_STORE_URL' => '', 'PIVOT_PLAY_STORE_URL' => '']);

        $this->assertSame(self::APP_STORE, $config['mail']['app_store_url']);
        $this->assertSame(self::PLAY_STORE, $config['mail']['play_store_url']);
        $this->assertSame(self::APP_STORE, $config['invitation']['ios_store_url']);
        $this->assertSame(self::PLAY_STORE, $config['invitation']['android_store_url']);
    }

    public function test_valid_https_store_overrides_apply_everywhere(): void
    {
        $config = $this->config([
            'PIVOT_APP_STORE_URL' => 'https://apps.apple.com/app/1111',
            'PIVOT_PLAY_STORE_URL' => 'https://play.google.com/store/apps/details?id=other.app',
        ]);

        $this->assertSame('https://apps.apple.com/app/1111', $config['mail']['app_store_url']);
        $this->assertSame('https://play.google.com/store/apps/details?id=other.app', $config['mail']['play_store_url']);
        $this->assertSame('https://apps.apple.com/app/1111', $config['invitation']['ios_store_url']);
        $this->assertSame('https://play.google.com/store/apps/details?id=other.app', $config['invitation']['android_store_url']);
    }

    public static function invalidStoreOverrides(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'http' => ['http://apps.apple.com/app/1111'],
            'relative' => ['/store'],
            'words' => ['not a url'],
        ];
    }

    #[DataProvider('invalidStoreOverrides')]
    public function test_an_invalid_store_override_hides_that_link_and_does_not_fall_back(string $value): void
    {
        $config = $this->config(['PIVOT_APP_STORE_URL' => $value, 'PIVOT_PLAY_STORE_URL' => $value]);

        $this->assertNull($config['mail']['app_store_url']);
        $this->assertNull($config['mail']['play_store_url']);
        $this->assertNull($config['invitation']['ios_store_url']);
        $this->assertNull($config['invitation']['android_store_url']);
    }

    // --- Reset code settings ---

    public function test_the_reset_code_defaults_when_nothing_is_set(): void
    {
        $dashboard = $this->config()['dashboard'];

        $this->assertSame(10, $dashboard['reset_code_ttl_minutes']);
        $this->assertSame(5, $dashboard['reset_code_max_attempts']);
        $this->assertSame(60, $dashboard['reset_code_resend_seconds']);
        $this->assertFalse($dashboard['reset_code_allow_log_mailer']);
    }

    public static function blankValues(): array
    {
        return [
            'empty' => [''],
            'spaces only' => ['   '],
            'a tab' => ["\t"],
        ];
    }

    #[DataProvider('blankValues')]
    public function test_blank_reset_code_settings_keep_the_defaults_and_never_become_zero(string $blank): void
    {
        $dashboard = $this->config([
            'ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES' => $blank,
            'ORGANIZATION_DASHBOARD_RESET_CODE_MAX_ATTEMPTS' => $blank,
            'ORGANIZATION_DASHBOARD_RESET_CODE_RESEND_SECONDS' => $blank,
        ])['dashboard'];

        $this->assertSame(10, $dashboard['reset_code_ttl_minutes']);
        $this->assertSame(5, $dashboard['reset_code_max_attempts']);
        $this->assertSame(60, $dashboard['reset_code_resend_seconds']);
    }

    public static function unusableNumbers(): array
    {
        return [
            'words' => ['abc'],
            'a decimal' => ['1.5'],
            'negative' => ['-5'],
            'mixed' => ['10 minutes'],
        ];
    }

    #[DataProvider('unusableNumbers')]
    public function test_a_value_that_is_not_a_whole_number_keeps_the_default(string $value): void
    {
        $dashboard = $this->config([
            'ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES' => $value,
            'ORGANIZATION_DASHBOARD_RESET_CODE_MAX_ATTEMPTS' => $value,
            'ORGANIZATION_DASHBOARD_RESET_CODE_RESEND_SECONDS' => $value,
        ])['dashboard'];

        $this->assertSame(10, $dashboard['reset_code_ttl_minutes']);
        $this->assertSame(5, $dashboard['reset_code_max_attempts']);
        $this->assertSame(60, $dashboard['reset_code_resend_seconds']);
    }

    public function test_valid_explicit_reset_code_settings_are_kept(): void
    {
        $dashboard = $this->config([
            'ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES' => '15',
            'ORGANIZATION_DASHBOARD_RESET_CODE_MAX_ATTEMPTS' => ' 3 ',
            'ORGANIZATION_DASHBOARD_RESET_CODE_RESEND_SECONDS' => '120',
        ])['dashboard'];

        $this->assertSame(15, $dashboard['reset_code_ttl_minutes']);
        $this->assertSame(3, $dashboard['reset_code_max_attempts']);
        $this->assertSame(120, $dashboard['reset_code_resend_seconds']);
    }

    public function test_the_minimums_are_one_for_lifetime_and_attempts_and_zero_for_the_wait(): void
    {
        $zero = $this->config([
            'ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES' => '0',
            'ORGANIZATION_DASHBOARD_RESET_CODE_MAX_ATTEMPTS' => '0',
            'ORGANIZATION_DASHBOARD_RESET_CODE_RESEND_SECONDS' => '0',
        ])['dashboard'];

        $this->assertSame(10, $zero['reset_code_ttl_minutes']);
        $this->assertSame(5, $zero['reset_code_max_attempts']);
        $this->assertSame(0, $zero['reset_code_resend_seconds']);
    }

    public function test_the_log_mailer_opt_in_is_off_unless_explicitly_enabled(): void
    {
        foreach ([null, '', '   ', 'false', '0', 'no', 'off', 'maybe'] as $value) {
            $this->assertFalse($this->config(['ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER' => $value])['dashboard']['reset_code_allow_log_mailer'], var_export($value, true));
        }

        foreach (['true', '1', 'yes', 'on'] as $value) {
            $this->assertTrue($this->config(['ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER' => $value])['dashboard']['reset_code_allow_log_mailer'], $value);
        }
    }

    public function test_the_other_dashboard_settings_are_not_changed(): void
    {
        $dashboard = $this->config(['ORGANIZATION_DASHBOARD_URL' => 'https://dashboard.example.com'])['dashboard'];

        $this->assertSame('https://dashboard.example.com', $dashboard['url']);
        $this->assertSame(720, $dashboard['token_ttl_minutes']);
    }

    public function test_one_invalid_store_override_does_not_affect_the_other_link(): void
    {
        $config = $this->config(['PIVOT_APP_STORE_URL' => 'javascript:alert(1)']);

        $this->assertNull($config['mail']['app_store_url']);
        $this->assertSame(self::PLAY_STORE, $config['mail']['play_store_url']);
    }
}
