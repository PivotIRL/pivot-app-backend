<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityLogs;
use App\Models\AppBlockLog;
use App\Models\ChallengeLog;
use App\Models\FocusSessionLogs;
use App\Models\GoalLogs;
use App\Models\Hobby;
use App\Models\StreakLogs;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserLogReadEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const LOG_ROUTES = [
        'focus-log',
        'challenge-log',
        'activity-log',
        'goal-log',
        'streak-log',
    ];

    public function test_log_get_endpoints_return_only_the_authenticated_users_records(): void
    {
        $owner = $this->makeUser();
        $otherUser = $this->makeUser();
        $activity = $this->makeActivity();
        $ownerIds = $this->makeLogs($owner, $activity);
        $otherUserIds = $this->makeLogs($otherUser, $activity);

        Sanctum::actingAs($owner);

        foreach (self::LOG_ROUTES as $route) {
            $data = $this->getJson("/api/v1/{$route}")
                ->assertOk()
                ->assertJsonPath('success', true)
                ->json('data');

            $this->assertCount(1, $data, "{$route} should return only one owned record.");
            $this->assertEquals($ownerIds[$route], $data[0]['id']);
            $this->assertNotContains($otherUserIds[$route], array_column($data, 'id'));
        }
    }

    public function test_log_get_endpoints_reject_unauthenticated_requests(): void
    {
        foreach (self::LOG_ROUTES as $route) {
            $this->getJson("/api/v1/{$route}")->assertUnauthorized();
        }
    }

    public function test_existing_store_routes_still_accept_their_log_payloads(): void
    {
        $user = $this->makeUser();
        $activity = $this->makeActivity();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/focus-log', [
            'events' => [[
                'started_at' => now()->subMinutes(20)->toDateTimeString(),
                'ended_at' => now()->toDateTimeString(),
                'duration_minutes' => 20,
                'completed' => true,
            ]],
        ])->assertCreated();

        $this->postJson('/api/v1/challenge-log', [
            'challenge_id' => $activity->id,
            'status' => 'started',
            'duration_minutes' => 5,
        ])->assertCreated();

        $this->postJson('/api/v1/activity-log', [
            'events' => [[
                'activity_id' => $activity->id,
                'duration_minutes' => 10,
                'completed' => true,
                'completed_at' => now()->toDateTimeString(),
            ]],
        ])->assertCreated();

        $this->postJson('/api/v1/goal-log', [
            'events' => [[
                'target_minutes' => 30,
                'achieved_minutes' => 20,
                'completed' => false,
                'completed_at' => now()->toDateTimeString(),
            ]],
        ])->assertCreated();

        $this->postJson('/api/v1/streak-log', [
            'current_streak' => 4,
            'last_completed_date' => now()->toDateString(),
        ])->assertOk();

        foreach ([
            'focus_session_logs',
            'challenge_logs',
            'activity_logs',
            'goal_logs',
            'streak_logs',
        ] as $table) {
            $this->assertDatabaseHas($table, ['user_id' => $user->id]);
        }
    }

    public function test_unimplemented_show_update_and_delete_routes_are_not_exposed(): void
    {
        Sanctum::actingAs($this->makeUser());

        foreach (self::LOG_ROUTES as $route) {
            $recordUrl = "/api/v1/{$route}/999999999";

            $this->getJson($recordUrl)->assertNotFound();
            $this->putJson($recordUrl, [])->assertNotFound();
            $this->deleteJson($recordUrl)->assertNotFound();
        }
    }

    public function test_app_block_log_exposes_only_the_verbs_its_controller_implements(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        // AppBlockLogController has no index() or show(), so these two must not be routed at all.
        // They used to reach the controller and raise a BadMethodCallException, answering 500.
        $this->getJson('/api/v1/app-block-log')
            ->assertStatus(405)
            ->assertExactJson(['message' => 'HTTP method is not allowed for this endpoint.']);
        $this->getJson('/api/v1/app-block-log/999999999')
            ->assertStatus(405)
            ->assertExactJson(['message' => 'HTTP method is not allowed for this endpoint.']);

        // The user-scoped reads remain the supported way to read app-block logs.
        $this->getJson('/api/v1/app-block-log/user/logs')->assertOk();
        $this->getJson('/api/v1/app-block-log/user/statistics')->assertOk();

        // store, update and destroy are still routed and still work.
        $this->postJson('/api/v1/app-block-log', [
            'events' => [[
                'event_type' => 'block',
                'blocked_at' => now('UTC')->subHour()->toDateTimeString(),
                'released_at' => now('UTC')->subMinutes(30)->toDateTimeString(),
                'time_saved_minutes' => 30,
                'apps' => [
                    ['app_name' => 'Alpha', 'package_name' => 'com.alpha', 'attempted' => true, 'success' => true],
                    ['app_name' => 'Beta', 'package_name' => 'com.beta', 'attempted' => true, 'success' => false],
                ],
            ]],
        ])->assertCreated();

        $log = AppBlockLog::query()->where('user_id', $user->id)->firstOrFail();

        $this->patchJson("/api/v1/app-block-log/{$log->id}", ['success' => true])->assertOk();
        $this->deleteJson("/api/v1/app-block-log/{$log->id}")->assertOk();
        $this->assertDatabaseMissing('app_block_logs', ['id' => $log->id]);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Log endpoint test user',
            'email' => Str::uuid().'@example.test',
            'password' => bcrypt('test'),
        ]);
    }

    private function makeActivity(): Activity
    {
        $hobby = Hobby::create(['name' => 'Log endpoint '.Str::uuid()]);

        return Activity::create([
            'hobby_id' => $hobby->id,
            'activity_title' => 'Log endpoint activity',
            'duration_minutes' => '20',
            'tier' => '1',
            'energy_level' => 'Low',
        ]);
    }

    private function makeLogs(User $user, Activity $activity): array
    {
        $now = now();

        return [
            'focus-log' => FocusSessionLogs::create([
                'user_id' => $user->id,
                'started_at' => $now->copy()->subMinutes(20),
                'ended_at' => $now,
                'duration_minutes' => 20,
                'completed' => true,
            ])->id,
            'challenge-log' => ChallengeLog::create([
                'user_id' => $user->id,
                'challenge_id' => $activity->id,
                'status' => 'completed',
                'duration_minutes' => 20,
                'completed_at' => $now,
            ])->id,
            'activity-log' => ActivityLogs::create([
                'user_id' => $user->id,
                'activity_id' => $activity->id,
                'duration_minutes' => 20,
                'completed' => true,
                'completed_at' => $now,
            ])->id,
            'goal-log' => GoalLogs::create([
                'user_id' => $user->id,
                'goal_id' => null,
                'target_minutes' => 30,
                'achieved_minutes' => 20,
                'completed' => false,
                'goal_date' => $now->toDateString(),
            ])->id,
            'streak-log' => StreakLogs::create([
                'user_id' => $user->id,
                'current_streak' => 4,
                'longest_streak' => 7,
                'last_completed_date' => $now->toDateString(),
            ])->id,
        ];
    }
}
