<?php

namespace Tests\Feature;

use App\Models\EmotionLogs;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmotionCountsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('password'),
            'status' => 'ready',
        ]);
    }

    private function createEmotion(User $user, string $emotion): void
    {
        EmotionLogs::create([
            'user_id' => $user->id,
            'emotion' => $emotion,
            'logged_at' => now(),
        ]);
    }

    public function test_authenticated_users_only_receive_their_own_counts_in_the_existing_response_shape(): void
    {
        $userA = $this->makeUser();
        $userB = $this->makeUser();

        $this->createEmotion($userA, 'Happy');
        $this->createEmotion($userA, 'Happy');
        $this->createEmotion($userA, 'Calm');
        $this->createEmotion($userB, 'Sad');
        $this->createEmotion($userB, 'Sad');
        $this->createEmotion($userB, 'Happy');

        Sanctum::actingAs($userA);

        $this->getJson('/api/v1/emotion-log/counts')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => ['Happy' => 2, 'Calm' => 1],
            ]);

        Sanctum::actingAs($userB);

        $this->getJson('/api/v1/emotion-log/counts')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => ['Sad' => 2, 'Happy' => 1],
            ]);
    }

    public function test_emotion_counts_rejects_unauthenticated_requests(): void
    {
        $this->getJson('/api/v1/emotion-log/counts')
            ->assertUnauthorized();
    }

    public function test_public_emotion_leaderboard_remains_global_and_unauthenticated(): void
    {
        $userA = $this->makeUser();
        $userB = $this->makeUser();

        $this->createEmotion($userA, 'Happy');
        $this->createEmotion($userB, 'Happy');
        $this->createEmotion($userB, 'Sad');

        $this->getJson('/api/v1/leaderboard/emotion')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => ['Happy' => 2, 'Sad' => 1],
            ]);
    }
}
