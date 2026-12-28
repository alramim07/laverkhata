<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Models\TillSession;
use App\Policies\ManagerPolicy;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ManagerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::clear();
        Gate::policy(Manager::class, ManagerPolicy::class);
    }

    public function test_owner_creates_a_manager_with_hashed_pin_and_password(): void
    {
        $owner = $this->owner();
        $store = $this->store($owner);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/managers', [
            'store_id' => $store->id,
            'name' => 'Saleh Ahmed',
            'email' => 'saleh@example.test',
            'username' => 'saleh',
            'password' => 'manager-pass',
            'pin' => '7392',
        ])->assertCreated()->assertJsonPath('username', 'saleh');

        $manager = Manager::query()->firstOrFail();
        $this->assertTrue(Hash::check('manager-pass', $manager->password_hash));
        $this->assertTrue(Hash::check('7392', $manager->pin_hash));
        // Credentials are set by the Super Admin, so no forced change.
        $this->assertFalse($manager->must_change_password);
        $this->assertSame($store->id, $manager->store_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'manager.created']);
    }

    public function test_weak_or_duplicate_pin_is_rejected_with_422_not_500(): void
    {
        $owner = $this->owner();
        $store = $this->store($owner);

        $payload = [
            'store_id' => $store->id,
            'name' => 'Saleh Ahmed',
            'email' => 'saleh@example.test',
            'username' => 'saleh',
            'password' => 'manager-pass',
            'pin' => '1234',
        ];

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/managers', $payload)
            ->assertStatus(422)
            ->assertJsonPath('message', 'This PIN is too easy to guess. Please choose a different PIN.');
        $this->assertSame(0, Manager::query()->count());

        $payload['pin'] = '7392';
        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/managers', $payload)->assertCreated();

        // Same PIN for a second manager in the same store: the till
        // identifies managers by PIN alone, so this must also be a 422.
        $payload['email'] = 'rahim@example.test';
        $payload['username'] = 'rahim';
        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/managers', $payload)
            ->assertStatus(422)
            ->assertJsonPath('message', 'This PIN is already used by another manager in this store.');
        $this->assertSame(1, Manager::query()->count());
    }

    public function test_manager_cannot_call_owner_endpoints(): void
    {
        $owner = $this->owner();
        $store = $this->store($owner);
        $manager = $this->manager($owner, $store);

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/api/v1/stores', ['name' => 'Forbidden'])->assertStatus(403);
        // Managers have their own /me (role=manager); it is not owner-only.
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('role', 'manager');

        $this->assertTrue(Gate::forUser($manager)->denies('manage', Manager::class));
    }

    public function test_switching_by_pin_attributes_the_new_session_to_the_manager(): void
    {
        $owner = $this->owner();
        $store = $this->store($owner);
        $manager = $this->manager($owner, $store, '4321');

        $previous = TillSession::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'user_type' => $owner::class,
            'user_id' => $owner->id,
            'cart_json' => [['sku' => 'OLD']],
            'started_at' => now()->subMinute(),
        ]);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/till/switch', [
            'store_id' => $store->id,
            'pin' => '4321',
        ])->assertOk()->assertJsonPath('user_id', $manager->id);

        $active = TillSession::query()->whereNull('ended_at')->firstOrFail();
        $this->assertSame($manager->id, $active->user_id);
        $this->assertSame($manager::class, $active->user_type);
        $this->assertSame([], $active->cart_json);
        $this->assertNotNull($previous->fresh()->ended_at);

        $started = AuditLog::query()->where('action', 'till.session_started')->firstOrFail();
        $this->assertSame($manager->id, $started->actor_id);
    }

    public function test_pin_alone_does_not_authorize_owner_actions(): void
    {
        $owner = $this->owner();
        $store = $this->store($owner);
        $manager = $this->manager($owner, $store, '9999');

        $this->postJson('/api/v1/managers', [
            'store_id' => $store->id,
            'name' => 'Crafted',
            'email' => 'crafted@example.test',
            'username' => 'crafted',
            'pin' => '9999',
        ])->assertStatus(401);

        $this->assertTrue(Gate::forUser($manager)->denies('delete', $manager));
        $this->assertSame(0, Manager::query()->where('username', 'crafted')->count());
    }

    public function test_keep_cart_setting_carries_the_cart_across_a_switch(): void
    {
        $owner = $this->owner();
        $store = $this->store($owner, ['keep_cart' => true]);
        $this->manager($owner, $store, '5555');

        TillSession::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'user_type' => $owner::class,
            'user_id' => $owner->id,
            'cart_json' => [['sku' => 'KEEP']],
            'started_at' => now()->subMinute(),
        ]);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/till/switch', [
            'store_id' => $store->id,
            'pin' => '5555',
        ])->assertOk();

        $this->assertSame([['sku' => 'KEEP']], TillSession::query()->whereNull('ended_at')->firstOrFail()->cart_json);
    }

    private function owner(): Owner
    {
        return Owner::factory()->create([
            'store_limit' => 5,
            'store_count' => 0,
            'must_change_password' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function store(Owner $owner, array $settings = []): Store
    {
        return Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Main',
            'slug' => 'main',
            'status' => 'active',
            'settings_json' => $settings,
        ]);
    }

    private function manager(Owner $owner, Store $store, string $pin = '1234'): Manager
    {
        return Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Saleh',
            'email' => 'saleh-'.$store->id.'@example.test',
            'username' => 'saleh-'.$store->id,
            'password_hash' => Hash::make('password'),
            'pin_hash' => Hash::make($pin),
            'must_change_password' => true,
        ]);
    }
}
