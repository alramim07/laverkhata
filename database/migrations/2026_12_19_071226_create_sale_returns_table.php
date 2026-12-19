<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_returns', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUlid('sale_invoice_id')->constrained('sale_invoices')->cascadeOnDelete();
            $table->string('type');
            $table->string('status')->default('pending');
            $table->string('reason');
            $table->string('classification')->default('sellable');
            $table->decimal('refund_amount', 14, 2)->default(0);
            $table->ulid('requested_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamps();

            $table->index(['owner_id', 'store_id']);
            $table->index('sale_invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_returns');
    }
};
