<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->text('deletion_remarks')->nullable()->after('deleted_at');
            $table->string('deleted_by_name')->nullable()->after('deletion_remarks');
            $table->string('deleted_by_role')->nullable()->after('deleted_by_name');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['deletion_remarks', 'deleted_by_name', 'deleted_by_role']);
        });
    }
};
