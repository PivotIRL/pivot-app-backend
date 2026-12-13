<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserUsageReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
    }

    public function test_report_returns_user_scoped_metrics_for_each_personal_section(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $hobbyId = $this->createHobby('Movement');
        $activityId = $this->createActivity($hobbyId);
        $articleId = $this->createArticle();

        $this->insert('focus_session_logs', [
            'user_id' => $user->id,
            'started_at' => '2026-12-10 10:00:00',
            'ended_at' => '2026-12-10 10:20:00',
            'duration_minutes' => 20,
            'completed' => true,
        ]);
        $this->insert('focus_session_logs', [
            'user_id' => $user->id,
            'started_at' => '2026-12-09 09:00:00',
            'duration_minutes' => 30,
            'completed' => false,
        ]);
        $this->insert('focus_session_logs', [
            'user_id' => $otherUser->id,
            'started_at' => '2026-12-10 09:00:00',
            'duration_minutes' => 500,
            'completed' => true,
        ]);

        $this->insertBlock($user->id, 'Alpha', '2026-12-10 10:00:00', 8, true, false);
        $this->insertBlock($user->id, 'Beta', '2026-12-10 10:00:00', 8, true, false);
        $this->insertBlock($user->id, 'Alpha', '2026-12-09 11:00:00', 7, true, true);
        $this->insertBlock($user->id, 'Charlie', '2026-12-08 10:00:00', 6, true, false);
        $this->insertBlock($user->id, 'Delta', '2026-12-07 10:00:00', 5, true, false);
        $this->insertBlock($user->id, 'Echo', '2026-12-06 10:00:00', 4, true, false);
        $this->insertBlock($user->id, 'Foxtrot', '2026-12-05 10:00:00', 3, true, false);
        $this->insertBlock($user->id, 'Golf', '2026-12-04 10:00:00', 2, true, false);
        $this->insertBlock($otherUser->id, 'Private app', '2026-12-10 10:00:00', 999, true, true);

        $this->insert('app_usage_logs', [
            'user_id' => $user->id,
            'app_name' => 'Video',
            'started_at' => '2026-12-10 09:00:00',
            'ended_at' => '2026-12-10 09:30:00',
            'duration_minutes' => 30,
            'opened_count' => 2,
        ]);
        $this->insert('app_usage_logs', [
            'user_id' => $user->id,
            'app_name' => 'Books',
            'started_at' => '2026-12-09 09:00:00',
            'ended_at' => '2026-12-09 09:20:00',
            'duration_minutes' => 20,
            'opened_count' => 4,
        ]);
        $this->insert('app_usage_logs', [
            'user_id' => $otherUser->id,
            'app_name' => 'Private screen time',
            'started_at' => '2026-12-10 09:00:00',
            'ended_at' => '2026-12-10 10:00:00',
            'duration_minutes' => 600,
            'opened_count' => 50,
        ]);

        $this->insertChallenge($user->id, $activityId, 'started', '2026-12-10 08:00:00');
        $this->insertChallenge($user->id, $activityId, 'completed', '2026-12-09 08:00:00', '2026-12-09 08:30:00');
        $this->insertChallenge($user->id, $activityId, 'skipped', '2026-12-08 08:00:00');
        $this->insertChallenge($otherUser->id, $activityId, 'completed', '2026-12-10 08:00:00', '2026-12-10 08:30:00');

        $this->insert('activity_logs', [
            'user_id' => $user->id,
            'activity_id' => $activityId,
            'duration_minutes' => 15,
            'completed' => true,
            'completed_at' => '2026-12-08 08:00:00',
        ]);
        $this->insert('activity_logs', [
            'user_id' => $user->id,
            'activity_id' => $activityId,
            'duration_minutes' => 5,
            'completed' => false,
            'completed_at' => '2026-12-09 08:00:00',
        ]);
        $this->insert('activity_logs', [
            'user_id' => $otherUser->id,
            'activity_id' => $activityId,
            'duration_minutes' => 60,
            'completed' => true,
            'completed_at' => '2026-12-08 08:00:00',
        ]);

        $this->insertGoal($user->id, 60, 45, false, '2026-12-09');
        $this->insertGoal($user->id, 30, 30, true, '2026-12-08');
        $this->insertGoal($otherUser->id, 900, 900, true, '2026-12-08');

        $this->insert('streak_logs', [
            'user_id' => $user->id,
            'current_streak' => 4,
            'longest_streak' => 10,
            'last_completed_date' => '2026-12-10',
        ]);
        $this->insert('streak_logs', [
            'user_id' => $otherUser->id,
            'current_streak' => 90,
            'longest_streak' => 120,
            'last_completed_date' => '2026-12-10',
        ]);

        $this->insertEmotion($user->id, 'calm', '2026-12-09 10:00:00');
        $this->insertEmotion($user->id, 'calm', '2026-12-09 11:00:00');
        $this->insertEmotion($user->id, 'focused', '2026-12-10 10:00:00');
        $this->insertEmotion($otherUser->id, 'private emotion', '2026-12-10 10:00:00');

        $sessionId = $this->insert('group_challenge_sessions', [
            'challenge_id' => $activityId,
            'host_id' => $user->id,
            'status' => 'in_progress',
            'started_at' => '2026-12-06 08:00:00',
        ]);
        $this->insert('group_challenge_participants', [
            'session_id' => $sessionId,
            'user_id' => $user->id,
            'invite_status' => 'accepted',
            'responded_at' => '2026-12-06 08:00:00',
            'progress' => 100,
            'completed_at' => '2026-12-06 09:00:00',
        ]);
        $this->insert('group_challenge_participants', [
            'session_id' => $sessionId,
            'user_id' => $otherUser->id,
            'invite_status' => 'invited',
            'progress' => 999,
        ]);

        $this->insert('user_daily_articles', [
            'user_id' => $user->id,
            'article_id' => $articleId,
            'assigned_date' => '2026-12-10',
        ]);
        $this->insert('user_daily_articles', [
            'user_id' => $otherUser->id,
            'article_id' => $articleId,
            'assigned_date' => '2026-12-10',
        ]);
        $this->insert('user_articles', [
            'user_id' => $user->id,
            'article_id' => $articleId,
        ]);
        $this->insert('user_articles', [
            'user_id' => $otherUser->id,
            'article_id' => $articleId,
        ]);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/user/usage-report?range=7d')->assertOk();
        $data = $response->json('data');

        $this->assertSame('7d', $data['range']);
        $this->assertSame([
            'start_date' => '2026-12-04',
            'end_date' => '2026-12-10',
            'timezone' => 'UTC',
        ], $data['period']);

        $this->assertSame(50, $data['focus']['total_minutes']);
        $this->assertSame(1, $data['focus']['completed_sessions']);
        $this->assertSame(1, $data['focus']['incomplete_sessions']);
        $this->assertEquals(50.0, $data['focus']['completion_rate_percent']);

        $this->assertSame(35, $data['time_reclaimed']['total_minutes']);
        $this->assertSame(8, $data['time_reclaimed']['daily'][6]['minutes']);
        $this->assertSame(8, $data['app_blocking']['attempts']);
        $this->assertSame(1, $data['app_blocking']['successful_pivots']);
        $this->assertCount(5, $data['app_blocking']['top_apps']);
        $this->assertSame(['Alpha', 'Beta', 'Charlie', 'Delta', 'Echo'], array_column($data['app_blocking']['top_apps'], 'app_name'));

        $this->assertSame(50, $data['screen_time']['total_minutes']);
        $this->assertSame(6, $data['screen_time']['total_app_opens']);
        $this->assertSame('Video', $data['screen_time']['top_apps'][0]['app_name']);

        $this->assertSame(2, $data['challenges']['accepted']);
        $this->assertSame(1, $data['challenges']['completed']);
        $this->assertEquals(50.0, $data['challenges']['completion_rate_percent']);
        $this->assertSame('Movement', $data['challenges']['by_hobby'][0]['hobby']);
        $this->assertSame(1, $data['activities']['completed']);
        $this->assertSame(1, $data['activities']['incomplete']);

        $this->assertSame([
            'week_start' => '2026-12-07',
            'target_minutes' => 90,
            'achieved_minutes' => 75,
            'goals' => 2,
            'completed' => 1,
            'incomplete' => 1,
        ], $data['goals']['weekly'][0]);

        $this->assertSame(4, $data['streak']['current_streak']);
        $this->assertSame(10, $data['streak']['longest_streak']);
        $this->assertSame(
            ['2026-12-06', '2026-12-08', '2026-12-09', '2026-12-10'],
            array_column($data['streak']['active_days'], 'date'),
        );
        $this->assertNotContains('2026-12-07', array_column($data['streak']['active_days'], 'date'));

        $this->assertSame(3, $data['mood']['total_entries']);
        $this->assertSame([
            ['emotion' => 'calm', 'count' => 2],
            ['emotion' => 'focused', 'count' => 1],
        ], $data['mood']['distribution']);
        $this->assertSame(1, $data['group_challenges']['joined']);
        $this->assertSame(1, $data['group_challenges']['completed']);
        $this->assertSame(1, $data['articles']['assigned']);
        $this->assertSame(1, $data['articles']['saved']);
        $this->assertNull($data['articles']['read_count']);
        $this->assertStringContainsString('not recorded', $data['articles']['read_count_unavailable_reason']);
    }

    public function test_report_rejects_guests_unsupported_ranges_and_client_user_ids(): void
    {
        $this->getJson('/api/v1/user/usage-report')->assertUnauthorized();

        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/user/usage-report?range=90d')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('range');
        $this->getJson('/api/v1/user/usage-report?user_id='.$otherUser->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');
        $this->json('GET', '/api/v1/user/usage-report', ['user_id' => $otherUser->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');
    }

    public function test_seven_and_thirty_day_ranges_use_inclusive_utc_calendar_dates(): void
    {
        $user = $this->makeUser();
        $this->insert('focus_session_logs', [
            'user_id' => $user->id,
            'started_at' => '2026-12-03 23:59:59',
            'duration_minutes' => 50,
            'completed' => true,
        ]);
        $this->insert('focus_session_logs', [
            'user_id' => $user->id,
            'started_at' => '2026-12-04 00:00:00',
            'duration_minutes' => 10,
            'completed' => true,
        ]);
        $this->insert('focus_session_logs', [
            'user_id' => $user->id,
            'started_at' => '2026-11-11 00:00:00',
            'duration_minutes' => 20,
            'completed' => false,
        ]);
        $this->insert('focus_session_logs', [
            'user_id' => $user->id,
            'started_at' => '2026-11-10 23:59:59',
            'duration_minutes' => 30,
            'completed' => true,
        ]);
        Sanctum::actingAs($user);

        $sevenDays = $this->getJson('/api/v1/user/usage-report?range=7d')->assertOk()->json('data');
        $this->assertSame('2026-12-04', $sevenDays['period']['start_date']);
        $this->assertSame(10, $sevenDays['focus']['total_minutes']);

        $thirtyDays = $this->getJson('/api/v1/user/usage-report?range=30d')->assertOk()->json('data');
        $this->assertSame('2026-11-11', $thirtyDays['period']['start_date']);
        $this->assertSame(80, $thirtyDays['focus']['total_minutes']);
    }

    public function test_empty_report_returns_consistent_empty_sections_and_null_streaks(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $data = $this->getJson('/api/v1/user/usage-report')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data');

        $this->assertSame('7d', $data['range']);
        $this->assertCount(7, $data['focus']['daily']);
        $this->assertSame(0, $data['focus']['total_minutes']);
        $this->assertNull($data['focus']['completion_rate_percent']);
        $this->assertSame([], $data['mood']['distribution']);
        $this->assertSame([], $data['mood']['daily']);
        $this->assertSame([], $data['goals']['weekly']);
        $this->assertNull($data['streak']['current_streak']);
        $this->assertNull($data['streak']['longest_streak']);
        $this->assertSame([], $data['streak']['active_days']);
        $this->assertSame([], $data['app_blocking']['top_apps']);
        $this->assertSame([], $data['screen_time']['top_apps']);
    }

    private function createHobby(string $name): int
    {
        return $this->insert('hobbies', ['name' => $name]);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Usage report user',
            'email' => Str::uuid().'@example.test',
            'password' => bcrypt('test'),
        ]);
    }

    private function createActivity(int $hobbyId): int
    {
        return $this->insert('activities', [
            'hobby_id' => $hobbyId,
            'activity_title' => 'Personal report activity',
            'duration_minutes' => '30',
            'tier' => '1',
            'energy_level' => 'Low',
        ]);
    }

    private function createArticle(): int
    {
        return $this->insert('research_articles', [
            'summary' => 'Test article',
        ]);
    }

    private function insertChallenge(int $userId, int $activityId, string $status, string $createdAt, ?string $completedAt = null): void
    {
        $this->insert('challenge_logs', [
            'user_id' => $userId,
            'challenge_id' => $activityId,
            'status' => $status,
            'duration_minutes' => 10,
            'completed_at' => $completedAt,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function insertGoal(int $userId, int $target, int $achieved, bool $completed, string $date): void
    {
        $this->insert('goal_logs', [
            'user_id' => $userId,
            'goal_id' => null,
            'target_minutes' => $target,
            'achieved_minutes' => $achieved,
            'completed' => $completed,
            'goal_date' => $date,
        ]);
    }

    private function insertEmotion(int $userId, string $emotion, string $loggedAt): void
    {
        $this->insert('emotion_logs', [
            'user_id' => $userId,
            'emotion' => $emotion,
            'logged_at' => $loggedAt,
        ]);
    }

    private function insertBlock(
        int $userId,
        string $appName,
        string $blockedAt,
        int $minutes,
        bool $attempted,
        bool $success,
    ): void {
        $this->insert('app_block_logs', [
            'user_id' => $userId,
            'event_type' => 'block',
            'app_name' => $appName,
            'blocked_at' => $blockedAt,
            'released_at' => '2026-12-10 10:30:00',
            'attempted' => $attempted,
            'success' => $success,
            'time_saved_minutes' => $minutes,
        ]);
    }

    private function insert(string $table, array $values): int
    {
        $timestamp = now('UTC')->toDateTimeString();

        return (int) DB::table($table)->insertGetId($values + [
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }
}
