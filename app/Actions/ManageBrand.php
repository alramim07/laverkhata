<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Brand;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class ManageBrand
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    /**
     * Owner may add a brand to any of their stores; a manager may add
     * one only to their own store (same rule as suppliers).
     */
    public function create(Owner|Manager $actor, Store $store, string $name): Brand
    {
        $this->assertActorCanManageStore($actor, $store);

        $brand = Brand::query()->create([
            'owner_id' => $store->owner_id,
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

    /** Rename a brand. Owner: any of their stores. Manager: own store only. */
    public function update(Owner|Manager $actor, Brand $brand, string $name): Brand
    {
        if ($actor instanceof Owner && $brand->owner_id !== $actor->id) {
            throw new AuthorizationException('You may not edit this brand.');
        }
        if ($actor instanceof Manager
            && ($actor->owner_id !== $brand->owner_id
                || (string) $actor->store_id !== (string) $brand->store_id)) {
            throw new AuthorizationException('You may not edit this brand.');
        }

        $before = ['name' => $brand->name];
        $brand->update(['name' => trim($name)]);

        $this->auditLogger->record('brand.updated', 'brand', $brand->id, $before, [
            'name' => $brand->name,
            'store_id' => $brand->store_id,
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

    private function assertActorCanManageStore(Owner|Manager $actor, Store $store): void
    {
        if ($actor instanceof Owner && $store->owner_id !== $actor->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }
        if ($actor instanceof Manager
            && ($actor->owner_id !== $store->owner_id
                || (string) $actor->store_id !== (string) $store->id)) {
            throw new AuthorizationException('You may only manage brands for your own store.');
        }
    }
}
