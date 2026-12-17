<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

/**
 * Task 1: app:purge-old-usage-logs must never delete streak_logs, which holds one current-state
 * row per user (including the longest streak). Other raw logs keep their existing 30-day purge.
 */
class PurgeOldAppLogsTest extends TestCase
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

    public function test_the_purge_keeps_an_old_streak_row_and_still_deletes_other_old_logs(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $user = User::create([
            'name' => 'Purge test user',
            'email' => Str::uuid().'@example.test',
            'password' => bcrypt('test'),
        ]);
        $old = now()->subDays(45);

        $streakId = DB::table('streak_logs')->insertGetId([
            'user_id' => $user->id,
            'current_streak' => 12,
            'longest_streak' => 40,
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
        $recentFocusId = DB::table('focus_session_logs')->insertGetId([
            'user_id' => $user->id,
            'started_at' => now()->subDays(2),
            'ended_at' => now()->subDays(2)->addMinutes(25),
            'duration_minutes' => 25,
            'completed' => true,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        $this->artisan('app:purge-old-usage-logs')->assertSuccessful();

        $this->assertDatabaseHas('streak_logs', ['id' => $streakId, 'current_streak' => 12, 'longest_streak' => 40]);
        $this->assertDatabaseMissing('focus_session_logs', ['id' => $oldFocusId]);
        $this->assertDatabaseHas('focus_session_logs', ['id' => $recentFocusId]);
    }
}
