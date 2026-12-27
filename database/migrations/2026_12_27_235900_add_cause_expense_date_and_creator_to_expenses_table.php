<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('expenses', 'cause')) {
                // Human-readable reason for the expense ("cause" in the UI/API).
                // Legacy rows keep using `category`; new rows write both.
                $table->string('cause')->nullable()->after('category');
            }
            if (! Schema::hasColumn('expenses', 'expense_date')) {
                $table->date('expense_date')->nullable()->after('amount');
            }
            if (! Schema::hasColumn('expenses', 'created_by')) {
                // Id of the manager or owner who entered the expense.
                // `submitted_by` (legacy) holds the same id for new rows.
                $table->ulid('created_by')->nullable()->after('submitted_by');
            }
            if (! Schema::hasColumn('expenses', 'created_by_type')) {
                // 'manager' or 'owner'.
                $table->string('created_by_type', 20)->nullable()->after('created_by');
            }
        });

        // Backfill legacy rows so monthly/yearly reports work for old data.
        DB::table('expenses')->whereNull('cause')->update([
            'cause' => DB::raw('category'),
        ]);
        DB::table('expenses')->whereNull('expense_date')->update([
            'expense_date' => DB::raw('DATE(created_at)'),
        ]);
        DB::table('expenses')->whereNull('created_by')->update([
            'created_by' => DB::raw('submitted_by'),
        ]);

        Schema::table('expenses', function (Blueprint $table): void {
            $table->index(['owner_id', 'store_id', 'expense_date'], 'expenses_owner_store_date_idx');
            $table->index(['store_id', 'status', 'expense_date'], 'expenses_store_status_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropIndex('expenses_owner_store_date_idx');
            $table->dropIndex('expenses_store_status_date_idx');
            $table->dropColumn(['cause', 'expense_date', 'created_by', 'created_by_type']);
        });
    }
};
