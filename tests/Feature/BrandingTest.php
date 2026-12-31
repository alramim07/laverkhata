<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_read_company_logo_but_not_owner_notification_settings(): void
    {
        [$owner, $manager] = $this->fixture('branding-manager');

        $response = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/branding')
            ->assertOk()
            ->assertJsonPath('data.company_name', 'Tech Asia')
            ->assertJsonPath('data.logo_url', 'https://example.test/logo.png');

        // The owner's notification number / SMS toggle stay private.
        $response->assertJsonMissingPath('data.notification_number');
        $response->assertJsonMissingPath('data.sms_alerts_enabled');

        // Updating branding is still owner-only.
        $this->actingAs($manager, 'sanctum')
            ->putJson('/api/v1/branding', ['company_name' => 'Hacked'])
            ->assertForbidden();
        $this->assertSame('Tech Asia', $owner->fresh()->branding_json['company_name']);
    }

    public function test_owner_reads_full_branding(): void
    {
        [$owner] = $this->fixture('branding-owner');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/branding')
            ->assertOk()
            ->assertJsonPath('data.company_name', 'Tech Asia')
            ->assertJsonPath('data.logo_url', 'https://example.test/logo.png')
            ->assertJsonPath('data.notification_number', '01000000000');
    }

    /**
     * @return array{0:Owner,1:Manager}
     */
    private function fixture(string $slug): array
    {
        $owner = Owner::factory()->create([
            'must_change_password' => false,
            'branding_json' => [
                'company_name' => 'Tech Asia',
                'logo_url' => 'https://example.test/logo.png',
            ],
            'notification_number' => '01000000000',
        ]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Main Store',
            'slug' => $slug,
            'status' => 'active',
        ]);
        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Staff',
            'email' => $slug.'@example.test',
            'username' => $slug,
            'password_hash' => Hash::make('password'),
            'must_change_password' => false,
        ]);

        return [$owner, $manager];
    }
}
