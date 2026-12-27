<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security + performance indexes.
 *
 * - managers.email / managers.username become globally unique:
 *   manager login looks up email OR username system-wide, so a
 *   duplicate identity is an account-confusion / fraud risk.
 *   NOTE: if a client database already contains duplicate manager
 *   emails/usernames, this migration will fail until they are
 *   renamed. That failure is intentional - do not skip it.
 * - Hot-path composite indexes for dashboards, invoice lists,
 *   stock history and notifications as data grows per store.
 */
return new class extends Migration
{
    /** @var array<int, array{0: string, 1: array<int, string>, 2: string, 3: bool}> */
    private array $indexes = [
        ['managers', ['email'], 'managers_email_unique', true],
        ['managers', ['username'], 'managers_username_unique', true],
        ['sale_invoices', ['store_id', 'created_at'], 'sale_invoices_store_created_idx', false],
        ['sale_invoices', ['owner_id', 'created_at'], 'sale_invoices_owner_created_idx', false],
        ['sale_invoices', ['store_id', 'status', 'created_at'], 'sale_invoices_store_status_created_idx', false],
        ['expenses', ['store_id', 'created_at'], 'expenses_store_created_idx', false],
        ['expenses', ['owner_id', 'created_at'], 'expenses_owner_created_idx', false],
        ['stock_ledgers', ['store_id', 'type', 'created_at'], 'stock_ledgers_store_type_created_idx', false],
        ['serialized_units', ['store_id', 'status'], 'serialized_units_store_status_idx', false],
        ['serialized_units', ['store_id', 'serial'], 'serialized_units_store_serial_idx', false],
        ['products', ['store_id', 'name'], 'products_store_name_idx', false],
        ['products', ['store_id', 'brand_id'], 'products_store_brand_idx', false],
        ['products', ['store_id', 'category_id'], 'products_store_category_idx', false],
        ['customers', ['store_id', 'mobile'], 'customers_store_mobile_idx', false],
        ['notifications', ['owner_id', 'read_at', 'created_at'], 'notifications_owner_read_created_idx', false],
        ['notifications', ['store_id', 'read_at', 'created_at'], 'notifications_store_read_created_idx', false],
        ['purchases', ['owner_id', 'status', 'created_at'], 'purchases_owner_status_created_idx', false],
        ['sales_payments', ['sale_invoice_id', 'method'], 'sales_payments_invoice_method_idx', false],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$table, $columns, $name, $unique]) {
            if (! Schema::hasTable($table) || Schema::hasIndex($table, $name)) {
                continue;
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue 2;
                }
            }
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name, $unique): void {
                if ($unique) {
                    $blueprint->unique($columns, $name);
                } else {
                    $blueprint->index($columns, $name);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes) as [$table, $columns, $name, $unique]) {
            if (! Schema::hasTable($table) || ! Schema::hasIndex($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($name, $unique): void {
                if ($unique) {
                    $blueprint->dropUnique($name);
                } else {
                    $blueprint->dropIndex($name);
                }
            });
        }
    }
};
