<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Suppliers are shared owner-wide. store_id only records where a
        // supplier was added from, so super-admin-added rows have it null.
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->dropForeign(['store_id']);
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->ulid('store_id')->nullable()->change();
            if (! Schema::hasColumn('suppliers', 'address')) {
                $table->text('address')->nullable()->after('company_name');
            }
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->foreign('store_id')->references('id')->on('stores')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->dropForeign(['store_id']);
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->ulid('store_id')->nullable(false)->change();
            if (Schema::hasColumn('suppliers', 'address')) {
                $table->dropColumn('address');
            }
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->foreign('store_id')->references('id')->on('stores')->cascadeOnDelete();
        });
    }
};
