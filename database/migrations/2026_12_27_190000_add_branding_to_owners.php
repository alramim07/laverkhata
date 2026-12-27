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
            // Server-side company branding {company_name, logo_url} so the
            // public invoice link shows the logo on the customer's phone
            // (browser localStorage branding never reaches them).
            $table->json('branding_json')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table): void {
            $table->dropColumn('branding_json');
        });
    }
};
