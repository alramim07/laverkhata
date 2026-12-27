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

    public function create(Authenticatable $user): bool
    {
        return $user instanceof Owner;
    }

    public function delete(Authenticatable $user, Brand $brand): bool
    {
        return $user instanceof Owner && $user->id === $brand->owner_id;
    }
}
