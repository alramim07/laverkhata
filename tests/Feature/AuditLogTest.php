<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\AuditLogger;
use App\Models\AuditLog;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();

        parent::tearDown();
    }

    public function test_records_chain_and_tampering_is_detected(): void
    {
        $store = Store::factory()->for(Owner::factory())->create();
        TenantContext::set($store);

        $logger = app(AuditLogger::class);

        $a = $logger->record('store.create', 'store', '01JTESTSTORE00000000000000', null, ['name' => 'Shop']);
        $b = $logger->record('user.create', 'user', '01JTESTMANAGER0000000000000', null, ['name' => 'Manager']);

        $this->assertSame($a->hash, $b->previous_hash);
        $this->assertSame($store->id, $b->store_id);
        $this->assertSame($store->owner_id, $b->owner_id);
        $this->assertTrue($logger->verifyChain());

        AuditLog::whereKey($b->id)->update(['after_json' => '{"name":"hacked"}']);

        $this->assertFalse($logger->verifyChain());
    }

    public function test_verify_command_reports_a_tampered_chain(): void
    {
        $store = Store::factory()->for(Owner::factory())->create();
        TenantContext::set($store);

        $log = app(AuditLogger::class)->record('setting.update', 'setting', '01JTESTSETTING0000000000000', null, ['vat' => true]);
        $this->artisan('audit:verify')->assertExitCode(0);

        AuditLog::whereKey($log->id)->update(['action' => 'setting.delete']);

        $this->artisan('audit:verify')->assertExitCode(1);
    }
}
