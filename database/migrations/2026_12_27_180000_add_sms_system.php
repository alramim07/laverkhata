<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owners', function (Blueprint $table): void {
            $table->json('sms_settings_json')->nullable();
        });

        Schema::table('sale_invoices', function (Blueprint $table): void {
            $table->string('public_token', 64)->nullable()->unique();
        });

        Schema::create('sms_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('owners')->cascadeOnDelete();
            $table->foreignUlid('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->foreignUlid('sale_invoice_id')->nullable()->constrained('sale_invoices')->nullOnDelete();
            $table->string('mobile', 50);
            $table->text('message');
            $table->string('status', 20)->default('skipped');
            $table->text('provider_response')->nullable();
            $table->timestamps();
            $table->index(['owner_id', 'created_at']);
            $table->index('sale_invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_logs');
        Schema::table('sale_invoices', function (Blueprint $table): void {
            $table->dropUnique(['public_token']);
            $table->dropColumn('public_token');
        });
        Schema::table('owners', function (Blueprint $table): void {
            $table->dropColumn('sms_settings_json');
        });
    }
};
