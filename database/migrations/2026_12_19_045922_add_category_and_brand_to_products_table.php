<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->foreignUlid('category_id')->nullable()->after('store_id')->constrained('categories')->nullOnDelete();
            $table->foreignUlid('brand_id')->nullable()->after('category_id')->constrained('brands')->nullOnDelete();
            $table->softDeletes();

            $table->index(['store_id', 'category_id']);
            $table->index(['store_id', 'brand_id']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('brand_id');
            $table->dropSoftDeletes();
        });
    }
};
