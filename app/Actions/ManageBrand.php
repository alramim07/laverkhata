<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Brand;
use App\Models\Manager;
use App\Models\Owner;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class ManageBrand
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    /**
     * Create an owner-wide brand. The owner creates it once with no
     * store; a manager creates it for their store's owner, so it is
     * immediately shared with every store of that owner.
     *
     * Re-adding a previously removed (soft-deleted) name restores that
     * row instead of inserting a duplicate, because the database keeps
     * one row per owner + name.
     */
    public function create(Owner|Manager $actor, string $name): Brand
    {
        $ownerId = $this->ownerIdFor($actor);
        $cleanName = Brand::cleanName($name);

        $removed = Brand::query()
            ->onlyTrashed()
            ->forOwner($ownerId)
            ->whereRaw('LOWER(name) = ?', [Brand::normalizeName($cleanName)])
            ->first();

        if ($removed !== null) {
            $removed->restore();
            $removed->update(['name' => $cleanName, 'status' => 'active']);
            $brand = $removed;
        } else {
            $brand = Brand::query()->create([
                'owner_id' => $ownerId,
                'name' => $cleanName,
                'status' => 'active',
            ]);
        }

        $this->auditLogger->record('brand.created', 'brand', $brand->id, null, [
            'name' => $brand->name,
            'owner_id' => $ownerId,
            'store_id' => $actor instanceof Manager ? $actor->store_id : null,
        ]);

        return $brand;
    }

    /** Rename a brand. Owner: any of their brands. Manager: their owner's brands. */
    public function update(Owner|Manager $actor, Brand $brand, string $name): Brand
    {
        if ($this->ownerIdFor($actor) !== (string) $brand->owner_id) {
            throw new AuthorizationException('You may not edit this brand.');
        }

        $before = ['name' => $brand->name];
        $brand->update(['name' => Brand::cleanName($name)]);

        $this->auditLogger->record('brand.updated', 'brand', $brand->id, $before, [
            'name' => $brand->name,
            'owner_id' => $brand->owner_id,
        ]);

        return $brand;
    }

    public function archive(Owner $owner, Brand $brand): Brand
    {
        if ((string) $brand->owner_id !== (string) $owner->id) {
            throw new AuthorizationException('You may not archive this brand.');
        }

        if ($brand->isInUse()) {
            throw new InvalidArgumentException('BRAND_IN_USE');
        }

        $before = ['name' => $brand->name, 'status' => $brand->status];
        $brand->archive();

        $this->auditLogger->record('brand.archived', 'brand', $brand->id, $before, [
            'status' => 'archived',
            'owner_id' => $brand->owner_id,
        ]);

        return $brand;
    }

    private function ownerIdFor(Owner|Manager $actor): string
    {
        if ($actor instanceof Owner) {
            return (string) $actor->id;
        }

        // Manager rows may have a null owner_id (older records): fall
        // back to the owner of the manager's store, like suppliers.
        $ownerId = $actor->owner_id ?? $actor->store?->owner_id;
        if ($ownerId === null) {
            throw new AuthorizationException('You may not manage brands.');
        }

        return (string) $ownerId;
    }
}
