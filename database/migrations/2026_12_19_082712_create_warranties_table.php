<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warranties', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUlid('sale_invoice_id')->constrained('sale_invoices')->cascadeOnDelete();
            $table->foreignUlid('serialized_unit_id')->constrained('serialized_units')->cascadeOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedSmallInteger('months');
            $table->string('status')->default('available');
            $table->timestamps();

            $table->unique('serialized_unit_id');
            $table->index(['owner_id', 'store_id']);
            $table->index('sale_invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warranties');
    }
};
