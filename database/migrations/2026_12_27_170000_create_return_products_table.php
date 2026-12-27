<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('return_products', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUlid('sale_invoice_id')->nullable()->constrained('sale_invoices')->nullOnDelete();
            $table->string('invoice_number')->nullable();
            $table->foreignUlid('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('product_name');
            $table->string('imei')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('reason')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();
            $table->index(['owner_id', 'store_id']);
            $table->index('sale_invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('return_products');
    }
};
