<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warranty_claims', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUlid('warranty_id')->constrained('warranties')->cascadeOnDelete();
            $table->foreignUlid('serialized_unit_id')->constrained('serialized_units')->cascadeOnDelete();
            $table->text('issue');
            $table->string('status')->default('open');
            $table->ulid('recorded_by')->nullable();
            $table->timestamps();

            $table->index(['owner_id', 'store_id']);
            $table->index('warranty_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warranty_claims');
    }
};
