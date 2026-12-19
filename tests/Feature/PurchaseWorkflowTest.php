<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Purchase\PurchaseState;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Purchase;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PurchaseWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_manager_cannot_approve_purchase(): void
    {
        [$owner, $store] = $this->store('p1');
        $manager = $this->manager($owner, $store);
        $purchase = $this->draft($owner, $store);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/purchases/'.$purchase->id.'/submit?store_id='.$store->id)->assertOk();

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson('/api/v1/purchases/'.$purchase->id.'/approve?store_id='.$store->id)
            ->assertStatus(401);

        $this->assertSame(PurchaseState::PendingApproval->value, $purchase->fresh()->status);
    }

    public function test_owner_cannot_finalize_before_receiving(): void
    {
        [$owner, $store] = $this->store('p2');
        $purchase = $this->draft($owner, $store);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/purchases/'.$purchase->id.'/submit?store_id='.$store->id)->assertOk();
        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/purchases/'.$purchase->id.'/approve?store_id='.$store->id)->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/purchases/'.$purchase->id.'/finalize?store_id='.$store->id)
            ->assertStatus(409);

        $this->assertSame(PurchaseState::ApprovedAwaitingReceipt->value, $purchase->fresh()->status);
    }

    public function test_illegal_transition_throws(): void
    {
        $this->expectException(\DomainException::class);
        PurchaseState::Draft->assertCanTransitionTo(PurchaseState::Finalized);
    }

    private function draft(Owner $owner, Store $store): Purchase
    {
        TenantContext::set($store);

        return Purchase::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'supplier_name' => 'Supplier',
            'status' => PurchaseState::Draft->value,
            'expected_quantity' => 10,
            'received_quantity' => 0,
        ]);
    }

    /**
     * @return array{0:Owner,1:Store}
     */
    private function store(string $slug): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create(['owner_id' => $owner->id, 'name' => 'Store '.$slug, 'slug' => $slug, 'status' => 'active']);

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
}
