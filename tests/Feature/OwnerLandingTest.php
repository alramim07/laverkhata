<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OwnerLandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_owner_summary_returns_zeroes_and_empty_store_list(): void
    {
        $owner = Owner::factory()->create([
            'store_limit' => 1,
            'store_count' => 0,
            'must_change_password' => false,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/owner/summary')
            ->assertOk()
            ->assertJson([
                'stores' => 0,
                'stock_items' => 0,
                'brands' => 0,
                'today_sales' => '0.0000',
                'today_expenses' => '0.0000',
                'store_list' => [],
            ]);
    }

    public function test_owner_summary_includes_store_list_with_manager_count(): void
    {
        $owner = Owner::factory()->create([
            'store_limit' => 2,
            'store_count' => 1,
            'must_change_password' => false,
        ]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Main Shop',
            'slug' => 'main-shop',
            'status' => 'active',
        ]);
        Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Saleh',
            'email' => 'saleh@example.test',
            'username' => 'saleh',
            'password_hash' => Hash::make('password'),
            'pin_hash' => Hash::make('1234'),
            'must_change_password' => false,
            'status' => 'active',
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/owner/summary')
            ->assertOk()
            ->assertJsonPath('stores', 1)
            ->assertJsonPath('stock_items', 0)
            ->assertJsonPath('brands', 0)
            ->assertJsonPath('today_sales', '0.0000')
            ->assertJsonPath('today_expenses', '0.0000');

        $this->assertSame('Main Shop', $response->json('store_list.0.name'));
        $this->assertSame(1, $response->json('store_list.0.manager_count'));
    }
}
