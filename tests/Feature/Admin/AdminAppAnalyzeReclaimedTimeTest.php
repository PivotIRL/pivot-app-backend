<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\AppBlockLog;
use App\Models\User;
use App\Services\UserUsageReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

/**
 * The admin "Time Saved" KPI must count each blocking event once.
 *
 * AppBlockLogService::storeBatch() writes one app_block_logs row per app in an event and repeats
 * the event-level time_saved_minutes on each of them, so the old SUM(time_saved_minutes) multiplied
 * every multi-app event by its app count.
 */
class AdminAppAnalyzeReclaimedTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_time_saved_counts_each_blocking_event_once_regardless_of_app_count(): void
    {
        [$userA, $userB] = $this->seedFixture();

        $this->actingAsAdmin();
        $response = $this->get(route('admin.users.analytics', ['user' => $userA->id, 'tab' => 'app-block']));

        $response->assertOk();
        $kpis = $response->viewData('kpis');

        // 10 rows for user A: 3 + 1 + 2 + 2 + 2 apps across five events.
        $this->assertSame(10, $kpis[0]['value'], 'Total Blocks still counts app rows.');
        $this->assertSame(6, $kpis[1]['value'], 'Successful Blocks still counts app rows.');

        // 25 + 10 + 0 + 7 + 6 event minutes. Summing the rows would give 111.
        $this->assertSame('48 mins', $kpis[2]['value']);
        $response->assertSee('48 mins');

        // A second user's events are never folded into this user's figure, even at the same instant.
        $this->assertSame('99 mins', $this->timeSavedKpiFor($userB));

        // And the total for every user together is still each event once: 48 + 99.
        $this->assertSame(147, AppBlockLog::reclaimedMinutesFor(AppBlockLog::query()));
    }

    public function test_the_calculation_preserves_user_and_date_filters_on_the_query_it_is_given(): void
    {
        [$userA, $userB, $day] = $this->seedFixture();
        $nextDay = $day->copy()->addDay();

        // The user filter the admin route applies.
        $this->assertSame(48, AppBlockLog::reclaimedMinutesFor(AppBlockLog::where('user_id', $userA->id)));
        $this->assertSame(99, AppBlockLog::reclaimedMinutesFor(AppBlockLog::where('user_id', $userB->id)));

        // A date filter, which the admin KPI does not apply today but which the helper must honour.
        $firstDay = AppBlockLog::reclaimedMinutesFor(
            AppBlockLog::where('user_id', $userA->id)
                ->whereBetween('blocked_at', [$day, $day->copy()->endOfDay()])
        );
        $secondDay = AppBlockLog::reclaimedMinutesFor(
            AppBlockLog::where('user_id', $userA->id)
                ->whereBetween('blocked_at', [$nextDay, $nextDay->copy()->endOfDay()])
        );

        $this->assertSame(42, $firstDay, '25 + 10 + 0 + 7 on the first day.');
        $this->assertSame(6, $secondDay);
        $this->assertSame(48, $firstDay + $secondDay, 'No event is counted in two windows.');

        // An empty result is zero, not null.
        $this->assertSame(0, AppBlockLog::reclaimedMinutesFor(AppBlockLog::where('user_id', 0)));
    }

    public function test_single_app_events_and_zero_minute_events_are_handled(): void
    {
        $user = $this->makeUser();
        $day = Carbon::now('UTC')->startOfDay()->subDays(3);

        // One event, one app.
        $this->seedBlockEvent($user, $day->copy()->addHours(9), 15, [['Solo', true, true]]);
        $this->assertSame(15, AppBlockLog::reclaimedMinutesFor(AppBlockLog::where('user_id', $user->id)));

        // A zero-minute event adds nothing, however many apps it holds.
        $this->seedBlockEvent($user, $day->copy()->addHours(10), 0, [['Alpha', true, false], ['Beta', true, true]]);
        $this->assertSame(15, AppBlockLog::reclaimedMinutesFor(AppBlockLog::where('user_id', $user->id)));

        // time_saved_minutes cannot be null, so there is no null case to handle for that column.
        $column = Schema::getColumns('app_block_logs');
        $savedMinutes = collect($column)->firstWhere('name', 'time_saved_minutes');
        $this->assertFalse((bool) $savedMinutes['nullable'], 'time_saved_minutes is NOT NULL with default 0.');

        // A null released_at and a null event_type still group into one event, not one per app.
        $this->seedBlockEvent($user, $day->copy()->addHours(11), 9, [['Gamma', true, true], ['Delta', true, true]], null, false);
        $this->assertSame(24, AppBlockLog::reclaimedMinutesFor(AppBlockLog::where('user_id', $user->id)));
    }

    public function test_the_admin_figure_agrees_with_the_personal_usage_report(): void
    {
        [$userA, $userB] = $this->seedFixture();
        $service = app(UserUsageReportService::class);

        $reportA = $service->report($userA->id, '7d')['time_reclaimed'];
        $reportB = $service->report($userB->id, '7d')['time_reclaimed'];

        $this->assertSame(48, $reportA['total_minutes']);
        $this->assertSame(99, $reportB['total_minutes']);

        $this->assertSame($reportA['total_minutes'].' mins', $this->timeSavedKpiFor($userA));
        $this->assertSame($reportB['total_minutes'].' mins', $this->timeSavedKpiFor($userB));
    }

    public function test_the_admin_analytics_response_shape_is_unchanged(): void
    {
        [$userA] = $this->seedFixture();
        $admin = $this->actingAsAdmin();

        foreach (['app-block', 'app-usage', 'focus-session', 'activity', 'goal', 'emotion', 'streak'] as $tab) {
            $response = $this->actingAs($admin, 'admin')
                ->get(route('admin.users.analytics', ['user' => $userA->id, 'tab' => $tab]));

            $response->assertOk();
            $response->assertViewIs('admin.app-analyze.user-show');
            $response->assertViewHas('user');
            $response->assertViewHas('logs');
            $response->assertViewHas('kpis');
            $this->assertSame($tab, $response->viewData('activeTab'), "Tab {$tab} is still echoed back.");

            foreach ($response->viewData('kpis') as $kpi) {
                $this->assertSame(['label', 'value'], array_keys($kpi), "KPI shape changed on tab {$tab}.");
                $this->assertIsString($kpi['label']);
                $this->assertTrue(is_scalar($kpi['value']), "KPI value is not scalar on tab {$tab}.");
            }
        }

        // The default tab is still app-usage, so the block KPI is not forced on every view.
        $default = $this->actingAs($admin, 'admin')
            ->get(route('admin.users.analytics', ['user' => $userA->id]));
        $default->assertOk();
        $this->assertSame('app-usage', $default->viewData('activeTab'));
        $this->assertSame('Total Usage Time', $default->viewData('kpis')[0]['label']);
    }

    public function test_the_analytics_page_still_requires_an_authenticated_admin(): void
    {
        [$userA] = $this->seedFixture();

        $this->get(route('admin.users.analytics', ['user' => $userA->id, 'tab' => 'app-block']))
            ->assertRedirect(route('admin.login'));

        // A signed-in mobile/web user is still not an admin.
        $this->actingAs($this->makeUser())
            ->get(route('admin.users.analytics', ['user' => $userA->id, 'tab' => 'app-block']))
            ->assertRedirect(route('admin.login'));
    }

    /**
     * The stock UserFactory sets email_verified_at, a column this repository's users migration
     * never added, so users are built directly, as BuildsOrganizationActors::makeUser() does.
     */
    private function makeUser(): User
    {
        return User::create([
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
        ]);
    }

    private function actingAsAdmin(): Admin
    {
        $admin = Admin::create([
            'name' => 'Analytics Admin',
            'email' => 'analytics-admin@example.test',
            'password' => bcrypt('secret'),
            'status' => 'active',
        ]);

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function timeSavedKpiFor(User $user): string
    {
        $admin = Admin::first() ?? $this->actingAsAdmin();

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.users.analytics', ['user' => $user->id, 'tab' => 'app-block']));

        $response->assertOk();

        return (string) $response->viewData('kpis')[2]['value'];
    }

    /**
     * @return array{0: User, 1: User, 2: Carbon}
     */
    private function seedFixture(): array
    {
        $userA = $this->makeUser();
        $userB = $this->makeUser();
        $day = Carbon::now('UTC')->startOfDay()->subDays(3);

        // Multi-app event: 25 minutes repeated on three rows.
        $this->seedBlockEvent($userA, $day->copy()->addHours(9), 25, [
            ['Alpha', true, true],
            ['Beta', true, false],
            ['Gamma', false, true],
        ]);
        // Single-app event.
        $this->seedBlockEvent($userA, $day->copy()->addHours(11), 10, [['Alpha', true, true]]);
        // Zero-minute event over two apps.
        $this->seedBlockEvent($userA, $day->copy()->addHours(13), 0, [
            ['Beta', true, false],
            ['Delta', true, false],
        ]);
        // Event with no released_at and no event_type, over two apps.
        $this->seedBlockEvent($userA, $day->copy()->addHours(15), 7, [
            ['Epsilon', true, true],
            ['Zeta', true, false],
        ], null, false);
        // A second day, so a date-bounded query can be checked.
        $this->seedBlockEvent($userA, $day->copy()->addDay()->addHours(9), 6, [
            ['Alpha', true, true],
            ['Beta', true, true],
        ]);

        // Another user, blocking at the very same instant with the same shape.
        $this->seedBlockEvent($userB, $day->copy()->addHours(9), 99, [
            ['Alpha', true, false],
            ['Omega', true, true],
        ]);

        return [$userA, $userB, $day];
    }

    /**
     * Insert one blocking event the way AppBlockLogService::storeBatch() does: one row per app,
     * with the event-level saved minutes repeated on every row.
     *
     * @param  list<array{0: string, 1: bool, 2: bool}>  $apps  app name, attempted, success
     */
    private function seedBlockEvent(
        User $user,
        Carbon $blockedAt,
        int $savedMinutes,
        array $apps,
        ?string $eventType = 'block',
        bool $released = true,
    ): void {
        $releasedAt = $released ? $blockedAt->copy()->addMinutes($savedMinutes) : null;
        $rows = [];

        foreach ($apps as [$appName, $attempted, $success]) {
            $rows[] = [
                'user_id' => $user->id,
                'event_type' => $eventType,
                'app_name' => $appName,
                'package_name' => 'com.example.'.strtolower($appName),
                'blocked_at' => $blockedAt,
                'released_at' => $releasedAt,
                'attempted' => $attempted,
                'success' => $success,
                'time_saved_minutes' => $savedMinutes,
                'created_at' => $blockedAt,
                'updated_at' => $blockedAt,
            ];
        }

        DB::table('app_block_logs')->insert($rows);
    }
}
