<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Contracts\AuditLogger;
use App\Contracts\Authenticator;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\UpdateCredentialsRequest;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Services\LicenseService;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

final class AuthController extends Controller
{
    public function __construct(
        private readonly Authenticator $authenticator,
        private readonly AuditLogger $auditLogger,
        private readonly LicenseService $license,
    ) {
    }

    public function login(LoginRequest $request): JsonResponse
    {
        return response()->json(
            $this->authenticator->login(
                $request->string('email')->toString(),
                $request->string('password')->toString(),
            ),
        );
    }

    public function credentials(UpdateCredentialsRequest $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        if (! Hash::check($request->string('current_password')->toString(), $owner->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }

        $owner->password = Hash::make($request->string('password')->toString());
        $owner->must_change_password = false;
        $owner->save();

        $currentTokenId = $owner->currentAccessToken()?->id;
        $owner->tokens()
            ->when($currentTokenId !== null, fn ($query) => $query->where('id', '!=', $currentTokenId))
            ->delete();

        $this->auditLogger->record('auth.credentials_updated', 'owner', $owner->id, null, ['email' => $owner->email]);

        // Owner setup just completed: make sure this client has
        // requested activation / rechecked its license with the
        // Laverkhata admin (non-blocking).
        $this->license->onOwnerLogin($owner);

        return response()->json(['message' => 'Credentials updated.']);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();
        $owner->currentAccessToken()?->delete();

        $this->auditLogger->record('auth.logout', 'owner', $owner->id, null, null);

        return response()->json(['message' => 'Logged out.']);
    }

    public function managerLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $login = strtolower(trim($validated['login']));
        $keys = [
            'manager-login:ip:'.$request->ip(),
            'manager-login:id:'.hash('sha256', $login),
        ];

        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, 5)) {
                $this->auditLogger->record('auth.manager_login_locked', 'manager', Manager::query()->where('email', $login)->orWhere('username', $login)->value('id') ?? 'unknown', null, ['login' => $login, 'ip' => $request->ip()]);

                throw new ThrottleRequestsException('Too many authentication attempts.');
            }
        }

        // Globally unique email/username is enforced on creation, but
        // legacy duplicates may exist: never just take the first match.
        // Exactly one candidate may pass password + active checks.
        $candidates = Manager::query()
            ->where('email', $login)
            ->orWhere('username', $login)
            ->get();
        $valid = $candidates->filter(function (Manager $candidate) use ($validated): bool {
            if ($candidate->status !== 'active'
                || ! Hash::check($validated['password'], $candidate->password_hash)) {
                return false;
            }
            $candidateStore = Store::query()->find($candidate->store_id);

            return $candidateStore !== null && $candidateStore->status === 'active';
        });
        $manager = $valid->count() === 1 ? $valid->first() : null;
        $store = $manager !== null ? Store::query()->find($manager->store_id) : null;

        if ($manager === null || $store === null) {
            foreach ($keys as $key) {
                RateLimiter::hit($key, 900);
            }

            $this->auditLogger->record('auth.manager_login_failed', 'manager', $manager?->id ?? 'unknown', null, ['login' => $login, 'ip' => $request->ip()]);

            throw ValidationException::withMessages([
                'login' => 'Invalid manager credentials.',
            ]);
        }

        foreach ($keys as $key) {
            RateLimiter::clear($key);
        }

        $this->auditLogger->record('auth.manager_login_succeeded', 'manager', $manager->id, null, ['ip' => $request->ip(), 'store_id' => $manager->store_id]);

        $token = $manager->createToken('manager-pos', ['manager'], now()->addHours(12))->plainTextToken;

        return response()->json([
            'token' => $token,
            'role' => 'manager',
            // Temporary-credential change is owner-only; managers never see it.
            'must_change' => false,
            'store_id' => $manager->store_id,
            'store_slug' => $store->slug,
            'manager' => [
                'id' => $manager->id,
                'name' => $manager->name,
                'email' => $manager->email,
            ],
        ]);
    }

    public function managerCredentials(UpdateCredentialsRequest $request): JsonResponse
    {
        $manager = $request->user();

        if (! $manager instanceof Manager) {
            abort(403, 'Manager access required.');
        }

        if (! Hash::check($request->string('current_password')->toString(), $manager->password_hash)) {
            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }

        $manager->password_hash = Hash::make($request->string('password')->toString());
        $manager->must_change_password = false;
        $manager->save();

        $currentTokenId = $manager->currentAccessToken()?->id;
        $manager->tokens()
            ->when($currentTokenId !== null, fn ($query) => $query->where('id', '!=', $currentTokenId))
            ->delete();

        $this->auditLogger->record('auth.manager_credentials_updated', 'manager', $manager->id, null, ['email' => $manager->email]);

        return response()->json(['message' => 'Credentials updated.']);
    }

    public function managerLogout(Request $request): JsonResponse
    {
        $manager = $request->user();

        if (! $manager instanceof Manager) {
            abort(403, 'Manager access required.');
        }

        $manager->currentAccessToken()?->delete();

        $this->auditLogger->record('auth.manager_logout', 'manager', $manager->id, null, null);

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user instanceof Manager) {
            $store = Store::query()->find($user->store_id);

            return response()->json([
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => 'manager',
                'must_change' => false,
                'store_id' => $user->store_id,
                'store_slug' => $store?->slug,
                'store_name' => $store?->name,
            ]);
        }

        /** @var Owner $owner */
        $owner = $user;

        return response()->json([
            'id' => $owner->id,
            'name' => $owner->name,
            'email' => $owner->email,
            'role' => 'owner',
            'must_change' => (bool) $owner->must_change_password,
            'store_limit' => $owner->store_limit,
        ]);
    }
}
