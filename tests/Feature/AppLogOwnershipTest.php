<?php

namespace Tests\Feature;

use App\Models\AppBlockLog;
use App\Models\AppUsageLogs;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AppLogOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_only_view_their_own_app_usage_logs(): void
    {
        $owner = $this->makeUser();
        $otherUser = $this->makeUser();
        $log = $this->makeUsageLog($owner);

        Sanctum::actingAs($owner);
        $this->getJson("/api/v1/app-usage-log/{$log->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $log->id);

        Sanctum::actingAs($otherUser);
        $foreignResponse = $this->getJson("/api/v1/app-usage-log/{$log->id}")
            ->assertNotFound();
        $missingResponse = $this->getJson('/api/v1/app-usage-log/999999999')
            ->assertNotFound();
        $this->assertSame($missingResponse->getContent(), $foreignResponse->getContent());

        $this->assertDatabaseHas('app_usage_logs', [
            'id' => $log->id,
            'user_id' => $owner->id,
        ]);
    }

    public function test_users_cannot_update_or_delete_another_users_app_usage_log(): void
    {
        $owner = $this->makeUser();
        $otherUser = $this->makeUser();
        $log = $this->makeUsageLog($owner);

        Sanctum::actingAs($otherUser);
        $foreignUpdate = $this->patchJson("/api/v1/app-usage-log/{$log->id}", [])
            ->assertNotFound();
        $missingUpdate = $this->patchJson('/api/v1/app-usage-log/999999999', [])
            ->assertNotFound();
        $this->assertSame($missingUpdate->getContent(), $foreignUpdate->getContent());

        $foreignDelete = $this->deleteJson("/api/v1/app-usage-log/{$log->id}")
            ->assertNotFound();
        $missingDelete = $this->deleteJson('/api/v1/app-usage-log/999999999')
            ->assertNotFound();
        $this->assertSame($missingDelete->getContent(), $foreignDelete->getContent());

        $this->assertDatabaseHas('app_usage_logs', [
            'id' => $log->id,
            'user_id' => $owner->id,
            'app_name' => 'Original app',
        ]);
    }

    public function test_users_can_update_and_delete_their_own_app_usage_logs(): void
    {
        $owner = $this->makeUser();
        $log = $this->makeUsageLog($owner);

        Sanctum::actingAs($owner);
        $this->patchJson("/api/v1/app-usage-log/{$log->id}", ['duration_minutes' => 75])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.duration_minutes', 75);

        $this->assertDatabaseHas('app_usage_logs', [
            'id' => $log->id,
            'user_id' => $owner->id,
            'duration_minutes' => 75,
        ]);
        $this->deleteJson("/api/v1/app-usage-log/{$log->id}")
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseMissing('app_usage_logs', ['id' => $log->id]);
    }

    public function test_users_cannot_update_or_delete_another_users_app_block_log(): void
    {
        $owner = $this->makeUser();
        $otherUser = $this->makeUser();
        $log = $this->makeBlockLog($owner);

        Sanctum::actingAs($otherUser);
        $foreignUpdate = $this->patchJson("/api/v1/app-block-log/{$log->id}", ['app_name' => 'Changed app'])
            ->assertNotFound();
        $missingUpdate = $this->patchJson('/api/v1/app-block-log/999999999', ['app_name' => 'Changed app'])
            ->assertNotFound();
        $this->assertSame($missingUpdate->getContent(), $foreignUpdate->getContent());

        $foreignDelete = $this->deleteJson("/api/v1/app-block-log/{$log->id}")
            ->assertNotFound();
        $missingDelete = $this->deleteJson('/api/v1/app-block-log/999999999')
            ->assertNotFound();
        $this->assertSame($missingDelete->getContent(), $foreignDelete->getContent());

        $this->assertDatabaseHas('app_block_logs', [
            'id' => $log->id,
            'user_id' => $owner->id,
            'app_name' => 'Original blocked app',
        ]);
    }

    public function test_users_can_update_and_delete_their_own_app_block_logs(): void
    {
        $owner = $this->makeUser();
        $log = $this->makeBlockLog($owner);

        Sanctum::actingAs($owner);
        $this->patchJson("/api/v1/app-block-log/{$log->id}", ['app_name' => 'Updated blocked app'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('app_block_logs', [
            'id' => $log->id,
            'app_name' => 'Updated blocked app',
        ]);
        $this->deleteJson("/api/v1/app-block-log/{$log->id}")
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseMissing('app_block_logs', ['id' => $log->id]);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Log ownership test user',
            'email' => Str::uuid().'@example.test',
            'password' => bcrypt('test'),
        ]);
    }

    private function makeUsageLog(User $user): AppUsageLogs
    {
        return AppUsageLogs::create([
            'user_id' => $user->id,
            'app_name' => 'Original app',
            'package_name' => 'com.example.original',
            'started_at' => now()->subHour(),
            'ended_at' => now(),
            'duration_minutes' => 60,
            'opened_count' => 1,
        ]);
    }

    private function makeBlockLog(User $user): AppBlockLog
    {
        return AppBlockLog::create([
            'user_id' => $user->id,
            'event_type' => 'block',
            'app_name' => 'Original blocked app',
            'package_name' => 'com.example.blocked',
            'blocked_at' => now()->subMinute(),
            'attempted' => true,
            'success' => false,
            'time_saved_minutes' => 5,
        ]);
    }
}
