<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Brand;
use App\Models\Manager;
use App\Models\Owner;
use Illuminate\Contracts\Auth\Authenticatable;

final class BrandPolicy
{
    /** Brands are shared owner-wide: owner and managers both see the list. */
    public function viewAny(Authenticatable $user): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }

    /** Owner (super admin) and store managers may both add a brand. */
    public function create(Authenticatable $user): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }

    public function view(Authenticatable $user, Brand $brand): bool
    {
        return $this->ownerIdFor($user) !== null
            && $this->ownerIdFor($user) === (string) $brand->owner_id;
    }

    /**
     * Owner may rename any of their brands; a manager may rename any
     * brand of their owner (brands are owner-wide, not per store).
     */
    public function update(Authenticatable $user, Brand $brand): bool
    {
        return $this->view($user, $brand);
    }

    /** Only the owner (super admin) may remove a brand. */
    public function delete(Authenticatable $user, Brand $brand): bool
    {
        return $user instanceof Owner && (string) $user->id === (string) $brand->owner_id;
    }

    private function ownerIdFor(Authenticatable $user): ?string
    {
        if ($user instanceof Owner) {
            return (string) $user->id;
        }

        if ($user instanceof Manager) {
            // Manager rows may have a null owner_id (older records): fall
            // back to the owner of the manager's store, like suppliers.
            $ownerId = $user->owner_id ?? $user->store?->owner_id;

            return $ownerId !== null ? (string) $ownerId : null;
        }

        return null;
    }
}
