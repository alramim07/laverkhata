<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Brand;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class ManageBrand
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function create(Owner $owner, Store $store, string $name): Brand
    {
        $this->assertStoreOwnership($owner, $store);

        $brand = Brand::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => trim($name),
            'status' => 'active',
        ]);

        $this->auditLogger->record('brand.created', 'brand', $brand->id, null, [
            'name' => $brand->name,
            'store_id' => $store->id,
        ]);

        return $brand;
    }

    public function archive(Owner $owner, Brand $brand): Brand
    {
        if ($brand->owner_id !== $owner->id) {
            throw new AuthorizationException('You may not archive this brand.');
        }

        if ($brand->products()->exists()) {
            throw new InvalidArgumentException('BRAND_IN_USE');
        }

        $before = ['name' => $brand->name, 'status' => $brand->status];
        $brand->archive();

        $this->auditLogger->record('brand.archived', 'brand', $brand->id, $before, [
            'status' => 'archived',
        ]);

        return $brand;
    }

    private function assertStoreOwnership(Owner $owner, Store $store): void
    {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }
    }
}
