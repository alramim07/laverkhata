<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Purchase\PurchaseState;
use App\Models\Manager;
use App\Models\Notification;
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
            ->assertStatus(403);

        $this->assertSame(PurchaseState::PendingApproval->value, $purchase->fresh()->status);
    }

    public function test_manager_submits_purchase_request_pending_until_owner_approves(): void
    {
        [$owner, $store] = $this->store('p3');
        [, $otherStore] = $this->store('p4');
        $manager = $this->manager($owner, $store);
        $token = $manager->createToken('staff')->plainTextToken;

        // Tampered store_id is ignored: forced to the manager's own store.
        $response = $this->withToken($token)->postJson('/api/v1/purchases', [
            'store_id' => $otherStore->id,
            'supplier_name' => 'Dealer',
            'expected_quantity' => 1,
            'invoice_no' => 'INV-MGR-1',
            'items' => [[
                'productName' => 'Test Phone',
                'brand' => null,
                'brand_id' => null,
                'color' => 'Black',
                'imei' => '',
                'qty' => 1,
                'cost' => '100',
                'sale' => '150',
            ]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', PurchaseState::PendingApproval->value)
            ->assertJsonPath('data.store_id', $store->id);
        $purchaseId = $response->json('data.id');

        // No stock before owner confirmation.
        $this->assertDatabaseCount('products', 0);

        // Manager sees it in their own list (Pending/Rejected List source).
        $this->withToken($token)
            ->getJson('/api/v1/purchases?store_id='.$otherStore->id)
            ->assertOk()
            ->assertJsonPath('data.0.id', $purchaseId);

        // Owner approval posts it into that store's stock.
        $this->app['auth']->forgetGuards();
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/purchases/'.$purchaseId.'/approve', ['store_id' => $store->id])
            ->assertOk()
            ->assertJsonPath('data.status', PurchaseState::ApprovedAwaitingReceipt->value);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_manager_purchase_request_notifies_owner_across_stores_not_manager(): void
    {
        [$owner, $store] = $this->store('mainstore');
        $store->update(['name' => 'Main Store']);
        $otherStore = Store::query()->create([
            'owner_id' => $owner->id, 'name' => 'Second Store', 'slug' => 'secondstore', 'status' => 'active',
        ]);
        $manager = $this->manager($owner, $store);
        $token = $manager->createToken('staff')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/purchases', [
            'supplier_name' => 'Dealer',
            'expected_quantity' => 1,
            'invoice_no' => 'INV-NOTIF-1',
            'items' => [['productName' => 'Test Phone', 'qty' => 1, 'cost' => '100', 'sale' => '150']],
        ]);
        $response->assertCreated();
        $purchaseId = $response->json('data.id');

        // Real store name, not the slug, in the owner-audience message.
        $this->assertDatabaseHas('notifications', [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'type' => 'purchase_pending',
            'message' => 'Main Store add 1 Product sent for Super Admin approval.',
        ]);

        // Manager must not receive the owner-audience notification.
        $this->withToken($token)->getJson('/api/v1/notifications')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($token)->getJson('/api/v1/notifications?store_id='.$store->id)
            ->assertOk()->assertJsonCount(0, 'data');

        // Super Admin sees it with no store context (cross-store list),
        // filtered by slug, but not when filtering to another store.
        $this->app['auth']->forgetGuards();
        $ownerList = $this->actingAs($owner, 'sanctum')->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'purchase_pending')
            ->assertJsonPath('data.0.store_name', 'Main Store')
            ->assertJsonPath('data.0.message', 'Main Store add 1 Product sent for Super Admin approval.');
        $notificationId = $ownerList->json('data.0.id');

        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/notifications?store_id=mainstore')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/notifications?store_id='.$otherStore->id)
            ->assertOk()->assertJsonCount(0, 'data');

        // Manager cannot mark the owner's notification as read; the
        // owner can, without sending a store_id.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/notifications/'.$notificationId.'/read')
            ->assertStatus(404);
        $this->app['auth']->forgetGuards();
        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/notifications/'.$notificationId.'/read')
            ->assertOk()->assertJsonPath('data.id', $notificationId);

        // After approval the manager gets their own notification and the
        // owner list still does not contain the manager-audience row.
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/purchases/'.$purchaseId.'/approve', ['store_id' => $store->id])
            ->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/notifications')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'purchase_pending');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/notifications')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'purchase_approved');
    }

    public function test_manager_sees_approve_and_reject_notifications_not_owner_only_rows(): void
    {
        [$owner, $store] = $this->store('decisionstore');
        $store->update(['name' => 'Main Store']);
        $otherStore = Store::query()->create([
            'owner_id' => $owner->id, 'name' => 'Second Store', 'slug' => 'decisionsecond', 'status' => 'active',
        ]);
        $manager = $this->manager($owner, $store);
        $token = $manager->createToken('staff')->plainTextToken;

        $submit = function (string $invoiceNo) use ($token): string {
            $response = $this->withToken($token)->postJson('/api/v1/purchases', [
                'supplier_name' => 'Dealer',
                'expected_quantity' => 1,
                'invoice_no' => $invoiceNo,
                'items' => [['productName' => 'Test Phone', 'qty' => 1, 'cost' => '100', 'sale' => '150']],
            ]);
            $response->assertCreated();

            return (string) $response->json('data.id');
        };
        $approvedId = $submit('INV-APPROVE-1');
        $rejectedId = $submit('INV-REJECT-1');

        $this->app['auth']->forgetGuards();
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/purchases/'.$approvedId.'/approve', ['store_id' => $store->id])
            ->assertOk();
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/purchases/'.$rejectedId.'/reject', ['store_id' => $store->id, 'reason' => 'Price does not match.'])
            ->assertOk();

        // Clear English manager messages with store name + invoice no.
        $this->assertDatabaseHas('notifications', [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'type' => 'purchase_approved',
            'message' => 'Your purchase for Main Store (Invoice INV-APPROVE-1) was approved by Super Admin. Products have been added to stock.',
        ]);
        $this->assertDatabaseHas('notifications', [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'type' => 'purchase_rejected',
            'message' => 'Your purchase for Main Store (Invoice INV-REJECT-1) was rejected by Super Admin. Remarks: Price does not match.',
        ]);

        // Legacy rows with no audience in meta_json: known types still
        // go only to their own audience, and another store's manager
        // notification must never reach this manager.
        TenantContext::set($store);
        $legacyApproved = Notification::query()->create([
            'owner_id' => $owner->id, 'store_id' => $store->id,
            'type' => 'purchase_approved', 'message' => 'Legacy approved.', 'meta_json' => null,
        ]);
        $legacyOwnerOnly = Notification::query()->create([
            'owner_id' => $owner->id, 'store_id' => $store->id,
            'type' => 'cash_difference_alert', 'message' => 'Legacy owner alert.',
        ]);
        TenantContext::set($otherStore);
        $otherStoreNotification = Notification::query()->create([
            'owner_id' => $owner->id, 'store_id' => $otherStore->id,
            'type' => 'purchase_rejected', 'message' => 'Other store rejected.',
            'meta_json' => ['audience' => 'manager'],
        ]);
        TenantContext::clear();

        // Manager is forced to their own store even with a tampered
        // store_id: approve + reject + legacy manager row only, never
        // the owner purchase_pending / owner-alert rows.
        $this->app['auth']->forgetGuards();
        $managerList = $this->withToken($token)
            ->getJson('/api/v1/notifications?store_id='.$otherStore->id)
            ->assertOk()
            ->assertJsonCount(3, 'data');
        $managerTypes = collect($managerList->json('data'))->pluck('type')->sort()->values()->all();
        $this->assertSame(['purchase_approved', 'purchase_approved', 'purchase_rejected'], $managerTypes);
        $managerMessages = collect($managerList->json('data'))->pluck('message')->all();
        $this->assertContains('Your purchase for Main Store (Invoice INV-APPROVE-1) was approved by Super Admin. Products have been added to stock.', $managerMessages);
        $this->assertContains('Your purchase for Main Store (Invoice INV-REJECT-1) was rejected by Super Admin. Remarks: Price does not match.', $managerMessages);
        $approvedNotificationId = collect($managerList->json('data'))
            ->firstWhere('message', 'Your purchase for Main Store (Invoice INV-APPROVE-1) was approved by Super Admin. Products have been added to stock.')['id'];

        // Owner sees only owner-audience rows: the two purchase_pending
        // requests plus the legacy owner alert, not approve/reject.
        $this->app['auth']->forgetGuards();
        $ownerList = $this->actingAs($owner, 'sanctum')->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(3, 'data');
        $ownerTypes = collect($ownerList->json('data'))->pluck('type')->sort()->values()->all();
        $this->assertSame(['cash_difference_alert', 'purchase_pending', 'purchase_pending'], $ownerTypes);
        $ownerNotificationId = collect($ownerList->json('data'))->firstWhere('type', 'purchase_pending')['id'];

        // Manager can mark their own decision notification as read,
        // but not an owner-only row or another store's row.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/notifications/'.$approvedNotificationId.'/read')
            ->assertOk()->assertJsonPath('data.id', $approvedNotificationId);
        $this->withToken($token)->postJson('/api/v1/notifications/'.$legacyApproved->id.'/read')
            ->assertOk();
        $this->withToken($token)->postJson('/api/v1/notifications/'.$ownerNotificationId.'/read')
            ->assertStatus(404);
        $this->withToken($token)->postJson('/api/v1/notifications/'.$legacyOwnerOnly->id.'/read')
            ->assertStatus(404);
        $this->withToken($token)->postJson('/api/v1/notifications/'.$otherStoreNotification->id.'/read')
            ->assertStatus(404);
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
