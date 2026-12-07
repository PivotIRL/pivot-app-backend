<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;

/**
 * The exact database the reset-code concurrency test may use. Plain PHPUnit test case on plain
 * configuration arrays: no application, no database, no connection of any kind.
 */
class OrganizationScratchDatabaseWhitelistTest extends TestCase
{
    /** @return array<string, mixed> */
    private function scratch(array $overrides = []): array
    {
        return array_replace([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '55432',
            'database' => 'pivot_scratch',
            'username' => 'someone',
            'password' => 'secret-that-must-never-be-printed',
            'url' => null,
        ], $overrides);
    }

    public function test_the_exact_scratch_configuration_is_accepted(): void
    {
        $this->assertSame([], ScratchDatabaseWhitelist::violations($this->scratch()));
        $this->assertTrue(ScratchDatabaseWhitelist::isAllowed($this->scratch()));

        ScratchDatabaseWhitelist::assertAllowed($this->scratch());
    }

    public function test_the_port_may_be_an_integer_or_a_string(): void
    {
        $this->assertTrue(ScratchDatabaseWhitelist::isAllowed($this->scratch(['port' => 55432])));
        $this->assertTrue(ScratchDatabaseWhitelist::isAllowed($this->scratch(['port' => '55432'])));
    }

    public function test_the_constants_are_the_exact_scratch_values(): void
    {
        $this->assertSame('pgsql', ScratchDatabaseWhitelist::DRIVER);
        $this->assertSame('127.0.0.1', ScratchDatabaseWhitelist::HOST);
        $this->assertSame('55432', ScratchDatabaseWhitelist::PORT);
        $this->assertSame('pivot_scratch', ScratchDatabaseWhitelist::DATABASE);
    }

    public static function refusedDrivers(): array
    {
        return array_map(fn ($value) => [$value], ['mysql', 'mariadb', 'sqlite', 'sqlsrv', 'postgres', 'postgresql', 'PGSQL', ' pgsql', 'pgsql ', '', null, 0, false, ['pgsql']]);
    }

