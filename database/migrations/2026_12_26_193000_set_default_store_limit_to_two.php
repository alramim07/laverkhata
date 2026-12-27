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
        Schema::table('owners', function (Blueprint $table): void {
            $table->unsignedInteger('store_limit')->default(2)->change();
        });

        // Every user gets 2 stores by default; more requires payment.
        DB::table('owners')->update(['store_limit' => 2]);

        // Reconcile the used-slots counter with the actual store rows.
        DB::table('owners')->update([
            'store_count' => DB::raw('(SELECT COUNT(*) FROM stores WHERE stores.owner_id = owners.id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table): void {
            $table->unsignedInteger('store_limit')->default(1)->change();
        });
    }
};
