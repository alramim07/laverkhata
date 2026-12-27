<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use Illuminate\Contracts\Auth\Authenticatable;

final class ProductPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }

    public function create(Authenticatable $user): bool
    {
        return $user instanceof Owner;
    }

    /**
     * Purchase Price visibility in the products / stock list: the owner
     * (super admin, any of their stores) and the store manager (their
     * own store only, enforced by the controller's store resolution).
     * Product export still checks `instanceof Owner` separately, so a
     * manager's export never includes the purchase price.
     */
    public function viewCost(Authenticatable $user, ?Product $product = null): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }
}
