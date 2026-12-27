<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('return_products', function (Blueprint $table): void {
            $table->text('remarks')->nullable()->after('reason');
            // add_to_stock = restocked; return_product = kept as return, not in stock.
            $table->string('action')->default('add_to_stock')->after('remarks');
            $table->string('deleted_by_name')->nullable()->after('action');
            $table->string('deleted_by_role')->nullable()->after('deleted_by_name');
            $table->index(['owner_id', 'action']);
            $table->index('returned_at');
        });
    }

    public function down(): void
    {
        Schema::table('return_products', function (Blueprint $table): void {
            $table->dropIndex(['owner_id', 'action']);
            $table->dropIndex(['returned_at']);
            $table->dropColumn(['remarks', 'action', 'deleted_by_name', 'deleted_by_role']);
        });
    }
};
