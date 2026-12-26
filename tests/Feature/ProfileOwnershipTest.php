<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserProfile;
use App\Repositories\Contracts\UserProfileRepositoryInterface;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\DatabasePresenceVerifier;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A signed-in user may only reach their own profile.
 *
 * These tests need no database: the profile is bound in memory, the repository is a mock, and the default
 * connection points at a closed port, so any query would fail the test instead of reaching a real database.
 */
class ProfileOwnershipTest extends TestCase
{
    private const ME = 11;

    private const OTHER = 22;

    private MockInterface $repository;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'logging.default' => 'null',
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

        $this->repository = $this->mock(UserProfileRepositoryInterface::class);

        Route::bind('profile', fn (string $userId) => $this->profile((int) $userId));

        Sanctum::actingAs((new User)->forceFill(['id' => self::ME, 'email' => 'me@example.com', 'name' => 'Me']));
    }

    public function test_the_list_holds_only_my_profile_in_the_same_format(): void
    {
        $this->repository->shouldReceive('allForUser')->once()->with(self::ME)
            ->andReturn(collect([$this->profile(self::ME)]));

        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.email', 'user11@example.com');
    }

    public function test_i_can_read_my_profile_but_not_another_users(): void
    {
        $this->getJson('/api/v1/profile/'.self::ME)->assertOk()->assertJsonPath('email', 'user11@example.com');

        $this->getJson('/api/v1/profile/'.self::OTHER)->assertNotFound()->assertDontSee('user22@example.com');
    }

    public function test_i_cannot_update_another_users_profile(): void
    {
        $this->repository->shouldNotReceive('update');

        foreach (['putJson', 'patchJson'] as $method) {
            $this->{$method}('/api/v1/profile/'.self::OTHER, ['onboarding_completed' => true])->assertNotFound();
            $this->{$method}('/api/v1/profile/'.self::OTHER, ['email' => 'attacker@example.com'])->assertNotFound();
            $this->{$method}('/api/v1/profile/'.self::OTHER, ['user_id' => self::ME])->assertNotFound();
        }
    }

    public function test_i_can_update_my_profile_and_user_id_is_never_written(): void
    {
        // The exists:users rule on user_id is answered here instead of by a database.
        $presence = $this->createMock(DatabasePresenceVerifier::class);
        $presence->method('getCount')->willReturn(1);
        Validator::setPresenceVerifier($presence);

        $this->repository->shouldReceive('update')->once()
            ->withArgs(fn (UserProfile $profile, array $data) => $profile->user_id === self::ME
                && $data === ['onboarding_completed' => true])
            ->andReturnUsing(fn (UserProfile $profile) => $profile);

        $this->putJson('/api/v1/profile/'.self::ME, ['user_id' => self::ME, 'onboarding_completed' => true])
            ->assertOk();
    }

    public function test_i_cannot_move_my_profile_to_another_user(): void
    {
        $this->repository->shouldNotReceive('update');

        $this->putJson('/api/v1/profile/'.self::ME, ['user_id' => self::OTHER])->assertForbidden();
        $this->putJson('/api/v1/profile/'.self::ME, ['user_id' => null])->assertForbidden();
        $this->putJson('/api/v1/profile/'.self::ME, ['user_id' => [self::ME]])->assertForbidden();
    }

    public function test_the_email_cannot_be_changed_but_the_current_one_may_be_sent_back(): void
    {
        $this->putJson('/api/v1/profile/'.self::ME, ['email' => 'new@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        // The same address in another letter case is accepted and still not written anywhere.
        $this->repository->shouldNotReceive('update');
        $this->putJson('/api/v1/profile/'.self::ME, ['email' => 'ME@example.com'])->assertOk();
    }

    public function test_i_can_delete_my_profile_but_not_another_users(): void
    {
        $this->repository->shouldReceive('delete')->once()
            ->withArgs(fn (UserProfile $profile) => $profile->user_id === self::ME);

        $this->deleteJson('/api/v1/profile/'.self::OTHER)->assertNotFound();
        $this->deleteJson('/api/v1/profile/'.self::ME)->assertOk();
    }

    public function test_creation_naming_another_user_is_refused_before_anything_is_written(): void
    {
        // create() is where the subscription is reset, so never reaching it protects the other subscription.
        $this->repository->shouldNotReceive('create');
        $this->repository->shouldNotReceive('update');

        $this->postJson('/api/v1/profile', [
            'user_id' => self::OTHER,
            'country_id' => 1,
            'gender' => 'other',
            'birth_year' => 1990,
            'set_your_goal' => 5,
        ])->assertForbidden();
    }

    public function test_hobbies_cannot_be_changed_for_another_user(): void
    {
        $this->repository->shouldNotReceive('findByUserId');

        $this->patchJson('/api/v1/profile/activities', [
            'user_id' => self::OTHER,
            'category_ids' => [1, 2, 3, 4, 5],
        ])->assertForbidden();
    }

    private function profile(int $userId): UserProfile
    {
        $profile = (new UserProfile)->forceFill(['id' => $userId + 100, 'user_id' => $userId]);
        $profile->setRelation('user', (new User)->forceFill([
            'id' => $userId,
            'name' => 'User '.$userId,
            'email' => 'user'.$userId.'@example.com',
        ]));
        $profile->setRelation('country', null);
        $profile->setRelation('hobbies', collect());

        return $profile;
    }
}
