<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Contracts\AuditLogger;
use App\Contracts\Authenticator;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\UpdateCredentialsRequest;
use App\Models\Owner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class AuthController extends Controller
{
    public function __construct(
        private readonly Authenticator $authenticator,
        private readonly AuditLogger $auditLogger,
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

        $manager = \App\Models\Manager::query()
            ->where('email', $validated['login'])
            ->orWhere('username', $validated['login'])
            ->first();

        if (! $manager || ! Hash::check($validated['password'], $manager->password_hash)) {
            throw ValidationException::withMessages([
                'login' => 'Invalid manager credentials.',
            ]);
        }

        $store = \App\Models\Store::query()->find($manager->store_id);
        $token = $manager->createToken('manager-pos', ['manager'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'role' => 'manager',
            'store_id' => $manager->store_id,
            'store_slug' => $store?->slug ?? 'mainstore',
            'manager' => [
                'id' => $manager->id,
                'name' => $manager->name,
                'email' => $manager->email,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        return response()->json([
            'id' => $owner->id,
            'name' => $owner->name,
            'email' => $owner->email,
            'store_limit' => $owner->store_limit,
        ]);
    }
}
