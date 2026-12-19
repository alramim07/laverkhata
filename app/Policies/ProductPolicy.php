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

    public function viewCost(Authenticatable $user, ?Product $product = null): bool
    {
        return $user instanceof Owner;
    }
}
