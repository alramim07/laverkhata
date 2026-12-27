<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_purchases', function (Blueprint $table): void {
            $table->decimal('invoice_amount', 14, 2)->default(0)->after('invoice_date');
            $table->decimal('paid_amount', 14, 2)->default(0)->after('invoice_amount');
            $table->decimal('due_amount', 14, 2)->default(0)->after('paid_amount');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->string('supplier_name')->nullable()->index()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['supplier_name']);
            $table->dropColumn('supplier_name');
        });

        Schema::table('owner_purchases', function (Blueprint $table): void {
            $table->dropColumn(['invoice_amount', 'paid_amount', 'due_amount']);
        });
    }
};
