<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

/**
 * Task 1: the admin manual purge (DELETE admin/app-analyze/purge) must not delete streak_logs,
 * on the "streak" tab or the "all" tab. Other old logs are still purged as before.
 */
class AdminAppAnalyzePurgeKeepsStreaksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_streak_and_all_tabs_never_delete_streak_logs(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $user = User::create([
            'name' => 'Manual purge test user',
            'email' => Str::uuid().'@example.test',
            'password' => bcrypt('test'),
        ]);
        $old = now()->subDays(45);
        $streakId = DB::table('streak_logs')->insertGetId([
            'user_id' => $user->id,
            'current_streak' => 3,
            'longest_streak' => 30,
            'last_completed_date' => now()->subDay()->toDateString(),
            'created_at' => $old,
            'updated_at' => now()->subDay(),
        ]);
        $oldFocusId = DB::table('focus_session_logs')->insertGetId([
            'user_id' => $user->id,
            'started_at' => $old,
            'ended_at' => $old->copy()->addMinutes(25),
            'duration_minutes' => 25,
            'completed' => true,
            'created_at' => $old,
            'updated_at' => $old,
        ]);

        $admin = Admin::create([
            'name' => 'Purge Admin',
            'email' => 'purge-admin@example.test',
            'password' => bcrypt('secret'),
            'status' => 'active',
        ]);

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.app-analyze.purge', ['tab' => 'streak']))
            ->assertRedirect();
        $this->assertDatabaseHas('streak_logs', ['id' => $streakId]);

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.app-analyze.purge', ['tab' => 'all']))
            ->assertRedirect();
        $this->assertDatabaseHas('streak_logs', ['id' => $streakId, 'longest_streak' => 30]);
        $this->assertDatabaseMissing('focus_session_logs', ['id' => $oldFocusId]);
    }
}
