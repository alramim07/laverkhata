<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeviceBrand extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = ['owner_id', 'store_id', 'name'];

    public function models(): HasMany
    {
        return $this->hasMany(DeviceModel::class);
    }
}