    #[DataProvider('refusedDrivers')]
    public function test_every_other_driver_is_refused(mixed $driver): void
    {
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['driver' => $driver])));
    }

    public static function refusedHosts(): array
    {
        return array_map(fn ($value) => [$value], [
            'localhost', 'LOCALHOST', '::1', '[::1]', '127.0.0.2', '127.0.0.1.', ' 127.0.0.1', '127.0.0.1 ', '0.0.0.0',
            '10.0.0.5', '192.168.1.5', 'db.example.com', 'pivot.example.com', '', null, 127, ['127.0.0.1'],
        ]);
    }

    #[DataProvider('refusedHosts')]
    public function test_every_other_host_is_refused(mixed $host): void
    {
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['host' => $host])));
    }

    public static function refusedPorts(): array
    {
        return array_map(fn ($value) => [$value], [
            5432, '5432', 5433, '5433', 55433, '55433', 55431, '55431', 5543, 554320, 3306, 6432, 1, 0, '0', '',
            ' 55432', '55432 ', '055432', '55432.0', '55432abc', 55432.5, null, true, false, ['55432'],
        ]);
    }

    #[DataProvider('refusedPorts')]
    public function test_every_other_port_missing_or_blank_port_is_refused(mixed $port): void
    {
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['port' => $port])));
    }

    public function test_a_missing_port_key_is_refused(): void
    {
        $config = $this->scratch();
        unset($config['port']);

        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($config));
    }

    public static function refusedDatabases(): array
    {
        return array_map(fn ($value) => [$value], [
            'pivot', 'pivot_app', 'pivot_test', 'pivot_app_test', 'pivot_testing', 'pivot_scratch2', 'pivot_scratch_2',
            'pivot_scratch_test', 'pivot_staging_test', 'anything_scratch', 'scratch', 'PIVOT_SCRATCH', 'Pivot_Scratch',
            ' pivot_scratch', 'pivot_scratch ', 'pivot-scratch', 'laravel', 'postgres', 'staging', 'production', '', null, 0, ['pivot_scratch'],
        ]);
    }

    #[DataProvider('refusedDatabases')]
    public function test_every_other_database_name_is_refused(mixed $database): void
    {
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['database' => $database])));
    }

    public function test_a_missing_driver_host_or_database_key_is_refused(): void
    {
        foreach (['driver', 'host', 'database'] as $key) {
            $config = $this->scratch();
            unset($config[$key]);

            $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($config), $key);
        }
    }

    public function test_an_empty_configuration_is_refused_for_every_value(): void
    {
        $this->assertCount(4, ScratchDatabaseWhitelist::violations([]));
    }

    public function test_the_phpunit_xml_default_database_is_refused(): void
    {
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['host' => '127.0.0.1', 'port' => '5432', 'database' => 'pivot'])));
    }

    public function test_a_connection_url_is_refused_because_it_can_override_everything_else(): void
    {
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['url' => 'pgsql://user:pass@db.example.com:5432/pivot_app'])));
    }

    public function test_read_and_write_blocks_are_refused_because_they_can_use_other_servers(): void
    {
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['read' => ['host' => ['db.example.com']]])));
        $this->assertFalse(ScratchDatabaseWhitelist::isAllowed($this->scratch(['write' => ['host' => ['db.example.com']]])));
    }

    public function test_an_empty_url_or_read_write_block_is_not_a_problem(): void
    {
        $this->assertTrue(ScratchDatabaseWhitelist::isAllowed($this->scratch(['url' => '', 'read' => [], 'write' => []])));
    }

    public function test_one_wrong_value_is_enough_and_each_wrong_value_is_reported(): void
    {
        $reasons = ScratchDatabaseWhitelist::violations($this->scratch(['host' => 'localhost', 'port' => '5432', 'database' => 'pivot_app', 'driver' => 'mysql']));

        $this->assertCount(4, $reasons);
        $this->assertStringContainsString('driver', $reasons[0]);
        $this->assertStringContainsString('host', $reasons[1]);
        $this->assertStringContainsString('port', $reasons[2]);
        $this->assertStringContainsString('database', $reasons[3]);
    }

    public function test_the_refusal_is_a_clear_exception_naming_the_wrong_values(): void
    {
        try {
            ScratchDatabaseWhitelist::assertAllowed($this->scratch(['host' => 'localhost', 'port' => '5432', 'database' => 'pivot_app']));
            $this->fail('A non-scratch database must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('127.0.0.1:55432', $e->getMessage());
            $this->assertStringContainsString('pivot_scratch', $e->getMessage());
            $this->assertStringContainsString('"localhost"', $e->getMessage());
            $this->assertStringContainsString('"5432"', $e->getMessage());
            $this->assertStringContainsString('"pivot_app"', $e->getMessage());
        }
    }

    public function test_the_refusal_never_prints_the_password_or_username(): void
    {
        try {
            ScratchDatabaseWhitelist::assertAllowed($this->scratch(['database' => 'pivot_app']));
            $this->fail('A non-scratch database must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('secret-that-must-never-be-printed', $e->getMessage());
            $this->assertStringNotContainsString('someone', $e->getMessage());
        }
    }

    public function test_assert_allowed_throws_for_every_refused_example_from_the_requirement(): void
    {
        $examples = [
            ['host' => 'localhost'], ['host' => '::1'], ['host' => 'db.example.com'],
            ['port' => '5432'], ['port' => '5433'], ['port' => '55433'], ['port' => null], ['port' => ''],
            ['database' => 'pivot'], ['database' => 'pivot_app'], ['database' => 'pivot_test'], ['database' => 'pivot_app_test'],
            ['driver' => 'sqlite'], ['driver' => 'mysql'],
        ];

        foreach ($examples as $override) {
            try {
                ScratchDatabaseWhitelist::assertAllowed($this->scratch($override));
                $this->fail('Should have been refused: '.json_encode($override));
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
