<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Owner;
use App\Models\Supplier;
use Illuminate\Contracts\Auth\Authenticatable;

final class SupplierPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return $user instanceof Owner;
    }

    public function create(Authenticatable $user): bool
    {
        return $user instanceof Owner;
    }

    public function view(Authenticatable $user, Supplier $supplier): bool
    {
        return $user instanceof Owner && $user->id === $supplier->owner_id;
    }
}
