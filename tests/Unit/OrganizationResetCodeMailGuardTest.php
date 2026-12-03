<?php

namespace Tests\Unit;

use App\Organization\Support\ResetCodeMailGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which mailers may carry password reset codes. Plain PHPUnit test case: no application and no database.
 *
 * Production and staging always refuse the log and array mailers, even with the opt-in on. Everywhere else
 * they are refused unless the explicit opt-in is on.
 */
class OrganizationResetCodeMailGuardTest extends TestCase
{
    /**
     * Mirrors config/mail.php: real transports, log, array, and a failover chain that ends in log.
     *
     * @return array<string, array<string, mixed>>
     */
    private function mailers(): array
    {
        return [
            'smtp' => ['transport' => 'smtp'],
            'ses' => ['transport' => 'ses'],
            'postmark' => ['transport' => 'postmark'],
            'resend' => ['transport' => 'resend'],
            'sendmail' => ['transport' => 'sendmail'],
            'log' => ['transport' => 'log'],
            'array' => ['transport' => 'array'],
            'failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']],
            'safe_failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'ses']],
            'roundrobin' => ['transport' => 'roundrobin', 'mailers' => ['ses', 'postmark']],
            'unsafe_roundrobin' => ['transport' => 'roundrobin', 'mailers' => ['ses', 'array']],
            'nested' => ['transport' => 'failover', 'mailers' => ['safe_failover', 'unsafe_roundrobin']],
            'loop_a' => ['transport' => 'failover', 'mailers' => ['loop_b']],
            'loop_b' => ['transport' => 'failover', 'mailers' => ['loop_a']],
            'empty_chain' => ['transport' => 'failover', 'mailers' => []],
            'non_array_chain' => ['transport' => 'failover', 'mailers' => 'smtp'],
            'non_string_transport' => ['transport' => ['smtp']],
            'no_transport' => [],
        ];
    }

    private function guard(string $environment, bool $optIn, ?string $mailer): ResetCodeMailGuard
    {
        return new ResetCodeMailGuard($environment, $optIn, $mailer, $this->mailers());
    }

    private static function wrap(array $values): array
    {
        return array_map(fn ($value) => [$value], $values);
    }

    public static function protectedEnvironments(): array
    {
        return self::wrap(['production', 'staging', 'Production', 'STAGING', ' production ', "staging\n"]);
    }

    public static function otherEnvironments(): array
    {
        return self::wrap(['local', 'testing', 'qa', 'development', '']);
    }

    public static function realMailers(): array
    {
        return self::wrap(['smtp', 'ses', 'postmark', 'resend', 'sendmail', 'safe_failover', 'roundrobin']);
    }

    public static function logOrArrayMailers(): array
    {
        return self::wrap(['log', 'array', 'failover', 'unsafe_roundrobin', 'nested']);
    }

    public static function mailersThatCannotBeShownToBeSafe(): array
    {
        return self::wrap([null, 'does_not_exist', 'no_transport', 'non_string_transport', 'empty_chain', 'non_array_chain', 'loop_a', 'loop_b']);
    }

    // --- Production and staging: the opt-in never helps ---

    #[DataProvider('protectedEnvironments')]
    public function test_production_and_staging_refuse_log_and_array_mailers_with_the_opt_in_off(string $environment): void
    {
        foreach (['log', 'array'] as $mailer) {
            $this->assertFalse($this->guard($environment, false, $mailer)->allows(), "{$environment} / {$mailer}");
        }
    }

    #[DataProvider('protectedEnvironments')]
    public function test_production_and_staging_refuse_log_and_array_mailers_even_with_the_opt_in_on(string $environment): void
    {
        foreach (['log', 'array'] as $mailer) {
            $this->assertFalse($this->guard($environment, true, $mailer)->allows(), "{$environment} / {$mailer}");
        }
    }

    #[DataProvider('protectedEnvironments')]
    public function test_production_and_staging_refuse_unsafe_members_of_a_chain_even_with_the_opt_in_on(string $environment): void
    {
        foreach (['failover', 'unsafe_roundrobin', 'nested'] as $mailer) {
            $this->assertFalse($this->guard($environment, true, $mailer)->allows(), "{$environment} / {$mailer}");
        }
    }

    #[DataProvider('logOrArrayMailers')]
    public function test_every_log_or_array_mailer_is_refused_in_production_and_staging_whatever_the_opt_in(string $mailer): void
    {
        foreach (['production', 'staging'] as $environment) {
            $this->assertFalse($this->guard($environment, false, $mailer)->allows(), "{$environment} / {$mailer} / off");
            $this->assertFalse($this->guard($environment, true, $mailer)->allows(), "{$environment} / {$mailer} / on");
        }
    }

    // --- Other environments: the existing opt-in behaviour ---

    #[DataProvider('otherEnvironments')]
    public function test_other_environments_refuse_log_and_array_mailers_with_the_opt_in_off(string $environment): void
    {
        foreach (['log', 'array'] as $mailer) {
            $this->assertFalse($this->guard($environment, false, $mailer)->allows(), "{$environment} / {$mailer}");
        }
    }

    #[DataProvider('otherEnvironments')]
    public function test_other_environments_accept_log_and_array_mailers_only_with_the_opt_in_on(string $environment): void
    {
        foreach (['log', 'array'] as $mailer) {
            $this->assertTrue($this->guard($environment, true, $mailer)->allows(), "{$environment} / {$mailer}");
        }
    }

    #[DataProvider('otherEnvironments')]
    public function test_other_environments_refuse_chains_with_an_unsafe_member_unless_opted_in(string $environment): void
    {
        foreach (['failover', 'unsafe_roundrobin', 'nested'] as $mailer) {
            $this->assertFalse($this->guard($environment, false, $mailer)->allows(), "{$environment} / {$mailer} / off");
            $this->assertTrue($this->guard($environment, true, $mailer)->allows(), "{$environment} / {$mailer} / on");
        }
    }

    // --- Real mailers and unresolvable ones, in every environment ---

    #[DataProvider('realMailers')]
    public function test_real_mailers_are_allowed_in_every_environment_with_or_without_the_opt_in(string $mailer): void
    {
        foreach (['production', 'staging', 'local', 'testing', 'qa'] as $environment) {
            $this->assertTrue($this->guard($environment, false, $mailer)->allows(), "{$environment} / {$mailer} / off");
            $this->assertTrue($this->guard($environment, true, $mailer)->allows(), "{$environment} / {$mailer} / on");
        }
    }

    #[DataProvider('mailersThatCannotBeShownToBeSafe')]
    public function test_unknown_empty_looping_and_non_string_mailers_are_refused_everywhere_even_with_the_opt_in(?string $mailer): void
    {
        foreach (['production', 'staging', 'local', 'testing', 'qa'] as $environment) {
            $this->assertFalse($this->guard($environment, false, $mailer)->allows(), "{$environment} / off");
            $this->assertFalse($this->guard($environment, true, $mailer)->allows(), "{$environment} / on");
        }
    }

    public function test_an_unresolvable_member_hides_nothing_in_any_environment(): void
    {
        $mailers = $this->mailers() + ['broken_chain' => ['transport' => 'failover', 'mailers' => ['smtp', 'missing']]];

        foreach (['production', 'local'] as $environment) {
            $this->assertFalse((new ResetCodeMailGuard($environment, true, 'broken_chain', $mailers))->allows(), $environment);
        }
    }

    public function test_the_failover_mailer_shipped_in_config_mail(): void
    {
        $config = require dirname(__DIR__, 2).'/config/mail.php';

        $this->assertContains('log', $config['mailers']['failover']['mailers']);

        $this->assertFalse((new ResetCodeMailGuard('production', true, 'failover', $config['mailers']))->allows());
        $this->assertFalse((new ResetCodeMailGuard('staging', true, 'failover', $config['mailers']))->allows());
        $this->assertFalse((new ResetCodeMailGuard('local', false, 'failover', $config['mailers']))->allows());
        $this->assertTrue((new ResetCodeMailGuard('local', true, 'failover', $config['mailers']))->allows());
    }
}
