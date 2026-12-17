<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('owner_id')->nullable();
            $table->ulid('store_id')->nullable();
            $table->ulid('actor_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->string('entity_id');
            $table->text('before_json')->nullable();
            $table->text('after_json')->nullable();
            $table->text('reason')->nullable();
            $table->char('previous_hash', 64);
            $table->char('hash', 64);
            $table->timestamp('created_at');

            $table->index(['owner_id', 'store_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
