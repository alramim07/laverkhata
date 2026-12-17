<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Owner;
use App\Models\Store;

interface StoreProvisioner
{
    public function create(Owner $owner, string $name, ?string $slug): Store;
}
