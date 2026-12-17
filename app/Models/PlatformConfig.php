<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class PlatformConfig extends Model
{
    use HasUlids;

    protected $fillable = [
        'key',
        'value',
    ];

    public static function get(string $key): ?string
    {
        $value = static::query()->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }

    public static function set(string $key, ?string $value): self
    {
        return static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
