<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Models\Supplier;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ContactIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_customer_mobile_lookup_returns_only_current_store_matches(): void
    {
        [$ownerA, $storeA] = $this->store('store-a');
        [$ownerB, $storeB] = $this->store('store-b');

        TenantContext::set($storeA);
        Customer::query()->create($this->customer($ownerA, $storeA, '01711111111', 'Store A Customer'));

        TenantContext::set($storeB);
        Customer::query()->create($this->customer($ownerB, $storeB, '01711111111', 'Store B Customer'));

        TenantContext::clear();

        $response = $this->actingAs($ownerA, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$storeA->id.'&mobile=01711111111')
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame('Store A Customer', $response->json('data.0.name'));
        $this->assertSame($storeA->id, $response->json('data.0.store_id'));
    }

    public function test_duplicate_phone_does_not_auto_merge_and_returns_match_prompt_payload(): void
    {
        [$owner, $store] = $this->store('dup-store');
        TenantContext::set($store);
        Customer::query()->create($this->customer($owner, $store, '01822222222', 'Existing'));

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/customers', [
                'store_id' => $store->id,
                'name' => 'Different Person',
                'mobile' => '01822222222',
            ])
            ->assertStatus(409);

        $response->assertJsonPath('code', 'CUSTOMER_DUPLICATE_MOBILE');
        $this->assertCount(1, $response->json('matches'));
        $this->assertSame('Existing', $response->json('matches.0.name'));
        $this->assertSame(1, Customer::query()->where('store_id', $store->id)->count());
    }

    public function test_suppliers_are_shared_with_managers_but_isolated_per_owner(): void
    {
        [$owner, $store] = $this->store('supplier-store');
        TenantContext::set($store);
        $supplier = Supplier::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Parts Supplier',
            'mobile' => '01933333333',
            'opening_due' => '500.0000',
            'status' => 'active',
        ]);

        // Another owner's supplier must never leak into this owner's list.
        [$otherOwner, $otherStore] = $this->store('supplier-other-store');
        TenantContext::set($otherStore);
        Supplier::query()->create([
            'owner_id' => $otherOwner->id,
            'store_id' => $otherStore->id,
            'name' => 'Other Owner Supplier',
            'mobile' => '01944444444',
            'opening_due' => '900.0000',
            'status' => 'active',
        ]);
        TenantContext::clear();

        $manager = $this->manager($owner, $store);
        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        // Suppliers are owner-wide shared: managers can list their owner's.
        $managerResponse = $this->withToken($token)
            ->getJson('/api/v1/suppliers?store_id='.$store->id)
            ->assertOk();

        $this->assertCount(1, $managerResponse->json('data'));
        $this->assertSame('Parts Supplier', $managerResponse->json('data.0.name'));
        $this->assertSame('500.0000', $managerResponse->json('data.0.opening_due'));

        // But deleting a supplier stays owner-only.
        $this->withToken($token)
            ->deleteJson('/api/v1/suppliers/'.$supplier->id)
            ->assertStatus(403);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id]);

        $ownerResponse = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/suppliers?store_id='.$store->id)
            ->assertOk();

        $this->assertCount(1, $ownerResponse->json('data'));
        $this->assertSame('500.0000', $ownerResponse->json('data.0.opening_due'));
    }

    /**
     * @return array{0: Owner, 1: Store}
     */
    private function store(string $slug): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store '.$slug,
            'slug' => $slug,
            'status' => 'active',
        ]);

        return [$owner, $store];
    }

    private function manager(Owner $owner, Store $store): Manager
    {
        return Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Manager',
            'email' => 'manager-'.$store->id.'@example.test',
            'username' => 'manager-'.$store->id,
            'password_hash' => Hash::make('password'),
            'must_change_password' => false,
            'status' => 'active',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function customer(Owner $owner, Store $store, string $mobile, string $name): array
    {
        return [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'mobile' => $mobile,
            'status' => 'active',
        ];
    }
}
