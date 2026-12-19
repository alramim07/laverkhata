<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuditViewerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_manager_cannot_read_audit_log(): void
    {
        [$owner, $store, $manager] = $this->fixture('audit-manager');

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/audit?store_id='.$store->id)
            ->assertStatus(401);
    }

    public function test_owner_can_read_audit_log(): void
    {
        [$owner, $store] = $this->fixture('audit-owner');

        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/audit?store_id='.$store->id)
            ->assertOk()
            ->assertJsonStructure(['data' => []]);
    }

    public function test_settings_update_writes_audit_row(): void
    {
        [$owner, $store] = $this->fixture('settings-audit');

        $response = $this->actingAs($owner, 'sanctum')->postJson('/api/v1/settings', [
            'store_id' => $store->id,
            'vat_rate' => '0.0500',
            'discount_cap_percent' => '10.0000',
            'warranty_months_default' => 12,
            'invoice_prefix' => 'INV',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'setting.update',
            'entity_type' => 'store_settings',
            'entity_id' => $store->id,
        ]);
    }

    public function test_manager_cannot_update_settings(): void
    {
        [$owner, $store, $manager] = $this->fixture('settings-manager');

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/api/v1/settings', [
            'store_id' => $store->id,
            'vat_rate' => '0.0500',
        ])->assertStatus(401);
    }

    /**
     * @return array{0:Owner,1:Store,2:Manager}
     */
    private function fixture(string $slug): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store '.$slug,
            'slug' => $slug,
            'status' => 'active',
        ]);
        TenantContext::set($store);

        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Staff',
            'email' => $slug.'@example.test',
            'username' => $slug,
            'password_hash' => Hash::make('password'),
            'must_change_password' => false,
        ]);

        return [$owner, $store, $manager];
    }
}
