<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Journal / double-entry accounting (Phase 1).
 *
 * Creates the chart of accounts, journal entries/lines, accounting
 * periods and the customer/supplier due-payment records, and links
 * existing payment rows to payment accounts:
 *   sales_payments.payment_account_id, expenses.payment_account_id,
 *   owner_purchases.supplier_id + payment_account_id,
 *   customers.opening_due.
 *
 * Guarded like the earlier index migrations: every step checks
 * hasTable/hasColumn first, so a partially applied run (DDL is not
 * transactional on MariaDB) resumes instead of failing, and rerunning
 * the whole migration is a no-op.
 *
 * Unique source rule: unique(owner_id, source_type, source_id) stops a
 * second auto entry for the same source document. MariaDB/MySQL (and
 * SQLite) treat NULLs as distinct in a unique index, so manual entries
 * (source_id NULL) can repeat freely, while a reversal uses
 * source_type=reversal + source_id=original entry id, which also makes
 * a second reversal of the same entry impossible at the DB level.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounts')) {
            Schema::create('accounts', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
                // Null store = company-level account; store cash/inventory
                // accounts carry their store.
                $table->foreignUlid('store_id')->nullable()->constrained('stores')->nullOnDelete();
                $table->string('code', 32);
                $table->string('name');
                $table->string('type', 16); // asset|liability|equity|income|expense
                $table->foreignUlid('parent_id')->nullable()->constrained('accounts')->nullOnDelete();
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->foreignUlid('payment_account_id')->nullable()->constrained('payment_accounts')->nullOnDelete();
                // Stable machine key for system accounts (cash_store:{id},
                // ar, sales, expense:{hash}, ...). Null for owner-added
                // accounts; NULLs never collide in the unique index.
                $table->string('system_key', 128)->nullable();
                $table->timestamps();

                $table->unique(['owner_id', 'code'], 'accounts_owner_code_unique');
                $table->unique(['owner_id', 'system_key'], 'accounts_owner_system_key_unique');
                $table->index(['owner_id', 'store_id', 'type'], 'accounts_owner_store_type_idx');
                $table->index('payment_account_id', 'accounts_payment_account_idx');
            });
        }

        if (! Schema::hasTable('journal_entries')) {
            Schema::create('journal_entries', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
                $table->foreignUlid('store_id')->nullable()->constrained('stores')->nullOnDelete();
                $table->string('entry_no', 20);
                $table->date('entry_date');
                $table->string('source_type', 32);
                $table->ulid('source_id')->nullable();
                $table->text('narration')->nullable();
                $table->string('status', 16)->default('posted'); // posted|reversed
                $table->foreignUlid('reversal_of_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->ulid('created_by')->nullable();
                $table->string('created_by_type', 16)->default('system'); // owner|manager|system
                $table->timestamps();

                $table->unique(['owner_id', 'entry_no'], 'journal_entries_owner_entry_no_unique');
                $table->unique(['owner_id', 'source_type', 'source_id'], 'journal_entries_source_unique');
                $table->index(['owner_id', 'entry_date'], 'journal_entries_owner_date_idx');
                $table->index(['owner_id', 'store_id', 'entry_date'], 'journal_entries_owner_store_date_idx');
                $table->index('reversal_of_id', 'journal_entries_reversal_of_idx');
            });
        }

        if (! Schema::hasTable('journal_lines')) {
            Schema::create('journal_lines', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('journal_entry_id')->constrained('journal_entries')->cascadeOnDelete();
                // Restrict: an account with history can never be deleted,
                // only deactivated.
                $table->foreignUlid('account_id')->constrained('accounts')->restrictOnDelete();
                $table->decimal('debit', 14, 2)->default(0);
                $table->decimal('credit', 14, 2)->default(0);
                $table->foreignUlid('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignUlid('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
                $table->foreignUlid('store_id')->nullable()->constrained('stores')->nullOnDelete();
                $table->string('memo')->nullable();
                $table->timestamps();

                $table->index('account_id', 'journal_lines_account_idx');
                $table->index('customer_id', 'journal_lines_customer_idx');
                $table->index('supplier_id', 'journal_lines_supplier_idx');
                $table->index(['store_id', 'account_id'], 'journal_lines_store_account_idx');
            });
        }

        // One-sided lines at the DB level too (the service enforces it
        // first). MariaDB/MySQL only; guarded so a rerun is a no-op.
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true) && Schema::hasTable('journal_lines')) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
                ->where('TABLE_NAME', 'journal_lines')
                ->where('CONSTRAINT_NAME', 'journal_lines_one_sided_check')
                ->exists();
            if (! $exists) {
                DB::statement(
                    'ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_one_sided_check '
                    .'CHECK (debit >= 0 AND credit >= 0 AND (debit = 0 OR credit = 0) AND (debit > 0 OR credit > 0))'
                );
            }
        }

        if (! Schema::hasTable('accounting_periods')) {
            Schema::create('accounting_periods', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
                $table->unsignedSmallInteger('year');
                $table->unsignedTinyInteger('month');
                $table->string('status', 16)->default('open'); // open|locked
                $table->ulid('locked_by')->nullable();
                $table->timestamp('locked_at')->nullable();
                $table->timestamps();

                $table->unique(['owner_id', 'year', 'month'], 'accounting_periods_owner_ym_unique');
            });
        }

        if (! Schema::hasTable('customer_payments')) {
            Schema::create('customer_payments', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
                $table->foreignUlid('store_id')->nullable()->constrained('stores')->nullOnDelete();
                $table->foreignUlid('customer_id')->constrained('customers')->cascadeOnDelete();
                // Primary/first invoice the payment was allocated to;
                // the full FIFO split lives in allocations_json.
                $table->foreignUlid('sale_invoice_id')->nullable()->constrained('sale_invoices')->nullOnDelete();
                $table->foreignUlid('payment_account_id')->nullable()->constrained('payment_accounts')->nullOnDelete();
                $table->foreignUlid('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->decimal('amount', 14, 2);
                $table->string('method', 50)->default('cash');
                $table->date('payment_date');
                $table->json('allocations_json')->nullable();
                $table->ulid('created_by')->nullable();
                $table->string('created_by_type', 16)->default('owner');
                $table->timestamps();

                $table->index(['owner_id', 'customer_id', 'payment_date'], 'customer_payments_owner_customer_idx');
                $table->index('sale_invoice_id', 'customer_payments_invoice_idx');
            });
        }

        if (! Schema::hasTable('supplier_payments')) {
            Schema::create('supplier_payments', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
                $table->foreignUlid('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->foreignUlid('payment_account_id')->nullable()->constrained('payment_accounts')->nullOnDelete();
                $table->foreignUlid('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->decimal('amount', 14, 2);
                $table->string('method', 50)->default('cash');
                $table->date('payment_date');
                $table->json('allocations_json')->nullable();
                $table->ulid('created_by')->nullable();
                $table->string('created_by_type', 16)->default('owner');
                $table->timestamps();

                $table->index(['owner_id', 'supplier_id', 'payment_date'], 'supplier_payments_owner_supplier_idx');
            });
        }

        $this->addForeignUlidIfMissing('sales_payments', 'payment_account_id', 'payment_accounts');
        $this->addForeignUlidIfMissing('expenses', 'payment_account_id', 'payment_accounts');
        $this->addForeignUlidIfMissing('owner_purchases', 'supplier_id', 'suppliers');
        $this->addForeignUlidIfMissing('owner_purchases', 'payment_account_id', 'payment_accounts');

        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'opening_due')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->decimal('opening_due', 14, 2)->default(0);
            });
        }
    }

    public function down(): void
    {
        // Added columns first (their FKs point at payment_accounts /
        // suppliers, never at the journal tables, so order is safe).
        $this->dropForeignUlidIfPresent('owner_purchases', 'payment_account_id');
        $this->dropForeignUlidIfPresent('owner_purchases', 'supplier_id');
        $this->dropForeignUlidIfPresent('expenses', 'payment_account_id');
        $this->dropForeignUlidIfPresent('sales_payments', 'payment_account_id');

        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'opening_due')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->dropColumn('opening_due');
            });
        }

        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('customer_payments');
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounts');
    }

    private function addForeignUlidIfMissing(string $table, string $column, string $references): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, $column)) {
            return;
        }
        Schema::table($table, function (Blueprint $blueprint) use ($column, $references): void {
            $blueprint->foreignUlid($column)->nullable()->constrained($references)->nullOnDelete();
            $blueprint->index($column, $blueprint->getTable().'_'.$column.'_idx');
        });
    }

    private function dropForeignUlidIfPresent(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            // dropConstrainedForeignId drops the FK before the column, so
            // the FK's own index is never the one blocking the drop.
            $blueprint->dropConstrainedForeignId($column);
        });
    }
};
