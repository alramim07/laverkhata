<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Owner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('login:ip:127.0.0.1');
    }

    public function test_owner_can_login_and_use_the_token(): void
    {
        $owner = Owner::factory()->create([
            'email' => 'owner@example.test',
            'password' => Hash::make('secret123'),
            'must_change_password' => false,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@example.test',
            'password' => 'secret123',
        ])->assertOk()->assertJson(['must_change' => false]);

        $token = $response->json('token');
        $this->assertIsString($token);

        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJson(['email' => 'owner@example.test']);
    }

    public function test_login_is_rate_limited_after_five_attempts(): void
    {
        $owner = Owner::factory()->create([
            'email' => 'locked@example.test',
            'password' => Hash::make('secret123'),
        ]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => $owner->email,
                'password' => 'wrong',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => $owner->email,
            'password' => 'secret123',
        ])->assertStatus(429);

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_locked']);
    }

    public function test_forced_credential_change_blocks_other_endpoints_until_completed(): void
    {
        $owner = Owner::factory()->create([
            'email' => 'new@example.test',
            'password' => Hash::make('temporary123'),
            'must_change_password' => true,
        ]);

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $owner->email,
            'password' => 'temporary123',
        ])->assertOk()->assertJson(['must_change' => true])->json('token');

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'MUST_CHANGE_PASSWORD']);

        $this->withToken($token)->postJson('/api/v1/auth/credentials', [
            'current_password' => 'temporary123',
            'password' => 'permanent123',
            'password_confirmation' => 'permanent123',
        ])->assertOk();

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        $this->assertFalse($owner->fresh()->must_change_password);
        $this->assertTrue(Hash::check('permanent123', $owner->fresh()->password));
    }

    public function test_credential_change_revokes_other_tokens_and_writes_audit(): void
    {
        $owner = Owner::factory()->create([
            'email' => 'rotate@example.test',
            'password' => Hash::make('temporary123'),
            'must_change_password' => false,
        ]);

        $currentToken = $owner->createToken('current')->plainTextToken;
        $otherToken = $owner->createToken('other')->plainTextToken;

        $this->withToken($currentToken)->postJson('/api/v1/auth/credentials', [
            'current_password' => 'temporary123',
            'password' => 'permanent123',
            'password_confirmation' => 'permanent123',
        ])->assertOk();

        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)->getJson('/api/v1/me')->assertStatus(401);
        $this->withToken($currentToken)->getJson('/api/v1/me')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.credentials_updated']);
        $this->assertSame(1, AuditLog::where('action', 'auth.credentials_updated')->count());
    }
}
