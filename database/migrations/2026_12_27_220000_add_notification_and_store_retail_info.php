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
            $table->string('notification_number', 20)->nullable();
            $table->boolean('sms_alerts_enabled')->default(true);
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->string('retail_address')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table): void {
            $table->dropColumn(['notification_number', 'sms_alerts_enabled']);
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['retail_address', 'email', 'phone']);
        });
    }
};
