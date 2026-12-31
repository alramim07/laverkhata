<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

class Owner extends Model implements AuthenticatableContract, AuthorizableContract
{
    use Authenticatable;
    use Authorizable;
    use HasApiTokens;
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'name',
        'email',
        'subdomain',
        'password',
        'store_limit',
        'store_count',
        'must_change_password',
        'sms_settings_json',
        'branding_json',
        'notification_number',
        'sms_alerts_enabled',
    ];

    protected $hidden = ['password', 'sms_settings_json'];

    protected function casts(): array
    {
        return [
            'store_limit' => 'integer',
            'store_count' => 'integer',
            'must_change_password' => 'boolean',
            'sms_settings_json' => 'array',
            'branding_json' => 'array',
            'sms_alerts_enabled' => 'boolean',
        ];
    }

    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }

    /** Brands are shared owner-wide across all of the owner's stores. */
    public function brands(): HasMany
    {
        return $this->hasMany(Brand::class);
    }
}
