<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_purchases', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->string('supplier_name')->nullable();
            $table->string('invoice_no')->index();
            $table->date('invoice_date')->nullable();
            $table->json('items_json');
            $table->timestamps();

            $table->index(['owner_id', 'invoice_no']);
        });

        Schema::create('owner_distributions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('owner_purchase_id')->nullable()->constrained('owner_purchases')->nullOnDelete();
            $table->string('invoice_no')->index();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->json('items_json');
            $table->string('status')->default('distributed');
            $table->timestamps();

            $table->index(['owner_id', 'invoice_no']);
            $table->index(['store_id', 'invoice_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_distributions');
        Schema::dropIfExists('owner_purchases');
    }
};
