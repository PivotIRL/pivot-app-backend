<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPromoCodeBatchTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): Admin
    {
        return Admin::create([
            'name' => 'Promo Admin',
            'email' => uniqid('admin_').'@example.test',
            'password' => bcrypt('password'),
        ]);
    }

    public function test_single_promo_code_creation_keeps_max_redemptions_and_flashes_modal_data(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'admin')->post(route('admin.promo-codes.store'), [
            'creation_mode' => 'single',
            'code' => 'pivot20',
            'discount_percent' => 20,
            'offer_tag' => 'pivot-20-off',
            'max_redemptions' => 5,
            'one_per_user' => 1,
            'active' => 1,
        ]);

        $response->assertRedirect(route('admin.promo-codes.index'));
        $response->assertSessionHas('created_promo_codes', function (array $payload) {
            return $payload['mode'] === 'single'
                && $payload['codes'] === ['PIVOT20']
                && $payload['max_redemptions'] === 5;
        });

        $this->assertDatabaseHas('promo_codes', [
            'code' => 'PIVOT20',
            'batch_id' => null,
            'max_redemptions' => 5,
            'discount_percent' => 20,
            'offer_tag' => 'pivot-20-off',
        ]);
    }

    public function test_multiple_promo_codes_create_individual_single_use_codes_with_shared_batch(): void
    {
        $admin = $this->admin();
        $codes = ['FGCGFHSK', 'DFFCNMSP', 'DHJSJJFR', 'KLMNPQRT', 'WXYZABCD'];

        $response = $this->actingAs($admin, 'admin')->post(route('admin.promo-codes.store'), [
            'creation_mode' => 'multiple',
            'codes' => $codes,
            'discount_percent' => 50,
            'offer_tag' => 'pivot-50-off',
            'max_redemptions' => 5,
            'one_per_user' => 1,
            'active' => 1,
        ]);

        $response->assertRedirect(route('admin.promo-codes.index'));
        $response->assertSessionHas('created_promo_codes', function (array $payload) use ($codes) {
            return $payload['mode'] === 'multiple'
                && $payload['codes'] === $codes
                && $payload['max_redemptions'] === 1;
        });

        $created = PromoCode::query()->whereIn('code', $codes)->orderBy('id')->get();
        $this->assertCount(5, $created);
        $this->assertNotNull($created->first()->batch_id);
        $this->assertCount(1, $created->pluck('batch_id')->unique());

        foreach ($created as $promo) {
            $this->assertSame(1, $promo->max_redemptions);
            $this->assertSame(50, $promo->discount_percent);
            $this->assertSame('pivot-50-off', $promo->offer_tag);
        }
    }

    public function test_multiple_mode_validates_duplicate_and_mismatched_codes(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'admin')->post(route('admin.promo-codes.store'), [
            'creation_mode' => 'multiple',
            'codes' => ['XMAS1111', 'XMAS1111', 'XMAS2222'],
            'discount_percent' => 25,
            'offer_tag' => 'xmas-25',
            'max_redemptions' => 3,
            'active' => 1,
        ]);

        $response->assertSessionHasErrors(['codes.0', 'codes.1']);
        $this->assertDatabaseCount('promo_codes', 0);

        $mismatch = $this->actingAs($admin, 'admin')->post(route('admin.promo-codes.store'), [
            'creation_mode' => 'multiple',
            'codes' => ['XMAS1111', 'XMAS2222'],
            'discount_percent' => 25,
            'offer_tag' => 'xmas-25',
            'max_redemptions' => 4,
            'active' => 1,
        ]);

        $mismatch->assertSessionHasErrors(['codes']);
        $this->assertDatabaseCount('promo_codes', 0);
    }

    public function test_generate_endpoint_creates_random_and_prefixed_8_char_unique_codes(): void
    {
        $admin = $this->admin();

        $randomResponse = $this->actingAs($admin, 'admin')->postJson(route('admin.promo-codes.generate'), [
            'prefix' => '',
            'count' => 5,
        ]);

        $randomResponse->assertOk();
        $randomCodes = $randomResponse->json('codes');
        $this->assertCount(5, $randomCodes);
        $this->assertCount(5, array_unique($randomCodes));
        foreach ($randomCodes as $code) {
            $this->assertSame(8, strlen($code));
            $this->assertMatchesRegularExpression('/^[A-Z0-9_-]+$/', $code);
        }

        $prefixResponse = $this->actingAs($admin, 'admin')->postJson(route('admin.promo-codes.generate'), [
            'prefix' => 'xmas',
            'count' => 5,
        ]);

        $prefixResponse->assertOk();
        $prefixedCodes = $prefixResponse->json('codes');
        $this->assertCount(5, $prefixedCodes);
        $this->assertCount(5, array_unique($prefixedCodes));
        foreach ($prefixedCodes as $code) {
            $this->assertStringStartsWith('XMAS', $code);
            $this->assertSame(8, strlen($code));
            $this->assertMatchesRegularExpression('/^XMAS[0-9]{4}$/', $code);
        }
    }

    public function test_index_groups_multiple_promo_codes_with_nested_rows_and_per_code_uses(): void
    {
        $admin = $this->admin();
        $user = User::create([
            'name' => 'Test Buyer',
            'email' => uniqid('buyer_').'@example.test',
            'password' => bcrypt('password'),
        ]);

        $single = PromoCode::create([
            'code' => 'SINGLE10',
            'batch_id' => null,
            'discount_percent' => 10,
            'offer_tag' => 'single-10',
            'max_redemptions' => 5,
            'active' => true,
        ]);

        $batchId = 'batch-xmas-001';
        $first = PromoCode::create([
            'code' => 'XMAS1001',
            'batch_id' => $batchId,
            'discount_percent' => 30,
            'offer_tag' => 'xmas-30',
            'max_redemptions' => 1,
            'active' => true,
        ]);
        $second = PromoCode::create([
            'code' => 'XMAS1002',
            'batch_id' => $batchId,
            'discount_percent' => 30,
            'offer_tag' => 'xmas-30',
            'max_redemptions' => 1,
            'active' => true,
        ]);
        $third = PromoCode::create([
            'code' => 'XMAS1003',
            'batch_id' => $batchId,
            'discount_percent' => 30,
            'offer_tag' => 'xmas-30',
            'max_redemptions' => 1,
            'active' => true,
        ]);

        PromoCodeRedemption::create([
            'promo_code_id' => $second->id,
            'user_id' => $user->id,
            'product_id' => 'tier_2_android',
            'transaction_id' => 'txn_xmas_1002',
            'status' => 'redeemed',
            'validated_at' => now(),
            'redeemed_at' => now(),
        ]);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.promo-codes.index'));

        $response->assertOk()
            ->assertSee('SINGLE10')
            ->assertSee('0 / 5')
            ->assertSee('XMAS1001')
            ->assertSee('+2 more')
            ->assertSee('XMAS1002')
            ->assertSee('XMAS1003')
            ->assertSee('0 / 1')
            ->assertSee('1 / 1')
            ->assertSee('Total: 1 / 3')
            ->assertViewHas('promoGroups', function ($groups) use ($single, $first, $second, $third) {
                if ($groups->count() !== 2) {
                    return false;
                }

                $batchGroup = $groups->firstWhere('is_batch', true);
                $singleGroup = $groups->firstWhere('is_batch', false);

                return $batchGroup !== null
                    && $singleGroup !== null
                    && $singleGroup['primary']->id === $single->id
                    && $batchGroup['primary']->id === $first->id
                    && $batchGroup['children']->pluck('id')->all() === [$second->id, $third->id]
                    && $batchGroup['total_redeemed'] === 1
                    && $batchGroup['total_max_redemptions'] === 3;
            });
    }
}
