<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('managers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('username');
            $table->string('password_hash');
            $table->string('pin_hash')->nullable();
            $table->boolean('must_change_password')->default(true);
            $table->string('status')->default('active');
            $table->timestamps();

            $table->unique(['owner_id', 'email']);
            $table->unique(['store_id', 'username']);
            $table->index(['owner_id', 'store_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('managers');
    }
};
