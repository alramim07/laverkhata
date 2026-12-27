<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CreateManager
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    /**
     * @return array{manager: Manager, password: string, pin: ?string}
     */
    public function execute(
        Owner $owner,
        Store $store,
        string $name,
        string $email,
        string $username,
        ?string $password = null,
        ?string $pin = null,
    ): array {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }

        $email = strtolower(trim($email));
        $username = strtolower(trim($username));

        if (Manager::query()->where('owner_id', $owner->id)->where('email', $email)->exists()) {
            throw new InvalidArgumentException('A manager with this email already exists.');
        }

        if (Manager::query()->where('store_id', $store->id)->where('username', $username)->exists()) {
            throw new InvalidArgumentException('This username is already used in the store.');
        }

        if ($pin !== null && ! preg_match('/^\d{4,6}$/', $pin)) {
            throw new InvalidArgumentException('The PIN must be 4 to 6 digits.');
        }

        $password ??= Str::password(16);

        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'email' => $email,
            'username' => $username,
            'password_hash' => Hash::make($password),
            'pin_hash' => $pin === null ? null : Hash::make($pin),
            // Manager credentials are set by the Super Admin; only the owner
            // (Super Admin) account uses temporary credentials.
            'must_change_password' => false,
            'status' => 'active',
        ]);

        $this->auditLogger->record(
            'manager.created',
            'manager',
            $manager->id,
            null,
            [
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'username' => $username,
                'has_pin' => $pin !== null,
            ],
        );

        return ['manager' => $manager, 'password' => $password, 'pin' => $pin];
    }
}
