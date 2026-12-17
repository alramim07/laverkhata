<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Models\Owner;
use App\Models\Store;
use RuntimeException;

final class TenantContext
{
    private static ?Store $store = null;

    public static function set(Store $store): void
    {
        self::$store = $store;
    }

    public static function store(): Store
    {
        return self::$store ?? throw new RuntimeException('No store context has been set.');
    }

    public static function owner(): Owner
    {
        $owner = self::$store?->owner;

        return $owner ?? throw new RuntimeException('No owner context has been set.');
    }

    public static function hasStore(): bool
    {
        return self::$store !== null;
    }

    public static function clear(): void
    {
        self::$store = null;
    }
}
