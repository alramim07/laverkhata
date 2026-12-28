<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Contracts\Authenticator;
use App\Models\Owner;
use App\Services\LicenseService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Request;

final class AuthenticateOwner implements Authenticator
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 900;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly LicenseService $license,
    ) {
    }

    public function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $ipKeys = ['login:ip:'.Request::ip()];
        $identifierKey = 'login:id:'.hash('sha256', $email);
        $keys = [...$ipKeys, $identifierKey];

        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
                $this->auditLogger->record(
                    'auth.login_locked',
                    'owner',
                    Owner::where('email', $email)->value('id') ?? 'unknown',
                    null,
                    ['email' => $email, 'ip' => Request::ip()],
                );

                throw new ThrottleRequestsException('Too many authentication attempts.');
            }
        }

        $owner = Owner::where('email', $email)->first();

        if ($owner === null || ! Hash::check($password, $owner->password)) {
            foreach ($keys as $key) {
                RateLimiter::hit($key, self::DECAY_SECONDS);
            }

            $this->auditLogger->record(
                'auth.login_failed',
                'owner',
                $owner?->id ?? 'unknown',
                null,
                ['email' => $email, 'ip' => Request::ip()],
            );

            throw new AuthenticationException('Invalid credentials.');
        }

        foreach ($keys as $key) {
            RateLimiter::clear($key);
        }

        $this->auditLogger->record('auth.login_succeeded', 'owner', $owner->id, null, ['ip' => Request::ip()]);

        // SaaS license: queue the activation request on first owner
        // login, an activation poll while waiting, otherwise a
        // background license recheck that syncs the store limit.
        // Non-blocking: an unreachable admin site never prevents
        // login (grace rules in LicenseService decide blocking on
        // later requests, from the cached status). 
        $this->license->onOwnerLogin($owner);

        return [
            'token' => $owner->createToken('pos', ['*'], now()->addHours(12))->plainTextToken,
            'must_change' => $owner->must_change_password,
        ];
    }
}
