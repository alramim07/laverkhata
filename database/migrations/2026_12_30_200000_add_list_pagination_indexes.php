<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for server-side product/customer list pagination.
 *
 * - sale_invoices (customer_id, status, created_at): customer list
 *   aggregates + latest-invoice lookups per customer.
 * - products (owner_id, name): owner "All Stores" stock list paging
 *   and name sort across stores (single-store lists already have
 *   products_store_name_idx).
 *
 * Guarded like the earlier index migration: safe to rerun, and a
 * partially applied run resumes instead of failing.
 */
return new class extends Migration
{
    /** @var array<int, array{0: string, 1: array<int, string>, 2: string}> */
    private array $indexes = [
        ['sale_invoices', ['customer_id', 'status', 'created_at'], 'sale_invoices_customer_status_created_idx'],
        ['products', ['owner_id', 'name'], 'products_owner_name_idx'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$table, $columns, $name]) {
            if (! Schema::hasTable($table) || Schema::hasIndex($table, $name)) {
                continue;
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue 2;
                }
            }
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name): void {
                $blueprint->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes) as [$table, $columns, $name]) {
            if (! Schema::hasTable($table) || ! Schema::hasIndex($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                $blueprint->dropIndex($name);
            });
        }
    }
};
