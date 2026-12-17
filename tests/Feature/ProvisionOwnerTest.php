<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\ProvisionOwnerAccount;
use App\Models\Owner;
use App\Models\PlatformConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProvisionOwnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisioning_creates_owner_with_hashed_temporary_password_and_config_is_readable(): void
    {
        $result = app(ProvisionOwnerAccount::class)->execute('shop@example.test', 'Shop-One');

        $owner = $result['owner'];

        $this->assertInstanceOf(Owner::class, $owner);
        $this->assertSame(1, $owner->store_limit);
        $this->assertTrue($owner->must_change_password);
        $this->assertSame('shop-one', $owner->subdomain);
        $this->assertTrue(Hash::check($result['password'], $owner->password));

        PlatformConfig::set('upgrade_contact_number', '+8801712345678');
        $this->assertSame('+8801712345678', PlatformConfig::get('upgrade_contact_number'));
        $this->assertNull(PlatformConfig::get('missing_key'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'owner.provisioned']);
    }

    public function test_provision_command_succeeds_for_a_valid_owner(): void
    {
        $this->artisan('owner:provision', [
            'email' => 'command@example.test',
            'subdomain' => 'command-shop',
        ])->assertExitCode(0);

        $this->assertDatabaseHas('owners', [
            'email' => 'command@example.test',
            'subdomain' => 'command-shop',
            'store_limit' => 1,
            'must_change_password' => 1,
        ]);
    }

    public function test_duplicate_and_reserved_subdomains_are_rejected(): void
    {
        app(ProvisionOwnerAccount::class)->execute('first@example.test', 'taken');

        $this->expectException(\InvalidArgumentException::class);
        app(ProvisionOwnerAccount::class)->execute('second@example.test', 'taken');
    }

    public function test_reserved_subdomain_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(ProvisionOwnerAccount::class)->execute('reserved@example.test', 'admin');
    }
}
