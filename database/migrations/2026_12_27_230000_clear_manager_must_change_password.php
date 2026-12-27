<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Temporary-credential change is owner (Super Admin) only.
        // Manager credentials are set by the Super Admin, so clear any
        // flag set on existing manager rows.
        if (Schema::hasTable('managers') && Schema::hasColumn('managers', 'must_change_password')) {
            DB::table('managers')->update(['must_change_password' => false]);
        }
    }

    public function down(): void
    {
        // No rollback: manager credential flags are not restored.
    }
};
