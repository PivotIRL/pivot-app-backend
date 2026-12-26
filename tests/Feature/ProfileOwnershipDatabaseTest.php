<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Hobby;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Profile ownership against real tables.
 *
 * WARNING: RefreshDatabase wipes the configured database. Run only against a disposable one.
 */
class ProfileOwnershipDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_another_users_profile_account_and_subscription_stay_untouched(): void
    {
        $me = $this->makeUser();
        $victim = $this->makeUser();
        $country = $this->makeCountry();
        $this->makeProfile($victim, $country);
        $tierId = DB::table('tier')->insertGetId(['name' => '3', 'created_at' => now(), 'updated_at' => now()]);
        Subscription::create(['user_id' => $victim->id, 'tier_id' => $tierId, 'active' => true]);
        $email = $victim->email;

        Sanctum::actingAs($me);

        $this->getJson('/api/v1/profile')->assertOk()->assertJsonCount(0);
        $this->getJson("/api/v1/profile/{$victim->id}")->assertNotFound();
        $this->putJson("/api/v1/profile/{$victim->id}", ['email' => 'attacker@example.com'])->assertNotFound();
        $this->deleteJson("/api/v1/profile/{$victim->id}")->assertNotFound();
        $this->postJson('/api/v1/profile', $this->payload($victim, $country))->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $victim->id, 'email' => $email]);
        $this->assertDatabaseHas('user_profiles', ['user_id' => $victim->id, 'gender' => 'female']);
        $this->assertDatabaseHas('subscriptions', ['user_id' => $victim->id, 'tier_id' => $tierId]);
    }

    public function test_i_can_create_read_update_and_delete_my_own_profile(): void
    {
        $me = $this->makeUser();
        $country = $this->makeCountry();
        DB::table('tier')->insert(['id' => 1, 'name' => '1', 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs($me);

        $this->postJson('/api/v1/profile', $this->payload($me, $country))->assertCreated();
        $this->getJson("/api/v1/profile/{$me->id}")->assertOk();
        $this->putJson("/api/v1/profile/{$me->id}", ['name' => 'Renamed', 'gender' => 'male'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $me->id, 'name' => 'Renamed']);
        $this->assertDatabaseHas('user_profiles', ['user_id' => $me->id, 'gender' => 'male']);
        $this->deleteJson("/api/v1/profile/{$me->id}")->assertOk();
        $this->assertDatabaseMissing('user_profiles', ['user_id' => $me->id]);
    }

    public function test_hobbies_change_only_for_me(): void
    {
        $me = $this->makeUser();
        $victim = $this->makeUser();
        $country = $this->makeCountry();
        $this->makeProfile($me, $country);
        $this->makeProfile($victim, $country);
        $ids = collect(range(1, 5))
            ->map(fn (int $i) => Hobby::create(['name' => "Hobby {$i}", 'active' => true])->id)
            ->all();

        Sanctum::actingAs($me);

        $this->patchJson('/api/v1/profile/activities', ['user_id' => $victim->id, 'category_ids' => $ids])
            ->assertForbidden();
        $this->assertDatabaseMissing('user_hobbies', ['user_id' => $victim->id]);

        $this->patchJson('/api/v1/profile/activities', ['user_id' => $me->id, 'category_ids' => $ids])
            ->assertOk();
        $this->assertSame(5, DB::table('user_hobbies')->where('user_id', $me->id)->count());
    }

    public function test_creating_a_profile_for_a_user_without_one_cannot_reset_their_paid_subscription(): void
    {
        $me = $this->makeUser();
        $victim = $this->makeUser();
        $country = $this->makeCountry();
        // Tier 1 exists so that an unprotected request would really reset the subscription to it.
        DB::table('tier')->insert([
            ['id' => 1, 'name' => '1', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => '3', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('subscriptions')->insert([
            'user_id' => $victim->id,
            'tier_id' => 3,
            'type' => 'paid',
            'environment' => 'production',
            'active' => true,
            'store' => 'app_store',
            'product_id' => 'premium_yearly',
            'revenuecat_user_id' => 'rc-victim',
            'started_at' => now()->subMonth(),
            'expires_at' => now()->addYear(),
            'created_at' => now()->subMonth(),
            'updated_at' => now()->subMonth(),
        ]);
        $before = (array) DB::table('subscriptions')->where('user_id', $victim->id)->first();

        Sanctum::actingAs($me);

        $this->postJson('/api/v1/profile', $this->payload($victim, $country))->assertForbidden();

        $this->assertSame($before, (array) DB::table('subscriptions')->where('user_id', $victim->id)->first());
        $this->assertSame(1, DB::table('subscriptions')->where('user_id', $victim->id)->count());
        $this->assertDatabaseMissing('user_profiles', ['user_id' => $victim->id]);
    }

    public function test_the_list_returns_only_my_profile_from_the_real_tables_in_the_same_format(): void
    {
        $other = $this->makeUser();
        $me = $this->makeUser();
        $country = $this->makeCountry();
        // The other profile comes first, so returning the first or every row would fail.
        $this->makeProfile($other, $country);
        $this->makeProfile($me, $country);

        Sanctum::actingAs($me);

        $response = $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.email', $me->email)
            ->assertJsonPath('0.user_name', $me->name)
            ->assertJsonPath('0.country_name', 'Testland')
            ->assertDontSee($other->email);

        // A plain list with no wrapper, holding the same fields as before.
        $body = $response->json();
        $this->assertTrue(array_is_list($body));
        $this->assertSame([
            'user_name',
            'email',
            'country_name',
            'gender',
            'birth_year',
            'age',
            'set_your_goal',
            'Set_your_goal_minutes',
            'category_ids',
            'category',
            'onboarding_completed',
        ], array_keys($body[0]));
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'User '.Str::random(6),
            'email' => Str::lower(Str::random(10)).'@example.com',
            'password' => 'password',
        ]);
    }

    private function makeCountry(): Country
    {
        return Country::create(['iso_code' => 'TL', 'name' => 'Testland', 'default_locale' => 'en', 'is_active' => true]);
    }

    private function makeProfile(User $user, Country $country): UserProfile
    {
        return UserProfile::create([
            'user_id' => $user->id,
            'country_id' => $country->id,
            'gender' => 'female',
            'birth_year' => 1990,
        ]);
    }

    private function payload(User $user, Country $country): array
    {
        return [
            'user_id' => $user->id,
            'country_id' => $country->id,
            'gender' => 'female',
            'birth_year' => 1990,
            'set_your_goal' => 5,
        ];
    }
}
