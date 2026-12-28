<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Owner;
use App\Models\PlatformConfig;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::clear();
        PlatformConfig::set('upgrade_contact_number', '+8801712345678');
    }

    public function test_first_store_is_created_and_second_returns_upgrade_payload(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/stores', ['name' => 'First Shop', 'slug' => 'first-shop'])
            ->assertCreated()
            ->assertJson(['name' => 'First Shop', 'slug' => 'first-shop']);

        $this->assertSame(1, $owner->fresh()->store_count);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/stores', ['name' => 'Second Shop'])
            ->assertStatus(403)
            ->assertJson([
                'code' => 'STORE_LIMIT_REACHED',
                'message' => 'Please Pay Laverkhata for Another Store',
                'count' => 1,
                'limit' => 1,
                'contact_number' => '+8801712345678',
            ]);
    }

    public function test_raising_the_limit_allows_a_second_store(): void
    {
        $owner = $this->owner(['store_limit' => 2]);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/stores', ['name' => 'One'])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/stores', ['name' => 'Two'])->assertCreated();

        $this->assertSame(2, $owner->fresh()->store_count);
        $this->assertSame(2, $owner->fresh()->stores()->count());
    }

    public function test_same_slug_is_idempotent_and_does_not_increment_the_count(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/stores', ['name' => 'First', 'slug' => 'Main'])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/stores', ['name' => 'First Again', 'slug' => 'main'])->assertCreated();

        $this->assertSame(1, $owner->fresh()->store_count);
        $this->assertSame(1, $owner->fresh()->stores()->count());
    }

    public function test_unauthenticated_store_creation_is_rejected(): void
    {
        $this->postJson('/api/v1/stores', ['name' => 'Crafted'])->assertStatus(401);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function owner(array $attributes = []): Owner
    {
        return Owner::factory()->create(array_merge([
            'store_limit' => 1,
            'store_count' => 0,
            'must_change_password' => false,
        ], $attributes));
    }
}
