<?php

namespace Tests\Feature;

use App\Models\AppDownload;
use App\Services\AppStoreConnectService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Runs only against a throwaway PostgreSQL database named "ios_downloads_test".
 * It creates and drops the app_downloads table there and runs no other migration.
 * Apple is replaced by a mock.
 */
class AppDownloadsTest extends TestCase
{
    private const DATABASE = 'ios_downloads_test';

    private const APP = '6760004980';

    private bool $createdTable = false;

    /** @var list<string> Dates the command asked Apple for. */
    private array $requested = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Checked before anything touches a database, so other databases are never changed.
        if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== self::DATABASE) {
            $this->markTestSkipped('Needs the throwaway PostgreSQL database "'.self::DATABASE.'".');
        }
        $this->assertSame(self::DATABASE, DB::selectOne('select current_database() as name')->name);

        Schema::dropIfExists('app_downloads');
        (require database_path('migrations/2026_11_30_000001_create_app_downloads_table.php'))->up();
        $this->createdTable = true;

        Http::preventStrayRequests();
        // The app's log channel writes to the "logs" table, which this database does not have.
        Log::spy();
        config([
            'services.app_store_connect.app_id' => self::APP,
            'services.app_store_connect.vendor_number' => '99999999',
        ]);

        // 03:00 UTC on 1 December is still 30 November in Pacific Time.
        Carbon::setTestNow(Carbon::parse('2026-12-01 03:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        if ($this->createdTable) {
            Schema::dropIfExists('app_downloads');
        }

        parent::tearDown();
    }

    private static function report(int|string $units, string $type = '1F'): string
    {
        return "Apple Identifier\tProduct Type Identifier\tUnits\n".self::APP."\t{$type}\t{$units}\n";
    }

    /** @param callable(string): ?string $answer */
    private function fakeApple(callable $answer): MockInterface
    {
        return $this->mock(AppStoreConnectService::class, function (MockInterface $mock) use ($answer) {
            $mock->shouldReceive('token')->andReturn('test-token');
            $mock->shouldReceive('dailySalesReport')->andReturnUsing(function (string $date) use ($answer) {
                $this->requested[] = $date;

                return $answer($date);
            });
        });
    }

    /** @return array<string, string> date => downloads */
    private function stored(): array
    {
        return AppDownload::orderBy('date')->get()->pluck('downloads', 'date')->all();
    }

    private function fetch(array $options = []): int
    {
        return Artisan::call('downloads:fetch', $options);
    }

    public function test_by_default_it_reads_the_last_seven_pacific_days(): void
    {
        $this->fakeApple(fn () => self::report(2));

        $this->assertSame(0, $this->fetch());
        $this->assertSame(
            ['2026-11-29', '2026-11-28', '2026-11-27', '2026-11-26', '2026-11-25', '2026-11-24', '2026-11-23'],
            $this->requested
        );
        $this->assertCount(7, $this->stored());
        $this->assertSame('2.00', $this->stored()['2026-11-29']);
        $this->assertStringContainsString('Saved: 7. No report: 0. Failed: 0.', Artisan::output());
    }

    public function test_history_import_reads_180_different_days(): void
    {
        $this->fakeApple(fn () => self::report(1));

        $this->assertSame(0, $this->fetch(['--days' => '180']));
        $this->assertCount(180, array_unique($this->requested));
        $this->assertSame('2026-06-03', min($this->requested));
        $this->assertSame(180, AppDownload::count());
        $this->assertEquals(180, AppDownload::sum('downloads'));
    }

    public function test_running_again_updates_the_same_days_without_duplicates(): void
    {
        $units = 3;
        $this->fakeApple(function () use (&$units) {
            return self::report($units);
        });

        $this->fetch(['--days' => '2']);
        $this->fetch(['--days' => '2']);
        $this->assertSame(['2026-11-28' => '3.00', '2026-11-29' => '3.00'], $this->stored());

        $units = 5;
        $this->fetch(['--days' => '2']);
        $this->assertSame(['2026-11-28' => '5.00', '2026-11-29' => '5.00'], $this->stored());
    }

    public function test_a_day_without_a_report_is_not_invented_and_saved_data_is_kept(): void
    {
        AppDownload::create(['date' => '2026-11-29', 'downloads' => 9]);
        $this->fakeApple(fn () => null);

        $this->assertSame(0, $this->fetch(['--days' => '3']));
        $this->assertSame(['2026-11-29' => '9.00'], $this->stored());
        $this->assertStringContainsString('Saved: 0. No report: 3. Failed: 0.', Artisan::output());
    }

    public function test_a_report_without_downloads_for_our_app_is_saved_as_zero(): void
    {
        $this->fakeApple(fn () => self::report(50, '7F'));

        $this->fetch(['--days' => '1']);
        $this->assertSame(['2026-11-29' => '0.00'], $this->stored());
    }

    public function test_decimal_and_negative_totals_are_stored_exactly(): void
    {
        $this->fakeApple(fn (string $date) => self::report($date === '2026-11-29' ? '2.75' : '-1'));

        $this->fetch(['--days' => '2']);
        $this->assertSame(['2026-11-28' => '-1.00', '2026-11-29' => '2.75'], $this->stored());
    }

    public function test_one_failed_day_does_not_stop_the_others(): void
    {
        AppDownload::create(['date' => '2026-11-28', 'downloads' => 9]);
        $this->fakeApple(fn (string $date) => match ($date) {
            '2026-11-28' => throw new RuntimeException('App Store Connect returned HTTP 500.', 500),
            '2026-11-27' => "Wrong\tColumns\n",
            default => self::report(4),
        });

        $this->assertSame(1, $this->fetch(['--days' => '4']));
        $this->assertCount(4, $this->requested);
        $this->assertSame(
            ['2026-11-26' => '4.00', '2026-11-28' => '9.00', '2026-11-29' => '4.00'],
            $this->stored()
        );
        $this->assertStringContainsString('Saved: 2. No report: 0. Failed: 2.', Artisan::output());
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_a_permission_error_stops_the_import(): void
    {
        foreach ([401, 403] as $status) {
            $this->requested = [];
            $this->fakeApple(fn () => throw new RuntimeException("App Store Connect returned HTTP {$status}.", $status));

            $this->assertSame(1, $this->fetch());
            $this->assertCount(1, $this->requested);
        }

        Log::shouldHaveReceived('error')->twice();
        $this->assertSame([], $this->stored());
    }

    public function test_invalid_days_are_rejected_before_any_request(): void
    {
        $this->fakeApple(fn () => self::report(1));

        foreach (['0', '366', '-1', '1.5', 'abc', ''] as $days) {
            $this->assertSame(2, $this->fetch(['--days' => $days]), "--days={$days} was accepted.");
        }

        $this->assertSame([], $this->requested);
        $this->assertSame([], $this->stored());
    }

    public function test_a_missing_setting_or_unusable_key_stops_before_any_request(): void
    {
        $this->fakeApple(fn () => self::report(1));

        foreach (['app_id', 'vendor_number'] as $setting) {
            $original = config("services.app_store_connect.{$setting}");
            config(["services.app_store_connect.{$setting}" => null]);
            $this->assertSame(1, $this->fetch());
            $this->assertStringContainsString("[{$setting}]", Artisan::output());
            config(["services.app_store_connect.{$setting}" => $original]);
        }

        $this->mock(AppStoreConnectService::class, function (MockInterface $mock) {
            $mock->shouldReceive('token')->andThrow(new RuntimeException('key file is missing'));
            $mock->shouldNotReceive('dailySalesReport');
        });
        $this->assertSame(1, $this->fetch());

        $this->assertSame([], $this->requested);
        $this->assertSame([], $this->stored());
    }

    private function card(): string
    {
        $html = view('admin.partials.ios-downloads-card', ['iosDownloads' => AppDownload::dashboardSummary()])->render();

        return trim(preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    /** Reading the dashboard figures must never involve Apple. */
    private function forbidApple(): void
    {
        $this->mock(AppStoreConnectService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('token');
            $mock->shouldNotReceive('dailySalesReport');
        });
    }

    public function test_dashboard_shows_total_last_seven_days_and_last_report_date(): void
    {
        $this->forbidApple();
        // "Today" is 30 November Pacific, so the seven days are 23 to 29 November.
        foreach (['2026-08-19' => 100, '2026-11-22' => 10, '2026-11-23' => 3, '2026-11-29' => 4] as $date => $downloads) {
            AppDownload::create(compact('date', 'downloads'));
        }

        $this->assertSame(
            ['total' => 117.0, 'lastSevenDays' => 7.0, 'latestDate' => '2026-11-29', 'from' => '2026-11-23', 'to' => '2026-11-29'],
            AppDownload::dashboardSummary()
        );
        $this->assertSame('iOS Downloads 117 Last 7 days: 7 Latest report: 29 Nov 2026', $this->card());
        Http::assertNothingSent();
    }

    public function test_dashboard_shows_dashes_not_zeros_without_data(): void
    {
        $this->forbidApple();

        $this->assertSame('iOS Downloads — Last 7 days: — No reports yet', $this->card());
    }

    public function test_the_seven_day_range_is_a_tooltip_on_last_7_days(): void
    {
        $html = fn () => view('admin.partials.ios-downloads-card', ['iosDownloads' => AppDownload::dashboardSummary()])->render();

        $this->assertStringContainsString('<span title="23–29 Nov" style="cursor: help;">Last 7 days</span>', $html());

        // A range that spans two months names both.
        Carbon::setTestNow(Carbon::parse('2026-12-05 20:00:00', 'UTC'));
        $this->assertStringContainsString('title="28 Nov – 4 Dec"', $html());
    }

    public function test_old_data_keeps_the_total_but_shows_no_recent_figure(): void
    {
        AppDownload::create(['date' => '2026-10-01', 'downloads' => 1234]);

        $this->assertSame('iOS Downloads 1,234 Last 7 days: — Latest report: 1 Oct 2026', $this->card());
    }

    public function test_real_zero_negative_and_decimal_figures_are_shown_as_they_are(): void
    {
        AppDownload::create(['date' => '2026-11-29', 'downloads' => 0]);
        $this->assertStringContainsString('iOS Downloads 0 Last 7 days: 0', $this->card());

        AppDownload::create(['date' => '2026-11-28', 'downloads' => -1.5]);
        $this->assertStringContainsString('iOS Downloads -1.50 Last 7 days: -1.50', $this->card());
    }

    public function test_dashboard_keeps_working_before_the_migration_has_run(): void
    {
        Schema::drop('app_downloads');

        $this->assertSame('iOS Downloads — Last 7 days: — No reports yet', $this->card());
    }

    public function test_the_database_refuses_a_second_row_for_the_same_day(): void
    {
        AppDownload::create(['date' => '2026-11-29', 'downloads' => 1]);

        $this->expectException(UniqueConstraintViolationException::class);

        AppDownload::create(['date' => '2026-11-29', 'downloads' => 2]);
    }
}
