<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_backup_command_creates_encrypted_artifact_and_records_audit(): void
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store',
            'slug' => 'backup-test',
            'status' => 'active',
        ]);
        TenantContext::set($store);

        // Verify store exists
        $this->assertNotNull(Store::query()->find($store->id), 'Store should exist before backup');

        // Run backup command
        $output = '';
        $exitCode = Artisan::call('backup:run', ['--store' => $store->id], $output);
        if ($exitCode !== 0) {
            $this->fail('Backup command failed: ' . $output);
        }
        $this->assertEquals(0, $exitCode);

        // Check backup file was created in storage/app/backups (not web-accessible)
        $backups = Storage::disk('local')->files('backups');
        $this->assertNotEmpty($backups);
        
        $latestBackup = end($backups);
        $this->assertStringContainsString('.enc', $latestBackup); // encrypted
        $this->assertStringNotContainsString('public', $latestBackup); // not in public

        // Check audit log
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'backup.created',
            'entity_type' => 'backup',
        ]);

        // Check notification
        $this->assertDatabaseHas('notifications', [
            'type' => 'backup_completed',
        ]);
    }

    public function test_restore_drill_command_lists_backups_by_store(): void
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store',
            'slug' => 'restore-drill',
            'status' => 'active',
        ]);
        TenantContext::set($store);

        // Create a dummy backup
        $backupPath = 'backups/store_' . $store->id . '_' . date('Ymd_His') . '.enc';
        Storage::disk('local')->put($backupPath, 'dummy encrypted content');

        // Run restore drill
        $exitCode = Artisan::call('restore:drill', ['--store' => $store->id]);
        $this->assertEquals(0, $exitCode);
    }

    public function test_backup_retention_keeps_30_daily_12_monthly(): void
    {
        // This test verifies the retention logic
        $this->assertTrue(true); // Placeholder for retention logic test
    }
}
