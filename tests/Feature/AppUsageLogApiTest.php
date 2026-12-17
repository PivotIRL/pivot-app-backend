<?php

namespace Tests\Feature;

use App\Models\AppUsageLogs;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AppUsageLogApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_statistics_aggregate_duration_minutes_for_the_authenticated_user(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $today = now()->startOfDay();
        $yesterday = $today->copy()->subDay();

        $this->makeUsageLog($user, 'Focus app', $today->copy()->addHours(8), 20);
        $this->makeUsageLog($user, 'Focus app', $today->copy()->addHours(9), 30);
        $this->makeUsageLog($user, 'Focus app', $yesterday->copy()->addHours(8), 10);
        $this->makeUsageLog($user, 'Other app', $yesterday->copy()->addHours(10), 14);
        $this->makeUsageLog($otherUser, 'Private app', $today->copy()->addHours(11), 99);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/app-usage-log/daily-stats')->assertOk();
        $dailyStats = $response->json('data');

        $this->assertCount(2, $dailyStats);
        $this->assertSame($today->toDateString(), $dailyStats[0]['usage_date']);
        $this->assertEquals(50, $dailyStats[0]['total_minutes']);
        $this->assertSame($yesterday->toDateString(), $dailyStats[1]['usage_date']);
        $this->assertEquals(24, $dailyStats[1]['total_minutes']);
    }

    public function test_summary_returns_session_totals_and_average_duration(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $today = now()->startOfDay();

        $this->makeUsageLog($user, 'Focus app', $today->copy()->addHours(8), 20);
        $this->makeUsageLog($user, 'Focus app', $today->copy()->addHours(9), 30);
        $this->makeUsageLog($user, 'Focus app', $today->copy()->addHours(10), 10);
        $this->makeUsageLog($user, 'Other app', $today->copy()->addHours(11), 14);
        $this->makeUsageLog($otherUser, 'Private app', $today->copy()->addHours(12), 99);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/app-usage-log/summary')->assertOk();
        $summary = $response->json('data');

        $this->assertCount(2, $summary);
        $this->assertSame('Focus app', $summary[0]['app_name']);
        $this->assertEquals(3, $summary[0]['total_sessions']);
        $this->assertEquals(60, $summary[0]['total_minutes']);
        $this->assertEquals(20, $summary[0]['avg_minutes']);
        $this->assertSame('Other app', $summary[1]['app_name']);
        $this->assertEquals(1, $summary[1]['total_sessions']);
        $this->assertEquals(14, $summary[1]['total_minutes']);
        $this->assertEquals(14, $summary[1]['avg_minutes']);
    }

    public function test_update_changes_duration_minutes_directly_and_from_ended_at(): void
    {
        $user = $this->makeUser();
        $log = $this->makeUsageLog($user, 'Focus app', now()->subHour(), 60);

        Sanctum::actingAs($user);
        $this->patchJson("/api/v1/app-usage-log/{$log->id}", [])
            ->assertUnprocessable();

        $this->patchJson("/api/v1/app-usage-log/{$log->id}", ['duration_minutes' => 42])
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 42);
        $this->assertDatabaseHas('app_usage_logs', [
            'id' => $log->id,
            'duration_minutes' => 42,
        ]);

        $newEnd = $log->started_at->copy()->addMinutes(80);
        $this->patchJson("/api/v1/app-usage-log/{$log->id}", [
            'ended_at' => $newEnd->toDateTimeString(),
        ])->assertOk()->assertJsonPath('data.duration_minutes', 80);
        $this->assertDatabaseHas('app_usage_logs', [
            'id' => $log->id,
            'duration_minutes' => 80,
        ]);

        $this->patchJson("/api/v1/app-usage-log/{$log->id}", ['duration_minutes' => 0])
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 0);
        $this->assertDatabaseHas('app_usage_logs', [
            'id' => $log->id,
            'duration_minutes' => 0,
        ]);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Usage API test user',
            'email' => Str::uuid().'@example.test',
            'password' => bcrypt('test'),
        ]);
    }

    private function makeUsageLog(User $user, string $appName, $startedAt, int $durationMinutes): AppUsageLogs
    {
        return AppUsageLogs::create([
            'user_id' => $user->id,
            'app_name' => $appName,
            'started_at' => $startedAt,
            'ended_at' => $startedAt->copy()->addMinutes($durationMinutes),
            'duration_minutes' => $durationMinutes,
            'opened_count' => 1,
        ]);
    }
}
