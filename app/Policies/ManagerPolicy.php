<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Manager;
use App\Models\Owner;
use Illuminate\Contracts\Auth\Authenticatable;

final class ManagerPolicy
{
    public function manage(Authenticatable $user): bool
    {
        return $user instanceof Owner;
    }

    public function delete(Authenticatable $user, Manager $manager): bool
    {
        return $user instanceof Owner
            && ($user->id === $manager->owner_id || $user->id === $manager->store?->owner_id);
    }
}
