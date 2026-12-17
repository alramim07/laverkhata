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
            $table->unsignedInteger('store_count')->default(0)->after('store_limit');
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table): void {
            $table->dropColumn('store_count');
        });
    }
};
