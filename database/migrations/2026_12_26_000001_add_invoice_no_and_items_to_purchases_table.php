<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            if (! Schema::hasColumn('purchases', 'invoice_no')) {
                $table->string('invoice_no')->nullable()->after('store_id');
            }
            if (! Schema::hasColumn('purchases', 'items_json')) {
                $table->json('items_json')->nullable()->after('rejection_reason');
            }
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            if (Schema::hasColumn('purchases', 'invoice_no')) {
                $table->dropColumn('invoice_no');
            }
            if (Schema::hasColumn('purchases', 'items_json')) {
                $table->dropColumn('items_json');
            }
        });
    }
};
