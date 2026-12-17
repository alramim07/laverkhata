<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DomainRecord;
use App\Models\Owner;
use App\Models\Product;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenancyIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();

        parent::tearDown();
    }

    public function test_scope_hides_other_stores(): void
    {
        $ownerA = Owner::factory()->create();
        $ownerB = Owner::factory()->create();
        $storeA = Store::factory()->for($ownerA)->create();
        $storeB = Store::factory()->for($ownerB)->create();

        Product::factory()->for($storeA)->create(['name' => 'secret-a']);
        Product::factory()->for($storeB)->create(['name' => 'secret-b']);

        TenantContext::set($storeB);
        $foreignProductId = Product::firstOrFail()->id;

        TenantContext::set($storeA);

        $this->assertSame(['secret-a'], Product::pluck('name')->all());
        $this->assertNull(Product::find($foreignProductId));
    }

    public function test_queries_fail_closed_without_a_tenant_context(): void
    {
        $store = Store::factory()->for(Owner::factory())->create();
        Product::factory()->for($store)->create(['name' => 'hidden']);

        TenantContext::clear();

        $this->assertSame([], Product::pluck('name')->all());
    }

    public function test_hostname_resolution_fails_closed(): void
    {
        $store = Store::factory()->for(Owner::factory())->create();

        DomainRecord::create([
            'store_id' => $store->id,
            'owner_id' => $store->owner_id,
            'host' => 'shop.example.test',
            'status' => 'active',
        ]);

        DomainRecord::create([
            'store_id' => $store->id,
            'owner_id' => $store->owner_id,
            'host' => 'suspended.example.test',
            'status' => 'suspended',
        ]);

        $this->assertNull(DomainRecord::resolveByHost('unknown.example.com'));
        $this->assertNull(DomainRecord::resolveByHost('suspended.example.test'));
        $this->assertSame(
            'shop.example.test',
            DomainRecord::resolveByHost('SHOP.Example.Test.')?->host,
        );
    }
}
