<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Brand;
use App\Models\Manager;
use App\Models\Owner;
use Illuminate\Contracts\Auth\Authenticatable;

final class BrandPolicy
{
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
        if ($user instanceof Owner) {
            return $user->id === $brand->owner_id;
        }

        return $user instanceof Manager
            && $user->owner_id === $brand->owner_id
            && (string) $user->store_id === (string) $brand->store_id;
    }

    /**
     * Owner may rename any of their brands; a manager may rename only
     * brands belonging to their own store.
     */
    public function update(Authenticatable $user, Brand $brand): bool
    {
        return $this->view($user, $brand);
    }

    /** Only the owner (super admin) may remove a brand. */
    public function delete(Authenticatable $user, Brand $brand): bool
    {
        return $user instanceof Owner && $user->id === $brand->owner_id;
    }
}
