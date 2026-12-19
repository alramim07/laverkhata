<?php

declare(strict_types=1);

namespace App\Support;

final class SqlSafety
{
    /**
     * Allowed sort fields per resource.
     * Controllers must use this map instead of passing user input directly to orderBy.
     */
    public const ALLOWED_SORT = [
        'products' => ['name', 'sale_price', 'purchase_price', 'created_at', 'updated_at'],
        'categories' => ['name', 'created_at'],
        'brands' => ['name', 'created_at'],
        'customers' => ['name', 'mobile', 'created_at'],
        'suppliers' => ['name', 'created_at'],
        'invoices' => ['invoice_number', 'created_at', 'total_amount'],
        'expenses' => ['category', 'amount', 'created_at'],
        'stock_balances' => ['quantity_on_hand', 'updated_at'],
        'managers' => ['name', 'username', 'created_at'],
        'warranties' => ['start_date', 'end_date'],
        'notifications' => ['created_at', 'read_at'],
        'audit' => ['created_at', 'action'],
        'cash_sessions' => ['opening_cash', 'created_at', 'closed_at'],
    ];

    /**
     * Allowed filter fields per resource.
     */
    public const ALLOWED_FILTER = [
        'products' => ['name', 'category_id', 'brand_id', 'serialization_policy'],
        'categories' => ['name', 'status'],
        'brands' => ['name', 'status'],
        'customers' => ['name', 'mobile'],
        'suppliers' => ['name'],
        'invoices' => ['status', 'customer_id'],
        'expenses' => ['category', 'status'],
        'managers' => ['status'],
        'warranties' => ['status'],
        'notifications' => ['type', 'read_at'],
        'audit' => ['action', 'entity_type'],
    ];

    /**
     * Get allowed sort field or default.
     */
    public static function sort(string $resource, ?string $input, string $default = 'created_at'): string
    {
        $allowed = self::ALLOWED_SORT[$resource] ?? ['created_at'];
        if ($input !== null && in_array($input, $allowed, true)) {
            return $input;
        }
        return $default;
    }

    /**
     * Get allowed filter fields.
     */
    public static function filter(string $resource, array $input): array
    {
        $allowed = self::ALLOWED_FILTER[$resource] ?? [];
        return array_intersect_key($input, array_flip($allowed));
    }
}
