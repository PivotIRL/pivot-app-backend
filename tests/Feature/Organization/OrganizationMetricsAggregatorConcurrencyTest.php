<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDailyMetric;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationMetricsAggregatorConcurrencyTest extends TestCase
{
    use BuildsOrganizationActors;

    private const WORKERS = 2;

    /** @var list<string> */
    private array $organizationIds = [];

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $connection = (string) config('database.default');

        try {
            ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));
        } catch (RuntimeException $e) {
            $this->fail('Refusing to run: '.$e->getMessage().' Nothing was migrated, written or deleted.');
        }

        $this->artisan('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        if ($this->organizationIds !== []) {
            DB::table('focus_session_logs')->whereIn('user_id', $this->userIds)->delete();
            Organization::withTrashed()->whereIn('id', $this->organizationIds)->forceDelete();
            User::query()->whereIn('id', $this->userIds)->delete();
        }

        parent::tearDown();
    }

    public function test_parallel_aggregation_keeps_metric_and_participant_versions_consistent(): void
    {
        $organization = Organization::factory()->create();
        $this->organizationIds[] = $organization->id;
        $day = now()->utc()->subDay()->startOfDay();
        $this->seedFocusContributors($organization, $day, 20);

        $aggregator = app(\App\Organization\Services\OrganizationMetricsAggregator::class);
        $aggregator->aggregateOrganizationForDate($organization, $day);
        $versions = $this->runInParallel($organization->id, $day->toDateString());

        $metric = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', $day->toDateString())
            ->sole();
        $participants = DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', $day->toDateString())
            ->get();

        $this->assertCount(self::WORKERS, $versions);
        $this->assertContains($metric->report_version, $versions);
        $this->assertNotEmpty($participants);
        $this->assertSame(
            0,
            $participants->where('report_version', '!=', $metric->report_version)->count(),
            'Participant rows must belong to the committed daily metric version.',
        );
        $this->assertSame(
            20,
            $participants
                ->where('metric_key', 'focus_minutes')
                ->unique('member_fingerprint')
                ->count(),
        );
    }

    /**
     * @return list<string>
     */
    private function runInParallel(string $organizationId, string $date): array
    {
        $startAt = (string) (microtime(true) + 6);
        $processes = [];

        for ($i = 0; $i < self::WORKERS; $i++) {
            $process = new Process(
                [
                    PHP_BINARY,
                    base_path('tests/Feature/Organization/Support/aggregate_worker.php'),
                    $organizationId,
                    $date,
                    $startAt,
                ],
                base_path(),
                $this->databaseEnvironment(),
                null,
                60,
            );
            $process->start();
            $processes[] = $process;
        }

        $versions = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $versions[] = trim($process->getOutput());
        }

        return $versions;
    }

    /**
     * @return array<string, string>
     */
    private function databaseEnvironment(): array
    {
        $connection = config('database.default');
        $config = config("database.connections.{$connection}");

        return [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => (string) $connection,
            'DB_HOST' => (string) $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => (string) $config['database'],
            'DB_USERNAME' => (string) $config['username'],
            'DB_PASSWORD' => (string) $config['password'],
            'DB_URL' => '',
            'DB_SOCKET' => '',
            'DB_CHARSET' => (string) $config['charset'],
            'DB_COLLATION' => '',
            'DB_SSLMODE' => (string) $config['sslmode'],
            'DB_FOREIGN_KEYS' => 'true',
        ];
    }

    private function seedFocusContributors(Organization $organization, \Illuminate\Support\Carbon $day, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $member = $this->makeMember($organization);
            $this->userIds[] = $member->id;
            $at = $day->copy()->addHours(8);

            DB::table('focus_session_logs')->insert([
                'user_id' => $member->id,
                'started_at' => $at,
                'duration_minutes' => 30,
                'completed' => true,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }
}
