<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serialized_units', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUlid('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignUlid('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('imei')->nullable();
            $table->string('serial')->nullable();
            $table->string('status')->default('in_stock'); // in_stock, sold, returned, defective
            $table->timestamp('received_at')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();

            $table->index(['owner_id', 'store_id']);
            $table->index(['store_id', 'product_id', 'status']);
            $table->unique(['store_id', 'imei']);
            $table->unique(['store_id', 'serial']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('serialized_units');
    }
};
