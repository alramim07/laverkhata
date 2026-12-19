<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_malicious_file_with_double_extension_is_rejected(): void
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store',
            'slug' => 'upload-test',
            'status' => 'active',
        ]);
        TenantContext::set($store);

        // PHP file disguised as image
        $file = UploadedFile::fake()->create('invoice.php.jpg', 100, 'application/x-php');

        $response = $this->actingAs($owner, 'sanctum')->postJson('/api/v1/uploads', [
            'file' => $file,
            'store_id' => $store->id,
        ])->assertStatus(422);

        // File should not be in public storage
        $this->assertFileDoesNotExist(storage_path('app/public/' . $file->hashName()));
        
        // Check audit log
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'upload.rejected',
        ]);
    }

    public function test_valid_image_upload_is_accepted_and_quarantined_until_scan(): void
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store',
            'slug' => 'upload-valid',
            'status' => 'active',
        ]);
        TenantContext::set($store);

        $file = UploadedFile::fake()->image('logo.png', 200, 200)->size(50);

        $response = $this->actingAs($owner, 'sanctum')->postJson('/api/v1/uploads', [
            'file' => $file,
            'store_id' => $store->id,
        ]);
        
        if ($response->status() !== 201) {
            $this->fail('Upload failed: ' . $response->getContent());
        }
        $response->assertCreated();

        $data = $response->json('data');
        $this->assertArrayHasKey('path', $data);
        $this->assertArrayHasKey('quarantine_id', $data);
        
        // File should be in quarantine, not public
        $quarantinePath = storage_path('app/' . $data['path']);
        $this->assertFileExists($quarantinePath, 'File not found at: ' . $quarantinePath);
    }

    public function test_integrity_verify_command_runs(): void
    {
        // Delete existing manifest to force regeneration
        $manifestPath = storage_path('app/integrity.manifest.json');
        if (file_exists($manifestPath)) {
            unlink($manifestPath);
        }
        $this->artisan('integrity:verify')->assertExitCode(0);
    }

    public function test_oversized_file_is_rejected(): void
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store',
            'slug' => 'upload-oversized',
            'status' => 'active',
        ]);
        TenantContext::set($store);

        // 11MB file (limit is 10MB)
        $file = UploadedFile::fake()->image('big.png')->size(11000);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/uploads', [
            'file' => $file,
            'store_id' => $store->id,
        ])->assertStatus(422);
    }
}
