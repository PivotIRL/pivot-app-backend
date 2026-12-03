<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationDashboardResetCode;
use App\Organization\Repositories\Contracts\OrganizationDashboardResetCodeRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

/**
 * Parallel requests cannot pass the attempt limit, issue two codes, or reset a password twice.
 *
 * Each action runs in its own PHP process with its own database connection, all released at the same
 * moment. Data must be committed for the workers to see it, so this test does not use RefreshDatabase and
 * removes its own rows afterwards. It needs a real PostgreSQL connection (a SQLite :memory: database is not
 * shared between processes), so it is run against the isolated scratch database only.
 */
class OrganizationDashboardResetCodeConcurrencyTest extends TestCase
{
    private const WORKERS = 8;

    private const CODE = '482916';

    private const NEW_PASSWORD = 'Another-Pass-456!';

    /** @var list<int> */
    private array $accountIds = [];

    /** @var list<int> */
    private array $userIds = [];

    private bool $databaseVerified = false;

    protected function setUp(): void
    {
        // Booting the application does not open a database connection, so this check runs before
        // anything is migrated, written or deleted.
        parent::setUp();

        $this->refuseUnlessScratchDatabase();
        $this->databaseVerified = true;

        $this->artisan('migrate', ['--force' => true]);
    }

    /**
     * phpunit.xml points the default connection at the real "pivot" database, and this test commits rows
     * and runs migrations. It therefore runs only against the isolated scratch server, and every value must
     * match exactly (see ScratchDatabaseWhitelist). Otherwise nothing is migrated, written or deleted.
     */
    private function refuseUnlessScratchDatabase(): void
    {
        $connection = (string) config('database.default');

        try {
            ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));
        } catch (RuntimeException $e) {
            $this->fail('Refusing to run: '.$e->getMessage().' Nothing was migrated, written or deleted.');
        }
    }

    protected function tearDown(): void
    {
        // Nothing was created, so nothing may be deleted: skip every query when the check did not pass.
        if (! $this->databaseVerified) {
            parent::tearDown();

            return;
        }

        DB::table('organization_audit_logs')
            ->where('target_type', 'organization_dashboard_account')
            ->whereIn('target_id', array_map('strval', $this->accountIds))
            ->delete();
        OrganizationDashboardAccount::query()->whereIn('id', $this->accountIds)->delete();
        User::query()->whereIn('id', $this->userIds)->delete();

        parent::tearDown();
    }

    public function test_parallel_wrong_guesses_lock_the_code_once_and_the_right_code_then_fails(): void
    {
        $account = $this->accountWithCode();

        $results = $this->runInParallel(array_fill(0, self::WORKERS, ['confirm', $account->email, '000000']));

        $this->assertSame(self::WORKERS, $results['INVALID'] ?? 0, json_encode($results));
        $this->assertNull(OrganizationDashboardResetCode::query()->where('account_id', $account->id)->first());
        $this->assertSame(1, $this->auditCount($account, AuditAction::DASHBOARD_RESET_CODE_LOCKED));

        $after = $this->runInParallel([['confirm', $account->email, self::CODE]]);

        $this->assertSame(1, $after['INVALID'] ?? 0, json_encode($after));
        $this->assertTrue(Hash::check('Dashboard-Pass-123!', $account->fresh()->password));
    }

    public function test_parallel_correct_confirms_reset_the_password_only_once(): void
    {
        $account = $this->accountWithCode();

        $results = $this->runInParallel(array_fill(0, self::WORKERS, ['confirm', $account->email, self::CODE]));

        $this->assertSame(1, $results['OK'] ?? 0, json_encode($results));
        $this->assertSame(self::WORKERS - 1, $results['INVALID'] ?? 0, json_encode($results));
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->fresh()->password));
        $this->assertNull(OrganizationDashboardResetCode::query()->where('account_id', $account->id)->first());
        $this->assertSame(1, $this->auditCount($account, AuditAction::DASHBOARD_PASSWORD_RESET));
    }

    public function test_parallel_requests_issue_one_code(): void
    {
        $account = $this->account();

        $results = $this->runInParallel(array_fill(0, self::WORKERS, ['issue', (string) $account->id]));

        $this->assertSame(1, $results['ISSUED'] ?? 0, json_encode($results));
        $this->assertSame(self::WORKERS - 1, $results['SKIPPED'] ?? 0, json_encode($results));
        $this->assertSame(1, OrganizationDashboardResetCode::query()->where('account_id', $account->id)->count());
    }

    public function test_confirms_racing_a_new_issue_never_leave_two_codes(): void
    {
        $account = $this->accountWithCode(createdMinutesAgo: 2);

        $jobs = [];
        foreach (range(1, 4) as $ignored) {
            $jobs[] = ['issue', (string) $account->id];
            $jobs[] = ['confirm', $account->email, '000000'];
        }

        $results = $this->runInParallel($jobs);

        $this->assertSame(1, $results['ISSUED'] ?? 0, json_encode($results));
        $this->assertLessThanOrEqual(1, OrganizationDashboardResetCode::query()->where('account_id', $account->id)->count());
    }

    /**
     * @param  list<list<string>>  $jobs  ['confirm', email, code] or ['issue', accountId]
     * @return array<string, int> Count per printed result.
     */
    private function runInParallel(array $jobs): array
    {
        $startAt = (string) (microtime(true) + 6);
        $processes = [];

        foreach ($jobs as $job) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Feature/Organization/Support/reset_code_worker.php'), ...$job, $startAt],
                base_path(),
                $this->databaseEnvironment(),
                null,
                60,
            );
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $results[] = trim($process->getOutput());
        }

        return array_count_values($results);
    }

    // Workers must use the same database as this test process.
    private function databaseEnvironment(): array
    {
        $connection = config('database.default');
        $config = config("database.connections.{$connection}");

        return [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => $connection,
            'DB_HOST' => (string) $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => (string) $config['database'],
            'DB_USERNAME' => (string) $config['username'],
            'DB_PASSWORD' => (string) $config['password'],
        ];
    }

    private function account(): OrganizationDashboardAccount
    {
        $user = User::create(['name' => 'Worker', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $this->userIds[] = $user->id;

        $account = new OrganizationDashboardAccount;
        $account->forceFill([
            'user_id' => $user->id,
            'email' => strtolower($user->email),
            'password' => 'Dashboard-Pass-123!',
            'password_set_at' => now(),
        ])->save();
        $this->accountIds[] = $account->id;

        return $account;
    }

    /** An account with a known code, so workers can guess right or wrong. */
    private function accountWithCode(int $createdMinutesAgo = 0): OrganizationDashboardAccount
    {
        $account = $this->account();

        app(OrganizationDashboardResetCodeRepositoryInterface::class)->replace(
            $account->id,
            OrganizationDashboardResetCode::hashFor($account->id, self::CODE),
            now()->addMinutes(10),
            now()->subMinutes($createdMinutesAgo),
        );

        return $account;
    }

    private function auditCount(OrganizationDashboardAccount $account, AuditAction $action): int
    {
        return OrganizationAuditLog::query()
            ->where('action', $action->value)
            ->where('target_type', 'organization_dashboard_account')
            ->where('target_id', (string) $account->id)
            ->count();
    }
}
