<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\Supplier;
use Illuminate\Contracts\Auth\Authenticatable;

final class SupplierPolicy
{
    /** Suppliers are shared owner-wide: owner and managers both see the list. */
    public function viewAny(Authenticatable $user): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }

    /** Owner (super admin) and store managers may both add a supplier. */
    public function create(Authenticatable $user): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }

    public function view(Authenticatable $user, Supplier $supplier): bool
    {
        if ($user instanceof Owner) {
            return $user->id === $supplier->owner_id;
        }

        return $user instanceof Manager && $user->owner_id === $supplier->owner_id;
    }

    /** Only the owner (super admin) may remove a supplier. */
    public function delete(Authenticatable $user, Supplier $supplier): bool
    {
        return $user instanceof Owner && $user->id === $supplier->owner_id;
    }
}
