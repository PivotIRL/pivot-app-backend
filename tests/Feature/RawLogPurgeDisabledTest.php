<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Raw logs must not be deleted while historical membership cannot be proven.
 *
 * These tests need no database. The default connection points at a closed port, so any query a
 * purge path tried to make would fail the test instead of reaching a real database.
 */
class RawLogPurgeDisabledTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'unreachable',
            'database.connections.unreachable' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 1,
                'database' => 'unreachable',
                'username' => 'unreachable',
                'password' => '',
            ],
        ]);
    }

    public function test_the_raw_log_purge_is_not_scheduled_and_other_cleanup_still_is(): void
    {
        Artisan::all();
        $tasks = collect(app(Schedule::class)->events())
            ->map(fn ($event) => $event->command.' '.$event->description);

        $this->assertFalse($tasks->contains(fn (string $task) => str_contains($task, 'purge-old-usage-logs')));
        $this->assertTrue($tasks->contains(fn (string $task) => str_contains($task, 'PurgeExpiredOrganizationMetrics')));
    }

    public function test_the_manual_command_is_refused_before_any_query(): void
    {
        foreach ([[], ['--days' => '30'], ['--days' => '0'], ['--days' => '-1']] as $options) {
            $exitCode = Artisan::call('app:purge-old-usage-logs', $options);

            $this->assertSame(1, $exitCode, json_encode($options));
            $this->assertStringContainsString('deletion_disabled', Artisan::output(), json_encode($options));
        }
    }

    public function test_the_manual_command_has_no_force_option(): void
    {
        $definition = Artisan::all()['app:purge-old-usage-logs']->getDefinition();

        $this->assertFalse($definition->hasOption('force'));
    }

    public function test_the_admin_purge_deletes_nothing_on_any_tab(): void
    {
        $this->withoutExceptionHandling();
        $admin = (new Admin)->forceFill(['id' => 1, 'name' => 'Purge Admin', 'status' => 'active']);
        $tabs = ['app-usage', 'app-block', 'focus-session', 'activity', 'goal', 'emotion', 'streak', 'all', 'unknown', null];

        foreach ($tabs as $tab) {
            $this->actingAs($admin, 'admin')
                ->delete(route('admin.app-analyze.purge', $tab === null ? [] : ['tab' => $tab]))
                ->assertRedirect(route('admin.app-analyze.index', ['tab' => $tab ?? 'app-usage']))
                ->assertSessionHas('success', 'Log purge is disabled. No records were deleted.');
        }
    }

    public function test_the_admin_purge_still_requires_an_admin(): void
    {
        $this->delete(route('admin.app-analyze.purge', ['tab' => 'all']))
            ->assertRedirect(route('admin.login'));
    }
}
