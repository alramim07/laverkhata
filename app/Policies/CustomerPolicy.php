<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Customer;
use App\Models\Manager;
use App\Models\Owner;
use Illuminate\Contracts\Auth\Authenticatable;

final class CustomerPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }

    public function create(Authenticatable $user): bool
    {
        return $user instanceof Owner || $user instanceof Manager;
    }

    public function view(Authenticatable $user, Customer $customer): bool
    {
        return $this->ownsStoreRecord($user, $customer->owner_id, $customer->store_id);
    }

    private function ownsStoreRecord(Authenticatable $user, string $ownerId, string $storeId): bool
    {
        if ($user instanceof Owner) {
            return $user->id === $ownerId;
        }

        if ($user instanceof Manager) {
            return $user->owner_id === $ownerId && $user->store_id === $storeId;
        }

        return false;
    }
}
